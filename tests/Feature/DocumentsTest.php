<?php
use App\Core\DB;
use App\Services\Comm\Mailer;

/** Documents & E-Signature: templates, placeholder merge + content freeze, public signing, tampering, escaping, scope, RBAC. */

// 1x1 transparent PNG
$png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

$customer = function (int $org, string $name, ?int $owner = null, ?string $email = null): int {
    return DB::insert('customers', ['organization_id' => $org, 'name' => $name, 'email' => $email, 'owner_id' => $owner, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
};
// Id of the document a store / duplicate response redirected to (/documents/{id}).
$docId = function (App\Core\Response $r): int {
    Assert::true($r->isRedirect(), 'expected a redirect, got HTTP ' . $r->status);
    $path = (string) parse_url((string) ($r->headers['Location'] ?? ''), PHP_URL_PATH);
    Assert::true((bool) preg_match('#/documents/(\d+)$#', $path, $m), "redirect to a document, got $path");
    return (int) $m[1];
};
$doc = fn (int $id) => DB::first('SELECT * FROM documents WHERE id = ?', [$id]);
$newDoc = function (TestClient $c, array $extra = []) use ($docId): int {
    return $docId($c->post('/documents', $extra + ['title' => 'Test Agreement', 'body' => "# Agreement\n\nHello {{client_name}}, this is **binding**."]));
};
// Create + finalize (mode=link: no email) and return the fresh row.
$sentDoc = function (TestClient $c, array $extra = []) use ($newDoc, $doc): array {
    $id = $newDoc($c, $extra);
    $c->post("/documents/$id/send", ['mode' => 'link', 'signer_email' => 'signer@client.test', 'expires_days' => '30']);
    $row = $doc($id);
    Assert::equals('sent', $row['status'], 'document finalized');
    return $row;
};
$signPayload = fn (array $row, array $extra = []) => $extra + [
    'signer_name' => 'Jane Signer', 'agree' => '1', 'sign_mode' => 'draw', 'signature' => $png, 'hash' => $row['content_hash'],
];

return [
    'documents: created from a template, placeholders merged and content hash frozen on send' => function (TestClient $c, array $fx) use ($customer, $docId, $doc) {
        $c->loginAs($fx['adminA']);
        $cu = $customer($fx['orgA'], 'Acme Signer', $fx['adminA'], 'acme@client.test');

        // Template CRUD + a starter template
        Assert::status(200, $c->get('/documents/templates'));
        $c->post('/documents/templates', ['name' => 'Merge Test Template', 'category' => 'Contract',
            'body' => "# Deal for {{client_name}}\n\nEmail: {{client_email}}\nFrom {{org_name}}, owner {{owner_name}}.\nKeep {{unknown_thing}} as is."]);
        $tid = (int) DB::value("SELECT id FROM document_templates WHERE organization_id = ? AND name = 'Merge Test Template'", [$fx['orgA']]);
        Assert::true($tid > 0, 'template created');
        $c->post('/documents/templates/starter', ['key' => 'nda']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM document_templates WHERE organization_id = ? AND name = 'Mutual NDA'", [$fx['orgA']]), 'starter template added');
        Assert::status(200, $c->get("/documents/templates/$tid/edit"));
        Assert::contains('Merge Test Template', $c->get('/documents/create', ['template_id' => $tid])->body, 'template prefilled');
        Assert::contains('Service Agreement', $c->get('/documents/create', ['starter' => 'service_agreement'])->body, 'starter prefilled');

        // Body empty => copied from the template
        $id = $docId($c->post('/documents', ['title' => 'Merged Agreement', 'template_id' => $tid, 'customer_id' => $cu]));
        $d = $doc($id);
        Assert::equals('draft', $d['status']);
        Assert::equals($fx['orgA'], (int) $d['organization_id']);
        Assert::equals($fx['adminA'], (int) $d['owner_id'], 'owner defaults to creator');
        Assert::equals($tid, (int) $d['template_id']);
        Assert::true((bool) preg_match('/^DOC-\d{4}$/', $d['number']), 'number format');
        Assert::equals(48, strlen($d['public_token']), 'long token');
        Assert::contains('{{client_name}}', $d['body'], 'draft keeps placeholders');
        Assert::true($d['content_hash'] === null, 'no hash while draft');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'document.created' AND entity_id = ?", [$id]));

        $show = $c->get("/documents/$id");
        Assert::status(200, $show);
        Assert::contains($d['number'], $show->body);
        Assert::contains('Deal for Acme Signer', $show->body, 'draft preview merges placeholders');
        Assert::contains('Merged Agreement', $c->get('/documents')->body);
        Assert::contains('Merged Agreement', $c->get('/documents', ['q' => 'Acme', 'status' => 'draft'])->body);
        Assert::notContains('Merged Agreement', $c->get('/documents', ['status' => 'signed'])->body);

        // Draft can be edited
        Assert::status(200, $c->get("/documents/$id/edit"));
        $c->post("/documents/$id", ['title' => 'Merged Agreement', 'customer_id' => $cu,
            'body' => $d['body'] . "\n\n- Value: **fixed**"]);
        Assert::contains('- Value: **fixed**', $doc($id)['body'], 'draft edited');

        // Send: merge + freeze + hash, email with the signing link
        Mailer::$fakeOutbox = [];
        $c->post("/documents/$id/send", ['mode' => 'email', 'signer_email' => 'Signer@Acme.test', 'expires_days' => '14', 'message' => 'Please <b>sign</b>']);
        $d = $doc($id);
        Assert::equals('sent', $d['status']);
        Assert::true($d['sent_at'] !== null && $d['expires_at'] !== null, 'sent_at / expires_at');
        Assert::contains('# Deal for Acme Signer', $d['body'], 'client name merged');
        Assert::contains('Email: signer@acme.test', $d['body'], 'signer email merged');
        Assert::contains('From Org A, owner Admin A.', $d['body'], 'org + owner merged');
        Assert::contains('{{unknown_thing}}', $d['body'], 'unknown placeholder untouched');
        Assert::notContains('{{client_name}}', $d['body']);
        Assert::equals(hash('sha256', $d['body']), $d['content_hash'], 'content hash = sha256(frozen body)');
        Assert::equals('signer@acme.test', $d['signer_email']);
        Assert::equals('Acme Signer', $d['signer_name'], 'signer name defaults to the customer');
        Assert::equals(1, count(Mailer::$fakeOutbox), 'one email');
        $mail = Mailer::$fakeOutbox[0];
        Assert::equals('signer@acme.test', $mail['to']);
        Assert::contains('/sign/' . $d['public_token'], $mail['html']);
        Assert::contains('&lt;b&gt;sign&lt;/b&gt;', $mail['html'], 'message escaped');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'document.finalized' AND entity_id = ?", [$id]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'document.sent' AND entity_id = ?", [$id]));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM activities WHERE subject_type = 'customer' AND subject_id = ? AND type = 'email'", [$cu]) >= 1, 'customer timeline');

        // Frozen: no more editing; resending keeps the same text and hash
        $frozen = $d;
        Assert::redirectTo("/documents/$id", $c->get("/documents/$id/edit"));
        Assert::status(422, $c->post("/documents/$id", ['title' => 'Changed', 'body' => 'Changed body']), 'no edit after send');
        $c->post("/documents/$id/send", ['mode' => 'email', 'signer_email' => 'signer@acme.test']);
        $d = $doc($id);
        Assert::equals($frozen['body'], $d['body'], 'body unchanged after resend');
        Assert::equals($frozen['content_hash'], $d['content_hash'], 'hash unchanged after resend');
        Assert::equals(2, count(Mailer::$fakeOutbox), 'resent');
        Assert::contains($d['content_hash'], $c->get("/documents/$id")->body, 'hash shown in the CRM');

        // Numbering is sequential per organization
        $n2 = $doc($docId($c->post('/documents', ['title' => 'Second', 'body' => 'x'])))['number'];
        Assert::equals((int) substr($d['number'], 4) + 1, (int) substr($n2, 4), "sequence {$d['number']} -> $n2");
        // Body is required (blank document without template)
        $before = (int) DB::value('SELECT COUNT(*) FROM documents');
        $c->post('/documents', ['title' => 'Empty', 'body' => '   ']);
        Assert::equals($before, (int) DB::value('SELECT COUNT(*) FROM documents'), 'empty body rejected');
    },

    'public signing: drawn PNG stored, status signed, owner notified, certificate shows the hash' => function (TestClient $c, array $fx) use ($customer, $sentDoc, $signPayload, $doc, $png) {
        $c->loginAs($fx['adminA']);
        $cu = $customer($fx['orgA'], 'Sign Client', $fx['adminA'], 'sign@client.test');
        $row = $sentDoc($c, ['title' => 'Sign Flow Doc', 'customer_id' => $cu]);
        $id = (int) $row['id'];
        $token = $row['public_token'];
        Assert::contains('/sign/' . $token, $c->get("/documents/$id")->body, 'signing link shown');

        $c->logout();
        $page = $c->get('/sign/' . $token);
        Assert::status(200, $page);
        Assert::contains('Sign Flow Doc', $page->body);
        Assert::contains('Hello Sign Client', $page->body, 'merged text shown');
        Assert::contains('<strong>binding</strong>', $page->body, 'markdown rendered');
        Assert::contains('data-sign-form', $page->body, 'sign form shown');
        Assert::contains($row['content_hash'], $page->body, 'fingerprint shown');
        $d = $doc($id);
        Assert::equals('viewed', $d['status'], 'first view recorded');
        Assert::true($d['viewed_at'] !== null);

        // Forged CSRF, missing consent and a fake image are all refused
        $forged = $c->post('/sign/' . $token, $signPayload($row, ['_token' => 'forged']));
        Assert::true($forged->status === 419 || $forged->isRedirect(), 'CSRF enforced');
        $c->post('/sign/' . $token, $signPayload($row, ['agree' => '']));
        $c->post('/sign/' . $token, $signPayload($row, ['signature' => 'data:image/png;base64,' . base64_encode('<script>alert(1)</script>' . str_repeat('A', 80))]));
        $c->post('/sign/' . $token, $signPayload($row, ['signer_name' => '']));
        Assert::equals('viewed', $doc($id)['status'], 'not signed by invalid requests');

        Mailer::$fakeOutbox = [];
        $r = $c->post('/sign/' . $token, $signPayload($row));
        Assert::redirectTo('/sign/' . $token, $r);
        $d = $doc($id);
        Assert::equals('signed', $d['status']);
        Assert::true($d['signed_at'] !== null, 'signed_at');
        Assert::equals('Jane Signer', $d['signature_name_typed']);
        Assert::equals('draw', $d['signature_method']);
        Assert::equals('127.0.0.1', $d['signer_ip']);
        Assert::equals('TestClient', $d['signer_user_agent']);
        Assert::true((bool) preg_match('#^org-' . $fx['orgA'] . '/signatures/[a-f0-9]{32}\.png$#', (string) $d['signature_path']), 'random file name under the org folder');
        $file = App\Services\Uploads::absolute($d['signature_path']);
        Assert::true(is_file($file), 'signature stored');
        Assert::equals(base64_decode(substr($png, 22)), file_get_contents($file), 'exact PNG bytes stored');
        Assert::equals($row['content_hash'], $d['content_hash'], 'hash unchanged');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'document_signed'", [$fx['adminA']]), 'owner notified');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'document.signed' AND entity_id = ? AND organization_id = ?", [$id, $fx['orgA']]), 'audited in org A');
        $confirm = array_values(array_filter(Mailer::$fakeOutbox, fn ($m) => $m['to'] === 'signer@client.test'));
        Assert::equals(1, count($confirm), 'confirmation emailed to the signer');
        Assert::contains($d['content_hash'], $confirm[0]['html']);

        // Signed copy + certificate
        $after = $c->get('/sign/' . $token);
        Assert::status(200, $after);
        Assert::contains('Signature certificate', $after->body);
        Assert::contains($d['content_hash'], $after->body, 'certificate shows the hash');
        Assert::contains('Jane Signer', $after->body);
        Assert::contains('127.0.0.1', $after->body);
        Assert::contains(' UTC', $after->body, 'time in UTC');
        Assert::notContains('data-sign-form', $after->body, 'no second signature');
        $img = $c->get('/sign/' . $token . '/signature');
        Assert::status(200, $img);
        Assert::equals('image/png', $img->headers['Content-Type'] ?? '');
        // Cannot be signed twice or declined afterwards
        $c->post('/sign/' . $token, $signPayload($row, ['signer_name' => 'Someone Else']));
        $c->post('/sign/' . $token . '/decline', ['reason' => 'late']);
        Assert::equals('Jane Signer', $doc($id)['signature_name_typed']);
        Assert::equals('signed', $doc($id)['status']);
        Assert::equals($d['signed_at'], $doc($id)['signed_at']);
        // The signature image is never reachable through the public media route
        Assert::status(404, $c->get('/media/' . $d['signature_path']), 'not via /media');

        // CRM side
        $c->loginAs($fx['adminA']);
        $show = $c->get("/documents/$id");
        Assert::status(200, $show);
        Assert::contains('Signature certificate', $show->body);
        Assert::status(200, $c->get("/documents/$id/signature"));
        Assert::status(422, $c->post("/documents/$id/void"), 'signed document cannot be voided');
        Assert::status(422, $c->post("/documents/$id/send", ['mode' => 'link']), 'signed document cannot be re-sent');
        Assert::contains('Sign Flow Doc', $c->get('/documents', ['status' => 'signed'])->body);
        App\Services\Uploads::delete($d['signature_path']);
    },

    'typed signature, decline, expiry and void' => function (TestClient $c, array $fx) use ($sentDoc, $signPayload, $doc) {
        $c->loginAs($fx['adminA']);
        $typed = $sentDoc($c, ['title' => 'Typed Doc']);
        $declined = $sentDoc($c, ['title' => 'Declined Doc']);
        $expired = $sentDoc($c, ['title' => 'Expired Doc']);
        $voided = $sentDoc($c, ['title' => 'Voided Doc']);
        $c->post('/documents/' . $voided['id'] . '/void');
        Assert::equals('void', $doc((int) $voided['id'])['status']);
        DB::update('documents', ['expires_at' => gmdate('Y-m-d H:i:s', time() - 3600)], ['id' => $expired['id']]);
        Assert::contains('Expired Doc', $c->get('/documents', ['status' => 'expired'])->body);

        $c->logout();
        $c->post('/sign/' . $typed['public_token'], $signPayload($typed, ['sign_mode' => 'type', 'signature' => '', 'signer_name' => 'Typed Person']));
        $t = $doc((int) $typed['id']);
        Assert::equals('signed', $t['status'], 'typed signature accepted');
        Assert::equals('type', $t['signature_method']);
        Assert::true($t['signature_path'] === null, 'no image for a typed signature');
        Assert::contains('Typed Person', $c->get('/sign/' . $typed['public_token'])->body);

        $c->post('/sign/' . $declined['public_token'] . '/decline', ['name' => 'Dan', 'reason' => 'Terms too strict']);
        $dd = $doc((int) $declined['id']);
        Assert::equals('declined', $dd['status']);
        Assert::contains('Terms too strict', (string) $dd['decline_reason']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'document_declined' AND url = ?", [$fx['adminA'], '/documents/' . $declined['id']]), 'owner notified of decline');
        $c->post('/sign/' . $declined['public_token'], $signPayload($declined));
        Assert::equals('declined', $doc((int) $declined['id'])['status'], 'declined cannot be signed');

        $exp = $c->get('/sign/' . $expired['public_token']);
        Assert::status(200, $exp);
        Assert::contains('expired', $exp->body, 'clear expiry message');
        Assert::notContains('data-sign-form', $exp->body);
        $c->post('/sign/' . $expired['public_token'], $signPayload($expired));
        Assert::equals('sent', $doc((int) $expired['id'])['status'], 'expired link cannot be signed');

        Assert::status(404, $c->get('/sign/' . $voided['public_token']), 'void link 404');
        Assert::status(404, $c->post('/sign/' . $voided['public_token'], $signPayload($voided)));
    },

    'tampering: a body changed after sending can no longer be signed' => function (TestClient $c, array $fx) use ($sentDoc, $signPayload, $doc) {
        $c->loginAs($fx['adminA']);
        $row = $sentDoc($c, ['title' => 'Tamper Doc']);
        $id = (int) $row['id'];
        DB::update('documents', ['body' => $row['body'] . "\n\nThe client also owes us 1,000,000."], ['id' => $id]);

        $c->logout();
        $page = $c->get('/sign/' . $row['public_token']);
        Assert::status(200, $page);
        Assert::contains('changed since it was sent', $page->body);
        Assert::notContains('data-sign-form', $page->body, 'no sign form for tampered text');
        $c->post('/sign/' . $row['public_token'], $signPayload($row));
        $d = $doc($id);
        Assert::true(in_array($d['status'], ['sent', 'viewed'], true), 'not signed');
        Assert::true($d['signed_at'] === null && $d['signature_path'] === null, 'nothing recorded');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'document.integrity_failed' AND entity_id = ?", [$id]));
        $c->loginAs($fx['adminA']);
        Assert::contains('no longer matches', $c->get("/documents/$id")->body, 'CRM warns about the mismatch');

        // The client must also submit the hash of the version they were shown
        $ok = $sentDoc($c, ['title' => 'Hash Check Doc']);
        $c->logout();
        $c->post('/sign/' . $ok['public_token'], $signPayload($ok, ['hash' => str_repeat('a', 64)]));
        Assert::true($doc((int) $ok['id'])['status'] !== 'signed', 'wrong hash refused');
        $c->post('/sign/' . $ok['public_token'], $signPayload($ok));
        $signed = $doc((int) $ok['id']);
        Assert::equals('signed', $signed['status'], 'correct hash accepted');
        App\Services\Uploads::delete($signed['signature_path']);
    },

    'markdown renderer escapes HTML and only emits its own tags' => function (TestClient $c, array $fx) use ($newDoc, $customer) {
        $html = App\Services\DocMarkdown::render("# Title <script>alert(1)</script>\n\n**bold** and *it*\n<img src=x onerror=alert(1)>\n- item\n1. first");
        Assert::notContains('<script>', $html);
        Assert::contains('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        Assert::notContains('<img', $html);
        Assert::contains('&lt;img src=x onerror=alert(1)&gt;', $html);
        Assert::contains('<h2>Title', $html);
        Assert::contains('<strong>bold</strong>', $html);
        Assert::contains('<em>it</em>', $html);
        Assert::contains('<ul>', $html);
        Assert::contains('<ol>', $html);

        // Through the app: body and merged values are escaped on the page
        $c->loginAs($fx['adminA']);
        $cu = $customer($fx['orgA'], '<b onmouseover=alert(2)>Evil</b>', $fx['adminA']);
        $id = $newDoc($c, ['customer_id' => $cu, 'body' => "Hi {{client_name}}\n<script>alert(\"x\")</script>"]);
        $show = $c->get("/documents/$id")->body;
        Assert::notContains('<script>alert("x")', $show);
        Assert::contains('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;', $show);
        Assert::notContains('<b onmouseover', $show);
        $c->post("/documents/$id/send", ['mode' => 'link']);
        $c->logout();
        $page = $c->get('/sign/' . DB::value('SELECT public_token FROM documents WHERE id = ?', [$id]))->body;
        Assert::notContains('<script>alert("x")', $page);
        Assert::notContains('<b onmouseover', $page);
        Assert::contains('&lt;b onmouseover=alert(2)&gt;Evil&lt;/b&gt;', $page, 'merged value escaped');
    },

    'scope, tenant isolation and permissions' => function (TestClient $c, array $fx) use ($newDoc, $doc, $customer) {
        // Own-scope sales executive (documents.view/create/send, no edit/delete)
        $c->loginAs($fx['salesA']);
        $mine = $customer($fx['orgA'], 'Scoped Customer', $fx['salesA']);
        $theirs = $customer($fx['orgA'], 'Colleague Customer', $fx['salesA2']);
        $id = $newDoc($c, ['title' => 'Scoped Doc', 'customer_id' => $mine, 'owner_id' => $fx['salesA2']]);
        $d = $doc($id);
        Assert::equals($fx['salesA'], (int) $d['owner_id'], 'owner forced to self');
        Assert::status(200, $c->get("/documents/$id"));
        Assert::contains('Scoped Doc', $c->get('/documents')->body);
        Assert::status(403, $c->get("/documents/$id/edit"), 'no documents.edit');
        Assert::status(403, $c->post("/documents/$id/delete"), 'no documents.delete');
        Assert::status(403, $c->get('/documents/templates'), 'templates need documents.edit');
        Assert::status(403, $c->post('/documents/templates/starter', ['key' => 'nda']));
        $before = (int) DB::value('SELECT COUNT(*) FROM documents');
        $c->post('/documents', ['title' => 'X', 'body' => 'x', 'customer_id' => $theirs]);
        Assert::equals($before, (int) DB::value('SELECT COUNT(*) FROM documents'), 'invisible customer rejected');

        // Colleague (same org, own scope) gets 404
        $c->loginAs($fx['salesA2']);
        Assert::status(404, $c->get("/documents/$id"), 'colleague show');
        Assert::status(404, $c->post("/documents/$id/send", ['mode' => 'link']), 'colleague send');
        Assert::status(404, $c->get("/documents/$id/signature"));
        Assert::status(404, $c->post("/documents/$id/duplicate"));
        Assert::notContains('Scoped Doc', $c->get('/documents')->body, 'not in colleague list');
        Assert::notContains('Scoped Doc', $c->get('/documents', ['owner_id' => $fx['salesA']])->body, 'owner filter cannot widen scope');

        // Another organization gets 404 everywhere
        $c->loginAs($fx['adminB']);
        foreach (["/documents/$id", "/documents/$id/edit", "/documents/$id/signature"] as $u) {
            Assert::status(404, $c->get($u), "GET $u");
        }
        foreach (["/documents/$id" => ['title' => 'Hack', 'body' => 'x'], "/documents/$id/send" => ['mode' => 'link'], "/documents/$id/void" => [],
            "/documents/$id/duplicate" => [], "/documents/$id/delete" => []] as $u => $data) {
            Assert::status(404, $c->post($u, $data), "POST $u");
        }
        Assert::notContains('Scoped Doc', $c->get('/documents')->body, 'list does not leak org A');
        $tplA = DB::value('SELECT id FROM document_templates WHERE organization_id = ? LIMIT 1', [$fx['orgA']]);
        if ($tplA) {
            Assert::status(404, $c->get("/documents/templates/$tplA/edit"), 'foreign template');
            Assert::notContains('Merge Test Template', $c->get('/documents/create', ['template_id' => $tplA])->body, 'foreign template not prefilled');
        }
        $before = (int) DB::value('SELECT COUNT(*) FROM documents WHERE organization_id = ?', [$fx['orgB']]);
        $c->post('/documents', ['title' => 'Cross', 'body' => 'x', 'customer_id' => $mine]);
        Assert::equals($before, (int) DB::value('SELECT COUNT(*) FROM documents WHERE organization_id = ?', [$fx['orgB']]), 'cross-tenant customer rejected');
        $d = $doc($id);
        Assert::equals('draft', $d['status']);
        Assert::equals('Scoped Doc', $d['title']);
        Assert::true($d['deleted_at'] === null, 'not deleted');

        // No documents permission at all => 403
        $rid = (int) DB::value("SELECT id FROM roles WHERE organization_id = ? AND slug = 'support-executive'", [$fx['orgA']]);
        $support = DB::insert('users', ['organization_id' => $fx['orgA'], 'role_id' => $rid, 'name' => 'Doc Support', 'email' => 'support.docs@a.test',
            'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'calendar_token' => bin2hex(random_bytes(12)), 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->loginAs($support);
        Assert::status(403, $c->get('/documents'), 'list');
        Assert::status(403, $c->get('/documents/create'), 'create');
        Assert::status(403, $c->post('/documents', ['title' => 'x', 'body' => 'x']));

        // Public links: drafts, guesses, truncations and deleted documents 404
        $c->logout();
        Assert::status(404, $c->get('/sign/' . $d['public_token']), 'draft link 404');
        Assert::status(404, $c->get('/sign/' . bin2hex(random_bytes(24))), 'random token');
        Assert::status(404, $c->get('/sign/' . substr($d['public_token'], 0, 20)), 'truncated token');
        Assert::status(404, $c->get('/sign/' . strtoupper($d['public_token'])), 'case-altered token');
        Assert::status(404, $c->get('/sign/' . $id), 'numeric id');
        $c->loginAs($fx['adminA']);
        $c->post("/documents/$id/send", ['mode' => 'link']);
        Assert::equals('sent', $doc($id)['status'], 'admin can send a colleague\'s document');
        $c->post("/documents/$id/delete");
        Assert::true($doc($id)['deleted_at'] !== null, 'admin deleted it');
        $c->logout();
        Assert::status(404, $c->get('/sign/' . $d['public_token']), 'deleted link 404');
    },
];
