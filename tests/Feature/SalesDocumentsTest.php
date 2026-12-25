<?php
use App\Core\DB;

/** Quotes & Invoices: totals, numbering, conversion, payments, share links, tenant isolation, data scope, RBAC. */

$customer = function (int $org, string $name, ?int $owner = null, ?string $email = null): int {
    return DB::insert('customers', ['organization_id' => $org, 'name' => $name, 'email' => $email, 'owner_id' => $owner, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
};
// Id of the document a store/convert response redirected to (/quotes/{id} or /invoices/{id}).
$docId = function (App\Core\Response $r): int {
    Assert::true($r->isRedirect(), 'expected a redirect, got HTTP ' . $r->status);
    $path = (string) parse_url((string) ($r->headers['Location'] ?? ''), PHP_URL_PATH);
    Assert::true((bool) preg_match('#/(quotes|invoices)/(\d+)$#', $path, $m), "redirect to a document, got $path");
    return (int) $m[2];
};
$doc = fn (int $id) => DB::first('SELECT * FROM sales_documents WHERE id = ?', [$id]);
$lines = [
    ['description' => 'Design work', 'quantity' => '2', 'unit_price' => '100', 'discount_pct' => '10', 'tax_pct' => '18'],
    ['description' => '', 'quantity' => '', 'unit_price' => ''], // blank row: ignored
    ['description' => 'Hosting (1 year)', 'quantity' => '1', 'unit_price' => '50', 'discount_pct' => '', 'tax_pct' => '0'],
];
// 2 x 100 = 200, -10% = 180, +18% tax = 32.40 ; + 50  =>  subtotal 250, discount 20, tax 32.40, total 262.40
$newQuote = function (TestClient $c, array $extra = []) use ($lines, $docId): int {
    $r = $c->post('/quotes', $extra + ['issue_date' => gmdate('Y-m-d'), 'valid_until' => gmdate('Y-m-d', strtotime('+30 days')), 'currency' => 'USD', 'items' => $lines]);
    return $docId($r);
};

return [
    'quotes: create with line items, totals are computed on the server, edit recomputes' => function (TestClient $c, array $fx) use ($customer, $newQuote, $doc, $docId, $lines) {
        $c->loginAs($fx['adminA']);
        $cu = $customer($fx['orgA'], 'Acme Buyer', $fx['adminA'], 'buyer@acme.test');
        Assert::status(200, $c->get('/quotes/create', ['customer_id' => $cu]));
        // Client-side totals are ignored even when forged
        $id = $newQuote($c, ['customer_id' => $cu, 'subtotal' => '1', 'total' => '1', 'notes' => 'Thanks!']);
        $q = $doc($id);
        Assert::equals('quote', $q['type']);
        Assert::equals('draft', $q['status']);
        Assert::equals($fx['orgA'], (int) $q['organization_id']);
        Assert::equals($fx['adminA'], (int) $q['owner_id'], 'owner defaults to creator');
        Assert::true((bool) preg_match('/^QT-\d{4}$/', $q['number']), 'quote number format');
        Assert::equals(250.0, (float) $q['subtotal'], 'subtotal');
        Assert::equals(20.0, (float) $q['discount_total'], 'discount');
        Assert::equals(32.4, (float) $q['tax_total'], 'tax');
        Assert::equals(262.4, (float) $q['total'], 'total');
        Assert::equals(48, strlen($q['public_token']), 'long share token');
        $items = DB::select('SELECT * FROM sales_document_items WHERE document_id = ? ORDER BY sort_order', [$id]);
        Assert::equals(2, count($items), 'blank row skipped');
        Assert::equals(180.0, (float) $items[0]['line_total']);
        Assert::equals($fx['orgA'], (int) $items[0]['organization_id']);
        Assert::true((int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'quote.created' AND entity_id = ?", [$id]) === 1, 'audited');
        Assert::true((int) DB::value("SELECT COUNT(*) FROM activities WHERE subject_type = 'customer' AND subject_id = ? AND title LIKE ?", [$cu, '%' . $q['number'] . '%']) >= 1, 'customer timeline');

        $show = $c->get("/quotes/$id");
        Assert::status(200, $show);
        Assert::contains($q['number'], $show->body);
        Assert::contains('Design work', $show->body);
        Assert::contains('Acme Buyer', $show->body);
        Assert::contains('/q/' . $q['public_token'], $show->body);
        $list = $c->get('/quotes');
        Assert::status(200, $list);
        Assert::contains($q['number'], $list->body);
        Assert::contains($q['number'], $c->get('/quotes', ['q' => 'Acme', 'status' => 'draft'])->body);
        Assert::notContains($q['number'], $c->get('/quotes', ['status' => 'accepted'])->body);

        Assert::status(200, $c->get("/quotes/$id/edit"));
        $c->post("/quotes/$id", ['customer_id' => $cu, 'issue_date' => gmdate('Y-m-d'), 'currency' => 'usd',
            'items' => [['description' => 'Consulting', 'quantity' => '3', 'unit_price' => '99.99', 'tax_pct' => '5']]]);
        $q = $doc($id);
        Assert::equals(299.97, (float) $q['subtotal'], 'edited subtotal');
        Assert::equals(15.0, (float) $q['tax_total'], 'edited tax');
        Assert::equals(314.97, (float) $q['total'], 'edited total');
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM sales_document_items WHERE document_id = ?', [$id]), 'items replaced');
        Assert::equals('USD', $q['currency']);

        // At least one line is required; invalid numbers are rejected
        $before = (int) DB::value('SELECT COUNT(*) FROM sales_documents');
        $c->post('/quotes', ['issue_date' => gmdate('Y-m-d'), 'items' => [['description' => '', 'unit_price' => '']]]);
        $c->post('/quotes', ['issue_date' => gmdate('Y-m-d'), 'items' => [['description' => 'X', 'quantity' => '-2', 'unit_price' => '5']]]);
        $c->post('/quotes', ['issue_date' => gmdate('Y-m-d'), 'items' => [['description' => 'X', 'quantity' => '1', 'unit_price' => '5', 'tax_pct' => '150']]]);
        Assert::equals($before, (int) DB::value('SELECT COUNT(*) FROM sales_documents'), 'invalid documents rejected');
    },

    'numbering increments per organization and type' => function (TestClient $c, array $fx) use ($newQuote, $doc, $docId, $lines) {
        $c->loginAs($fx['adminA']);
        $n1 = $doc($newQuote($c))['number'];
        $n2 = $doc($newQuote($c))['number'];
        Assert::equals((int) substr($n1, 3) + 1, (int) substr($n2, 3), "sequence $n1 -> $n2");
        $inv = $doc($docId($c->post('/invoices', ['issue_date' => gmdate('Y-m-d'), 'due_date' => gmdate('Y-m-d', strtotime('+14 days')), 'items' => $lines])));
        Assert::true((bool) preg_match('/^INV-\d{4}$/', $inv['number']), 'invoice number format');
        Assert::equals('invoice', $inv['type']);

        // Organization B has its own sequence
        $c->loginAs($fx['adminB']);
        $prevB = (int) DB::value("SELECT COUNT(*) FROM sales_documents WHERE organization_id = ? AND type = 'quote'", [$fx['orgB']]);
        $b = $doc($newQuote($c));
        Assert::equals($fx['orgB'], (int) $b['organization_id']);
        Assert::equals('QT-' . str_pad((string) ($prevB + 1), 4, '0', STR_PAD_LEFT), $b['number'], 'org B numbering independent');
    },

    'convert quote to invoice copies items; payments drive partially paid / paid' => function (TestClient $c, array $fx) use ($newQuote, $doc, $docId) {
        $c->loginAs($fx['adminA']);
        $qid = $newQuote($c);
        $c->post("/quotes/$qid/status", ['status' => 'accepted']);
        Assert::equals('accepted', $doc($qid)['status']);
        Assert::true($doc($qid)['accepted_at'] !== null, 'accepted_at');
        $r = $c->post("/quotes/$qid/convert");
        Assert::redirectTo('/invoices/' . (int) DB::value('SELECT converted_invoice_id FROM sales_documents WHERE id = ?', [$qid]), $r);
        $iid = $docId($r);
        $q = $doc($qid);
        $inv = $doc($iid);
        Assert::equals('converted', $q['status']);
        Assert::equals($iid, (int) $q['converted_invoice_id']);
        Assert::equals('invoice', $inv['type']);
        Assert::equals('draft', $inv['status']);
        Assert::equals($qid, (int) $inv['converted_from_id']);
        Assert::equals((float) $q['total'], (float) $inv['total'], 'same total');
        Assert::true($inv['due_date'] !== null, 'due date set');
        Assert::true($inv['public_token'] !== $q['public_token'], 'own share token');
        Assert::equals(2, (int) DB::value('SELECT COUNT(*) FROM sales_document_items WHERE document_id = ?', [$iid]), 'items copied');
        Assert::status(422, $c->post("/quotes/$qid/convert"), 'cannot convert twice');
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM sales_documents WHERE converted_from_id = ?', [$qid]));
        $show = $c->get("/invoices/$iid");
        Assert::status(200, $show);
        Assert::contains($q['number'], $show->body, 'links back to the quotation');

        // Payments
        $c->post("/invoices/$iid/payments", ['amount' => '100', 'paid_at' => gmdate('Y-m-d'), 'method' => 'bank_transfer', 'reference' => 'TX-1']);
        $inv = $doc($iid);
        Assert::equals('partially_paid', $inv['status']);
        Assert::equals(100.0, (float) $inv['amount_paid']);
        $c->post("/invoices/$iid/payments", ['amount' => '1000', 'paid_at' => gmdate('Y-m-d')]);
        Assert::equals(100.0, (float) $doc($iid)['amount_paid'], 'overpayment rejected');
        $c->post("/invoices/$iid/payments", ['amount' => '162.40', 'paid_at' => gmdate('Y-m-d'), 'method' => 'cash']);
        $inv = $doc($iid);
        Assert::equals('paid', $inv['status']);
        Assert::equals(262.4, (float) $inv['amount_paid']);
        Assert::true((int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'invoice.payment_recorded' AND entity_id = ?", [$iid]) === 2, 'payments audited');
        Assert::status(422, $c->post("/invoices/$iid/payments", ['amount' => '1', 'paid_at' => gmdate('Y-m-d')]), 'no payment on a paid invoice');
        Assert::contains('Paid', $c->get("/invoices/$iid")->body);
        Assert::status(200, $c->get('/invoices'));
        Assert::status(200, $c->get('/invoices', ['status' => 'paid']));

        // Removing a payment reopens the balance; an invoice with payments cannot be deleted
        $pid = (int) DB::value('SELECT id FROM payments WHERE document_id = ? ORDER BY id DESC LIMIT 1', [$iid]);
        $c->post("/invoices/$iid/payments/$pid/delete");
        Assert::equals('partially_paid', $doc($iid)['status']);
        Assert::equals(100.0, (float) $doc($iid)['amount_paid']);
        $c->post("/invoices/$iid/delete");
        Assert::true($doc($iid)['deleted_at'] === null, 'invoice with payments not deleted');
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM sales_documents WHERE id = ? AND organization_id = ?', [$iid, $fx['orgA']]));
    },

    'overdue invoices are shown as overdue' => function (TestClient $c, array $fx) use ($doc, $docId, $lines) {
        $c->loginAs($fx['adminA']);
        $iid = $docId($c->post('/invoices', ['issue_date' => gmdate('Y-m-d', strtotime('-40 days')), 'due_date' => gmdate('Y-m-d', strtotime('-10 days')), 'items' => $lines]));
        $c->post("/invoices/$iid/status", ['status' => 'sent']);
        Assert::equals('sent', $doc($iid)['status']);
        Assert::contains('Overdue', $c->get("/invoices/$iid")->body);
        Assert::contains($doc($iid)['number'], $c->get('/invoices', ['status' => 'overdue'])->body);
        Assert::status(422, $c->post("/invoices/$iid/status", ['status' => 'accepted']), 'quote-only status refused');
    },

    'public share link renders without login and accepting changes the status' => function (TestClient $c, array $fx) use ($newQuote, $doc, $customer) {
        $c->loginAs($fx['adminA']);
        $cu = $customer($fx['orgA'], 'Share Client', $fx['adminA'], 'share@client.test');
        $qid = $newQuote($c, ['customer_id' => $cu]);
        $c->post("/quotes/$qid/status", ['status' => 'sent']);
        $q = $doc($qid);
        Assert::equals('sent', $q['status']);

        $c->logout();
        $page = $c->get('/q/' . $q['public_token']);
        Assert::status(200, $page);
        Assert::contains($q['number'], $page->body);
        Assert::contains('Org A', $page->body);
        Assert::contains('Share Client', $page->body);
        Assert::contains('Accept quotation', $page->body);
        Assert::true($doc($qid)['viewed_at'] !== null, 'first view recorded');
        // A forged CSRF token is rejected (the app answers 419 by redirecting back) and nothing changes.
        $forged = $c->post('/q/' . $q['public_token'] . '/respond', ['decision' => 'accept', '_token' => 'forged']);
        Assert::true($forged->status === 419 || $forged->isRedirect(), 'CSRF enforced');
        Assert::equals('sent', $doc($qid)['status'], 'status unchanged after forged request');

        $r = $c->post('/q/' . $q['public_token'] . '/respond', ['decision' => 'accept', 'name' => 'Jane Client']);
        Assert::redirectTo('/q/' . $q['public_token'], $r);
        $q = $doc($qid);
        Assert::equals('accepted', $q['status']);
        Assert::true($q['accepted_at'] !== null, 'accepted_at');
        Assert::contains('Jane Client', (string) $q['response_note']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'quote_accepted'", [$fx['adminA']]), 'owner notified');
        Assert::true((int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'quote.accepted' AND entity_id = ? AND organization_id = ?", [$qid, $fx['orgA']]) === 1, 'audited in org A');
        $after = $c->get('/q/' . $q['public_token']);
        Assert::contains('was accepted', $after->body);
        Assert::notContains('Accept quotation', $after->body);
        // A decided quote cannot be flipped from the public page
        $c->post('/q/' . $q['public_token'] . '/respond', ['decision' => 'decline']);
        Assert::equals('accepted', $doc($qid)['status']);

        // Decline flow on another quote
        $c->loginAs($fx['adminA']);
        $q2 = $doc($newQuote($c));
        $c->logout();
        $c->post('/q/' . $q2['public_token'] . '/respond', ['decision' => 'decline', 'note' => 'Too expensive']);
        Assert::equals('declined', $doc((int) $q2['id'])['status']);

        // Voided and deleted documents are no longer shared
        $c->loginAs($fx['adminA']);
        $q3 = $doc($newQuote($c));
        $c->post('/quotes/' . $q3['id'] . '/status', ['status' => 'void']);
        Assert::equals('void', $doc((int) $q3['id'])['status']);
        $q4 = $doc($newQuote($c));
        $c->post('/quotes/' . $q4['id'] . '/delete');
        $c->logout();
        Assert::status(404, $c->get('/q/' . $q3['public_token']), 'void link 404');
        Assert::status(404, $c->get('/q/' . $q4['public_token']), 'deleted link 404');
        Assert::status(404, $c->post('/q/' . $q3['public_token'] . '/respond', ['decision' => 'accept']));
    },

    'tenant isolation: another organization gets 404 and share tokens cannot be guessed' => function (TestClient $c, array $fx) use ($newQuote, $doc, $customer, $lines) {
        $c->loginAs($fx['adminA']);
        $cuA = $customer($fx['orgA'], 'Isolated Customer A', $fx['adminA']);
        $q = $doc($newQuote($c, ['customer_id' => $cuA]));
        $id = (int) $q['id'];

        $c->loginAs($fx['adminB']);
        Assert::status(404, $c->get("/quotes/$id"), 'show');
        Assert::status(404, $c->get("/quotes/$id/edit"), 'edit');
        Assert::status(404, $c->post("/quotes/$id", ['issue_date' => gmdate('Y-m-d'), 'items' => $lines]), 'update');
        Assert::status(404, $c->post("/quotes/$id/status", ['status' => 'sent']), 'status');
        Assert::status(404, $c->post("/quotes/$id/send", ['to' => 'x@y.test']), 'send');
        Assert::status(404, $c->post("/quotes/$id/convert"), 'convert');
        Assert::status(404, $c->post("/quotes/$id/delete"), 'delete');
        Assert::status(404, $c->get("/invoices/$id"), 'wrong type');
        Assert::equals('draft', $doc($id)['status']);
        Assert::true($doc($id)['deleted_at'] === null, 'not deleted');
        Assert::notContains('Isolated Customer A', $c->get('/quotes')->body, 'list does not leak org A');

        // Org B cannot reference org A's customer
        $before = (int) DB::value('SELECT COUNT(*) FROM sales_documents WHERE organization_id = ?', [$fx['orgB']]);
        $c->post('/quotes', ['customer_id' => $cuA, 'issue_date' => gmdate('Y-m-d'), 'items' => $lines]);
        Assert::equals($before, (int) DB::value('SELECT COUNT(*) FROM sales_documents WHERE organization_id = ?', [$fx['orgB']]), 'cross-tenant customer rejected');

        // Tokens are long and random; guessed or truncated tokens 404
        $c->logout();
        Assert::status(404, $c->get('/q/' . bin2hex(random_bytes(24))), 'random token');
        Assert::status(404, $c->get('/q/' . substr($q['public_token'], 0, 20)), 'truncated token');
        Assert::status(404, $c->get('/q/' . strtoupper($q['public_token'])), 'case-altered token');
        Assert::status(404, $c->get('/q/' . $id), 'numeric id');
        $c->loginAs($fx['adminA']);
        $other = $doc($newQuote($c));
        Assert::true($other['public_token'] !== $q['public_token'] && strlen($other['public_token']) === 48, 'distinct 192-bit tokens');
    },

    'data scope: an own-scope user cannot see a colleague\'s documents' => function (TestClient $c, array $fx) use ($newQuote, $doc, $customer, $lines) {
        $c->loginAs($fx['salesA']);
        $mine = $customer($fx['orgA'], 'Sam Customer', $fx['salesA'], 'sam.customer@x.test');
        $theirs = $customer($fx['orgA'], 'Sara Customer', $fx['salesA2']);
        // Own-scope users cannot hand the quote to someone else
        $q = $doc($newQuote($c, ['customer_id' => $mine, 'owner_id' => $fx['salesA2']]));
        Assert::equals($fx['salesA'], (int) $q['owner_id'], 'owner forced to self');
        Assert::status(200, $c->get('/quotes/' . $q['id']));
        Assert::contains($q['number'], $c->get('/quotes')->body);
        // ...nor link a customer outside their scope
        $before = (int) DB::value('SELECT COUNT(*) FROM sales_documents');
        $c->post('/quotes', ['customer_id' => $theirs, 'issue_date' => gmdate('Y-m-d'), 'items' => $lines]);
        Assert::equals($before, (int) DB::value('SELECT COUNT(*) FROM sales_documents'), 'invisible customer rejected');

        $c->loginAs($fx['salesA2']);
        Assert::status(404, $c->get('/quotes/' . $q['id']), 'colleague gets 404');
        Assert::status(404, $c->post('/quotes/' . $q['id'] . '/status', ['status' => 'sent']));
        Assert::status(404, $c->post('/quotes/' . $q['id'] . '/send', ['to' => 'a@b.test']));
        Assert::notContains($q['number'], $c->get('/quotes')->body, 'not in colleague list');
        Assert::notContains($q['number'], $c->get('/quotes', ['owner_id' => $fx['salesA']])->body, 'owner filter cannot widen scope');

        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/quotes/' . $q['id']), 'admin sees all');
        Assert::contains($q['number'], $c->get('/quotes', ['owner_id' => $fx['salesA']])->body);
    },

    'permissions: no quotes.view means 403; missing create / delete / convert rights are enforced' => function (TestClient $c, array $fx) use ($newQuote) {
        $rid = (int) DB::value("SELECT id FROM roles WHERE organization_id = ? AND slug = 'support-executive'", [$fx['orgA']]);
        $support = DB::insert('users', ['organization_id' => $fx['orgA'], 'role_id' => $rid, 'name' => 'Sue Support', 'email' => 'support.sd@a.test',
            'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'calendar_token' => bin2hex(random_bytes(12)), 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->loginAs($support);
        Assert::status(403, $c->get('/quotes'), 'quotes list');
        Assert::status(403, $c->get('/quotes/create'), 'quote create');
        Assert::status(403, $c->get('/invoices'), 'invoices list');
        Assert::status(403, $c->post('/quotes', ['issue_date' => gmdate('Y-m-d'), 'items' => [['description' => 'x', 'unit_price' => '1']]]));

        // Sales executive: quotes view/create/edit/send, invoices view only, no delete
        $c->loginAs($fx['salesA']);
        $qid = $newQuote($c);
        Assert::status(200, $c->get('/invoices'));
        Assert::status(403, $c->get('/invoices/create'), 'no invoices.create');
        Assert::status(403, $c->post("/quotes/$qid/convert"), 'convert needs invoices.create');
        Assert::status(403, $c->post("/quotes/$qid/delete"), 'no quotes.delete');
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM sales_documents WHERE converted_from_id = ?', [$qid]));
    },

    'send by email: share link mailed, status becomes sent, logged' => function (TestClient $c, array $fx) use ($newQuote, $doc, $customer) {
        $c->loginAs($fx['adminA']);
        $cu = $customer($fx['orgA'], 'Mail Client', $fx['adminA'], 'mail@client.test');
        $q = $doc($newQuote($c, ['customer_id' => $cu]));
        Assert::contains('mail@client.test', $c->get('/quotes/' . $q['id'])->body, 'recipient prefilled');
        App\Services\Comm\Mailer::$fakeOutbox = [];
        $c->post('/quotes/' . $q['id'] . '/send', ['to' => 'not-an-email']);
        Assert::equals(0, count(App\Services\Comm\Mailer::$fakeOutbox), 'invalid recipient rejected');
        $c->post('/quotes/' . $q['id'] . '/send', ['to' => 'mail@client.test', 'message' => 'Here is <b>your</b> quote']);
        Assert::equals(1, count(App\Services\Comm\Mailer::$fakeOutbox), 'one email');
        $mail = App\Services\Comm\Mailer::$fakeOutbox[0];
        Assert::equals('mail@client.test', $mail['to']);
        Assert::contains($q['number'], $mail['subject']);
        Assert::contains('/q/' . $q['public_token'], $mail['html']);
        Assert::contains('&lt;b&gt;your&lt;/b&gt;', $mail['html'], 'message escaped');
        $q2 = $doc((int) $q['id']);
        Assert::equals('sent', $q2['status']);
        Assert::true($q2['sent_at'] !== null, 'sent_at');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'quote.sent' AND entity_id = ?", [$q['id']]));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM activities WHERE subject_type = 'customer' AND subject_id = ? AND type = 'email'", [$cu]) >= 1, 'customer timeline');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE related_type = 'quote' AND related_id = ?", [$q['id']]));
    },
];
