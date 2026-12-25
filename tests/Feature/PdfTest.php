<?php
use App\Core\DB;
use App\Services\Pdf\PdfWriter;

/** PDF downloads of quotes, invoices and e-sign documents (org + public links) and the PdfWriter itself. */

// 1x1 RGBA PNG (same as DocumentsTest)
$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

$customer = function (int $org, string $name, ?int $owner = null, ?string $email = null): int {
    return DB::insert('customers', ['organization_id' => $org, 'name' => $name, 'email' => $email, 'owner_id' => $owner, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
};
// The id a store response redirected to (/quotes/{id}, /invoices/{id}, /documents/{id}).
$redirectId = function (App\Core\Response $r): int {
    Assert::true($r->isRedirect(), 'expected a redirect, got HTTP ' . $r->status);
    $path = (string) parse_url((string) ($r->headers['Location'] ?? ''), PHP_URL_PATH);
    Assert::true((bool) preg_match('#/(quotes|invoices|documents)/(\d+)$#', $path, $m), "redirect to a record, got $path");
    return (int) $m[2];
};
$items = [
    ['description' => 'Design work (phase 1)', 'quantity' => '2', 'unit_price' => '100', 'discount_pct' => '10', 'tax_pct' => '18'],
    ['description' => 'Hosting for Zoë ₹ “premium”', 'quantity' => '1', 'unit_price' => '50'],
];

/** A structurally valid PDF: header, %%EOF, startxref pointing at the xref table whose offsets point at their objects. */
$assertPdf = function (App\Core\Response $r, string $filename): string {
    Assert::status(200, $r);
    Assert::equals('application/pdf', $r->headers['Content-Type'] ?? '', 'content type');
    Assert::equals('attachment; filename="' . $filename . '"', $r->headers['Content-Disposition'] ?? '', 'disposition');
    $s = $r->body;
    Assert::true(str_starts_with($s, '%PDF-1.4'), 'starts with %PDF-1.4');
    Assert::true(str_ends_with(rtrim($s), '%%EOF'), 'ends with %%EOF');
    Assert::true((bool) preg_match('/startxref\s+(\d+)\s+%%EOF\s*$/', $s, $m), 'has startxref');
    $xref = (int) $m[1];
    Assert::equals('xref', substr($s, $xref, 4), 'startxref points at xref');
    Assert::true((bool) preg_match('/^xref\n0 (\d+)\n/', substr($s, $xref, 40), $h), 'xref header');
    $start = $xref + strlen($h[0]);
    for ($i = 1; $i < (int) $h[1]; $i++) {
        $off = (int) substr($s, $start + $i * 20, 10);
        Assert::true(str_starts_with(substr($s, $off, 16), "$i 0 obj"), "xref offset of object $i");
    }
    // Every stream's /Length matches its data
    preg_match_all('/\/Length (\d+)[^\n]*>>\nstream\n/', $s, $mm, PREG_OFFSET_CAPTURE);
    Assert::true(count($mm[0]) >= 1, 'has content streams');
    foreach ($mm[0] as $k => $hit) {
        Assert::equals("\nendstream", substr($s, $hit[1] + strlen($hit[0]) + (int) $mm[1][$k][0], 10), "stream $k length");
    }
    return $s;
};

return [
    'quote and invoice PDFs: valid file with number, items and totals; unicode is transliterated' => function (TestClient $c, array $fx) use ($customer, $redirectId, $items, $assertPdf) {
        $c->loginAs($fx['adminA']);
        $cu = $customer($fx['orgA'], 'Zoë ₹ Buyer (Pvt)', $fx['adminA'], 'zoe@buyer.test');
        $qid = $redirectId($c->post('/quotes', ['customer_id' => $cu, 'issue_date' => gmdate('Y-m-d'), 'valid_until' => gmdate('Y-m-d', strtotime('+30 days')),
            'currency' => 'INR', 'notes' => 'Thanks (really) \\ for your business', 'items' => $items]));
        $q = DB::first('SELECT * FROM sales_documents WHERE id = ?', [$qid]);

        $show = $c->get("/quotes/$qid");
        Assert::contains("/quotes/$qid/pdf", $show->body, 'Download PDF button');
        Assert::contains('window.print()', $show->body, 'Print kept');

        $s = $assertPdf($c->get("/quotes/$qid/pdf"), $q['number'] . '.pdf');
        Assert::contains('(' . $q['number'] . ')', $s, 'number in the PDF');
        Assert::contains('Design work \\(phase 1\\)', $s, 'line item with escaped parentheses');
        Assert::contains('(QUOTATION)', $s, 'title');
        Assert::contains("Zo\xEB Rs. Buyer \\(Pvt\\)", $s, 'customer name in WinAnsi with ₹ transliterated');
        Assert::contains("Hosting for Zo\xEB Rs. \"premium\"", $s, 'smart quotes become plain quotes');
        Assert::contains('\\\\ for your business', $s, 'backslash escaped');
        Assert::notContains('₹', $s, 'no raw UTF-8 in the text operators');
        Assert::contains('/BaseFont /Helvetica /Encoding /WinAnsiEncoding', $s);
        Assert::contains('Page 1 of 1', $s, 'page numbers');

        $iid = $redirectId($c->post('/invoices', ['customer_id' => $cu, 'issue_date' => gmdate('Y-m-d'), 'due_date' => gmdate('Y-m-d', strtotime('+14 days')), 'currency' => 'USD', 'items' => $items]));
        $inv = DB::first('SELECT * FROM sales_documents WHERE id = ?', [$iid]);
        $s = $assertPdf($c->get("/invoices/$iid/pdf"), $inv['number'] . '.pdf');
        Assert::contains('(' . $inv['number'] . ')', $s);
        Assert::contains('(INVOICE)', $s);
        Assert::contains('(Balance due)', $s);
        Assert::contains('($' . number_format((float) $inv['total'], 2) . ')', $s, 'total');
        // A quote id is not an invoice
        Assert::status(404, $c->get("/invoices/$qid/pdf"), 'type mismatch 404');

        // Many lines => several pages, each numbered
        $many = [];
        for ($i = 1; $i <= 60; $i++) {
            $many[] = ['description' => "Line $i " . str_repeat('long text ', $i % 7 * 6), 'quantity' => '1', 'unit_price' => '10'];
        }
        $bid = $redirectId($c->post('/quotes', ['issue_date' => gmdate('Y-m-d'), 'currency' => 'USD', 'items' => $many]));
        $s = $assertPdf($c->get("/quotes/$bid/pdf"), DB::value('SELECT number FROM sales_documents WHERE id = ?', [$bid]) . '.pdf');
        Assert::true((bool) preg_match('/\/Count (\d+)/', $s, $m) && (int) $m[1] >= 2, 'multi-page');
        Assert::contains('Page 2 of ' . $m[1], $s);
        Assert::contains('(Line 60', $s, 'last line rendered');
    },

    'sales PDF: tenant isolation, data scope and the public share link' => function (TestClient $c, array $fx) use ($customer, $redirectId, $items, $assertPdf) {
        $c->loginAs($fx['salesA']);
        $mine = $customer($fx['orgA'], 'Scope Customer', $fx['salesA']);
        $qid = $redirectId($c->post('/quotes', ['customer_id' => $mine, 'issue_date' => gmdate('Y-m-d'), 'currency' => 'USD', 'items' => $items]));
        $q = DB::first('SELECT * FROM sales_documents WHERE id = ?', [$qid]);
        $assertPdf($c->get("/quotes/$qid/pdf"), $q['number'] . '.pdf');

        $c->loginAs($fx['salesA2']);
        Assert::status(404, $c->get("/quotes/$qid/pdf"), 'colleague outside scope gets 404');
        $c->loginAs($fx['adminB']);
        Assert::status(404, $c->get("/quotes/$qid/pdf"), 'other organization gets 404');
        $c->logout();
        Assert::true(!str_starts_with($c->get("/quotes/$qid/pdf")->body, '%PDF'), 'guests get no PDF');

        // Public share link
        $s = $assertPdf($c->get('/q/' . $q['public_token'] . '/pdf'), $q['number'] . '.pdf');
        Assert::contains('(' . $q['number'] . ')', $s);
        Assert::contains('Design work \\(phase 1\\)', $s);
        Assert::true(DB::value('SELECT viewed_at FROM sales_documents WHERE id = ?', [$qid]) === null, 'PDF download is not a view');
        Assert::contains('/q/' . $q['public_token'] . '/pdf', $c->get('/q/' . $q['public_token'])->body, 'Download PDF on the public page');
        Assert::status(404, $c->get('/q/' . bin2hex(random_bytes(24)) . '/pdf'), 'unknown token');
        Assert::status(404, $c->get('/q/' . substr($q['public_token'], 0, 20) . '/pdf'), 'truncated token');

        $c->loginAs($fx['adminA']);
        $c->post("/quotes/$qid/status", ['status' => 'void']);
        $c->logout();
        Assert::status(404, $c->get('/q/' . $q['public_token'] . '/pdf'), 'void => 404');
    },

    'document PDFs: body markdown, signature certificate, drawn signature image, public link rules' => function (TestClient $c, array $fx) use ($customer, $redirectId, $assertPdf, $png) {
        $c->loginAs($fx['adminA']);
        $cu = $customer($fx['orgA'], 'Zoë ₹ Signer Co', $fx['adminA'], 'zoe@sign.test');
        $id = $redirectId($c->post('/documents', ['title' => 'PDF Agreement', 'customer_id' => $cu,
            'body' => "# Terms for {{client_name}}\n\nThis is **binding** and *final*.\n\n- First point\n- Second point\n\n---\n\n1. Step one"]));
        $d = DB::first('SELECT * FROM documents WHERE id = ?', [$id]);
        Assert::contains("/documents/$id/pdf", $c->get("/documents/$id")->body, 'Download PDF button');

        // Draft: placeholders merged in the preview PDF; no public link yet
        $s = $assertPdf($c->get("/documents/$id/pdf"), $d['number'] . '.pdf');
        Assert::contains('(' . $d['number'] . ')', $s);
        Assert::contains("(Terms for Zo\xEB Rs. Signer Co)", $s, 'heading with merged, transliterated placeholder');
        Assert::contains('(binding)', $s, 'bold run');
        Assert::true((bool) preg_match('~/F2 [0-9.]+ Tf~', $s), 'bold font used');
        Assert::true((bool) preg_match('~/F3 [0-9.]+ Tf~', $s), 'italic font used');
        Assert::contains("(\x95)", $s, 'bullet');
        Assert::status(404, $c->get('/sign/' . $d['public_token'] . '/pdf'), 'draft is not public');

        $c->post("/documents/$id/send", ['mode' => 'link', 'signer_email' => 'zoe@sign.test', 'expires_days' => '30']);
        $d = DB::first('SELECT * FROM documents WHERE id = ?', [$id]);
        Assert::equals('sent', $d['status']);
        $c->logout();
        $s = $assertPdf($c->get('/sign/' . $d['public_token'] . '/pdf'), $d['number'] . '.pdf');
        Assert::notContains('Signature certificate', $s, 'no certificate before signing');
        Assert::equals('sent', DB::value('SELECT status FROM documents WHERE id = ?', [$id]), 'PDF download is not a view');
        Assert::contains('/sign/' . $d['public_token'] . '/pdf', $c->get('/sign/' . $d['public_token'])->body, 'Download PDF on the signing page');

        $c->post('/sign/' . $d['public_token'], ['signer_name' => 'Zoë Signer', 'agree' => '1', 'sign_mode' => 'draw', 'signature' => $png, 'hash' => $d['content_hash']]);
        $d = DB::first('SELECT * FROM documents WHERE id = ?', [$id]);
        Assert::equals('signed', $d['status']);
        $s = $assertPdf($c->get('/sign/' . $d['public_token'] . '/pdf'), $d['number'] . '.pdf');
        Assert::contains('(Signature certificate)', $s);
        Assert::contains($d['content_hash'], $s, 'hash on the certificate');
        Assert::contains("(Signed by Zo\xEB Signer)", $s);
        Assert::contains('/Subtype /Image', $s, 'drawn signature embedded');

        $c->loginAs($fx['adminA']);
        $s = $assertPdf($c->get("/documents/$id/pdf"), $d['number'] . '.pdf');
        Assert::contains('(Signature certificate)', $s);
        $c->loginAs($fx['adminB']);
        Assert::status(404, $c->get("/documents/$id/pdf"), 'other organization gets 404');
        $c->logout();
        Assert::status(404, $c->get('/sign/' . bin2hex(random_bytes(24)) . '/pdf'), 'unknown token');

        // Typed signature is printed in Helvetica-Oblique; void documents are no longer public
        $c->loginAs($fx['adminA']);
        $id2 = $redirectId($c->post('/documents', ['title' => 'Typed PDF', 'body' => 'Short text.']));
        $c->post("/documents/$id2/send", ['mode' => 'link', 'signer_email' => 'x@sign.test', 'expires_days' => '30']);
        $d2 = DB::first('SELECT * FROM documents WHERE id = ?', [$id2]);
        $c->logout();
        // Images before signing (e.g. the organization logo); a typed signature must not add one.
        $imagesBefore = substr_count($c->get('/sign/' . $d2['public_token'] . '/pdf')->body, '/Subtype /Image');
        $c->post('/sign/' . $d2['public_token'], ['signer_name' => 'Typed Person', 'agree' => '1', 'sign_mode' => 'type', 'signature' => '', 'hash' => $d2['content_hash']]);
        Assert::equals('signed', DB::value('SELECT status FROM documents WHERE id = ?', [$id2]), 'typed signature accepted');
        $s = $assertPdf($c->get('/sign/' . $d2['public_token'] . '/pdf'), $d2['number'] . '.pdf');
        Assert::true((bool) preg_match('~/F3 [0-9.]+ Tf~', $s), 'typed name in Helvetica-Oblique');
        Assert::contains('(Typed Person) Tj', $s);
        Assert::contains('(Typed signature', $s);
        Assert::equals($imagesBefore, substr_count($s, '/Subtype /Image'), 'no image for a typed signature');
        $c->loginAs($fx['adminA']);
        $id3 = $redirectId($c->post('/documents', ['title' => 'Void PDF', 'body' => 'Text.']));
        $c->post("/documents/$id3/send", ['mode' => 'link', 'signer_email' => 'v@sign.test', 'expires_days' => '30']);
        $c->post("/documents/$id3/void");
        $c->logout();
        Assert::status(404, $c->get('/sign/' . DB::value('SELECT public_token FROM documents WHERE id = ?', [$id3]) . '/pdf'), 'void => 404');
    },

    'PdfWriter: escaping, WinAnsi transliteration, width-based wrapping, valid structure' => function (TestClient $c, array $fx) {
        Assert::equals('a\\(b\\)c\\\\d', PdfWriter::escape('a(b)c\\d'), 'escape ( ) \\');
        Assert::equals("Zo\xEB Rs.", PdfWriter::encode('Zoë ₹'), 'ë kept, ₹ transliterated');
        Assert::equals('"quoted" \'single\' - x', PdfWriter::encode('“quoted” ‘single’ − x'), 'smart quotes / minus');
        Assert::equals("\x80 \x96 \x97 \x95", PdfWriter::encode('€ – — •'), 'WinAnsi 0x80-0x9F characters');
        Assert::equals('?', PdfWriter::encode('漢'), 'unmappable => ?');
        Assert::equals('ab', PdfWriter::encode("a\x01b"), 'control characters dropped');
        Assert::equals('a?b', PdfWriter::encode("a\xFFb"), 'invalid UTF-8 is replaced, not fatal');

        $w = new PdfWriter('Unit');
        // Real Helvetica AFM widths: "Hello" = H722 e556 l222 l222 o556 = 2278 / 1000 em
        Assert::equals(22.78, round($w->width('Hello', 'R', 10), 2), 'Helvetica width');
        Assert::equals(24.45, round($w->width('Hello', 'B', 10), 2), 'Helvetica-Bold width (722+556+278+278+611)');
        Assert::equals($w->width('Hello', 'R', 10), $w->width('Hello', 'I', 10), 'Oblique shares the upright widths');
        Assert::equals(9.44, round($w->width('W', 'R', 10), 2), 'W = 944');
        Assert::equals(2.22, round($w->width('i', 'R', 10), 2), 'i = 222');

        $limit = $w->width('aaa bbb', 'R', 10);
        Assert::equals(['aaa bbb', 'ccc'], $w->wrap('aaa bbb ccc', $limit, 'R', 10), 'wraps at the measured width');
        Assert::equals(['aaa', 'bbb ccc'], $w->wrap('aaa bbb ccc', $limit - 0.1, 'R', 10), 'narrower: breaks earlier (c = 500 is narrower than a/b = 556)');
        Assert::equals(['line one', 'line two'], $w->wrap("line one\nline two", 500, 'R', 10), 'newline forces a break');
        $long = $w->wrap(str_repeat('x', 100), $w->width('xxxxxxxxxx', 'R', 10), 'R', 10);
        Assert::equals(10, count($long), 'long words are broken between characters');
        Assert::equals('xxxxxxxxxx', $long[0]);
        Assert::equals(['Zoë Rs.'], $w->wrap('Zoë ₹', 500, 'R', 10), 'wrap returns UTF-8 (transliterated)');

        $w->addPage();
        $w->text(50, 100, 'Total (net) \\ Zoë ₹', 'B', 12, '#ff0000');
        Assert::true($w->image('not an image', 50, 120, 100, 50) === null, 'unsupported image skipped');
        $w->paragraph(str_repeat('Lorem ipsum dolor sit amet. ', 400), 50, 400, 'R', 10);
        $pdf = $w->output();
        Assert::true($w->pageCount() >= 2, 'automatic page breaks');
        Assert::contains("(Total \\(net\\) \\\\ Zo\xEB Rs.) Tj", $pdf, 'escaped text operator');
        Assert::contains('1 0 0 rg', $pdf, 'RGB fill colour');
        Assert::true(str_starts_with($pdf, '%PDF-1.4'));
        Assert::true(str_ends_with(rtrim($pdf), '%%EOF'));
        preg_match('/startxref\n(\d+)\n%%EOF/', $pdf, $m);
        Assert::equals('xref', substr($pdf, (int) $m[1], 4), 'startxref offset');
        Assert::contains('/Title <FEFF', $pdf, 'UTF-16 document title');
        Assert::contains('/Producer (NexaCRM PdfWriter)', $pdf);
    },
];
