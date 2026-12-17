<?php
use App\Core\DB;

$tmpFile = function (string $content, string $name): array {
    $p = tempnam(sys_get_temp_dir(), 'tst');
    file_put_contents($p, $content);
    return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $p, 'error' => UPLOAD_ERR_OK, 'size' => strlen($content)];
};
$stageOf = fn (int $org, string $flag = '') => (int) DB::value('SELECT s.id FROM pipeline_stages s JOIN pipelines p ON p.id = s.pipeline_id WHERE s.organization_id = ? AND p.is_default = 1 AND ' . ($flag === 'won' ? 's.is_won = 1' : ($flag === 'lost' ? 's.is_lost = 1' : 's.is_won = 0 AND s.is_lost = 0')) . ' ORDER BY s.sort_order LIMIT 1', [$org]);

return [
    'contacts crud, search, export, delete' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/contacts'));
        Assert::status(200, $c->get('/contacts/create'));
        $r = $c->post('/contacts', ['first_name' => 'Jane', 'last_name' => 'Doe', 'email' => 'jane@x.test', 'phone' => '+1 555 123 4567', 'consent_marketing' => '1']);
        Assert::true($r->isRedirect(), 'redirect');
        $id = (int) DB::value("SELECT id FROM contacts WHERE email='jane@x.test'");
        Assert::true($id > 0, 'contact created');
        Assert::true(DB::value('SELECT consent_at FROM contacts WHERE id=?', [$id]) !== null, 'consent at');
        $s = $c->get("/contacts/$id");
        Assert::status(200, $s);
        Assert::contains('Jane Doe', $s->body);
        Assert::status(200, $c->get("/contacts/$id/edit"));
        $c->post("/contacts/$id", ['first_name' => 'Janet', 'last_name' => 'Doe', 'email' => 'jane@x.test']);
        Assert::equals('Janet', DB::value('SELECT first_name FROM contacts WHERE id=?', [$id]));
        Assert::contains('Janet', $c->get('/contacts', ['q' => 'Janet'])->body);
        $exp = $c->get('/contacts/export', ['format' => 'csv']);
        Assert::status(200, $exp);
        Assert::contains('Janet', $exp->body);
        Assert::xlsxContains('Janet', $c->get('/contacts/export', ['format' => 'xlsx'])->body);
        $c->post('/contacts/bulk', ['action' => 'assign', 'ids' => [$id], 'owner_id' => $fx['salesA']]);
        Assert::equals($fx['salesA'], (int) DB::value('SELECT owner_id FROM contacts WHERE id=?', [$id]), 'bulk assign');
        $c->post("/contacts/$id/delete");
        Assert::true(DB::value('SELECT deleted_at FROM contacts WHERE id=?', [$id]) !== null, 'soft deleted');
        Assert::status(404, $c->get("/contacts/$id"));
    },
    'companies and customers crud' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $c->post('/companies', ['name' => 'Globex', 'website' => 'https://globex.test', 'employees' => '50', 'annual_revenue' => '1000000']);
        $co = (int) DB::value("SELECT id FROM companies WHERE name='Globex' AND organization_id=?", [$fx['orgA']]);
        Assert::true($co > 0, 'company');
        Assert::contains('Globex', $c->get("/companies/$co")->body);
        Assert::status(200, $c->get('/companies'));
        $c->post("/companies/$co", ['name' => 'Globex Corp', 'website' => 'not a url']);
        Assert::equals('Globex', DB::value('SELECT name FROM companies WHERE id=?', [$co]), 'invalid url rejected');
        $c->post('/customers', ['name' => 'Globex Account', 'type' => 'company', 'status' => 'active', 'company_id' => $co, 'lifetime_value' => '250']);
        $cu = (int) DB::value("SELECT id FROM customers WHERE name='Globex Account'");
        Assert::true($cu > 0, 'customer');
        $s = $c->get("/customers/$cu");
        Assert::status(200, $s);
        Assert::contains('Communication history', $s->body);
        Assert::status(200, $c->get('/customers', ['status' => 'active']));
        $bCo = DB::insert('companies', ['organization_id' => $fx['orgB'], 'name' => 'B Co', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->post('/customers', ['name' => 'Evil', 'type' => 'company', 'status' => 'active', 'company_id' => $bCo]);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM customers WHERE name='Evil'"), 'cross-tenant ref rejected');
    },
    'products crud' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $c->post('/products', ['name' => 'Villa Plan A', 'price' => '120000', 'is_active' => '1']);
        $p = (int) DB::value("SELECT id FROM products WHERE name='Villa Plan A'");
        Assert::true($p > 0);
        Assert::contains('Villa Plan A', $c->get('/products')->body);
        $c->post("/products/$p", ['name' => 'Villa Plan B', 'price' => '1']);
        Assert::equals('Villa Plan B', DB::value('SELECT name FROM products WHERE id=?', [$p]));
        Assert::equals(0, (int) DB::value('SELECT is_active FROM products WHERE id=?', [$p]));
        $c->post("/products/$p/delete");
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM products WHERE id=?', [$p]));
    },
    'deals: create, board, move to won, outcome lost, export' => function (TestClient $c, array $fx) use ($stageOf) {
        $c->loginAs($fx['adminA']);
        $open = $stageOf($fx['orgA']);
        $won = $stageOf($fx['orgA'], 'won');
        $cu = DB::insert('customers', ['organization_id' => $fx['orgA'], 'name' => 'LTV Cust', 'lifetime_value' => 0, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        Assert::status(200, $c->get('/deals/create'));
        $c->post('/deals', ['title' => 'Big deal', 'value' => '5000', 'stage_id' => $open, 'customer_id' => $cu]);
        $d = (int) DB::value("SELECT id FROM deals WHERE title='Big deal'");
        Assert::true($d > 0, 'deal created');
        Assert::equals('open', DB::value('SELECT status FROM deals WHERE id=?', [$d]));
        $board = $c->get('/deals/board');
        Assert::status(200, $board);
        Assert::contains('data-kanban', $board->body);
        Assert::contains('Big deal', $board->body);
        $r = $c->ajax('POST', '/deals/board/move', ['id' => $d, 'stage_id' => $won, 'order' => [$d]]);
        Assert::status(200, $r);
        $j = json_decode($r->body, true);
        Assert::true($j['ok'] && isset($j['columns'][$won]), 'columns json');
        Assert::equals('won', DB::value('SELECT status FROM deals WHERE id=?', [$d]));
        Assert::equals(5000.0, (float) DB::value('SELECT lifetime_value FROM customers WHERE id=?', [$cu]), 'ltv increased');
        Assert::status(200, $c->get("/deals/$d"));
        $c->post("/deals/$d/outcome", ['outcome' => 'lost', 'lost_reason' => 'Price']);
        Assert::equals('lost', DB::value('SELECT status FROM deals WHERE id=?', [$d]));
        Assert::equals('Price', DB::value('SELECT lost_reason FROM deals WHERE id=?', [$d]));
        Assert::equals(0.0, (float) DB::value('SELECT lifetime_value FROM customers WHERE id=?', [$cu]), 'ltv reverted');
        Assert::status(200, $c->get('/deals', ['status' => 'lost']));
        Assert::contains('Big deal', $c->get('/deals/export')->body);
        $c->post("/deals/$d", ['title' => 'Bigger deal', 'value' => '10', 'stage_id' => $open]);
        Assert::equals('open', DB::value('SELECT status FROM deals WHERE id=?', [$d]), 'reopened via edit');
        $bStage = $stageOf($fx['orgB']);
        Assert::status(422, $c->ajax('POST', '/deals/board/move', ['id' => $d, 'stage_id' => $bStage]));
    },
    'pipelines: create and save stages with deal move' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/pipelines'));
        $c->post('/pipelines', ['name' => 'Rentals']);
        $pid = (int) DB::value("SELECT id FROM pipelines WHERE name='Rentals' AND organization_id=?", [$fx['orgA']]);
        Assert::true($pid > 0);
        Assert::equals(6, (int) DB::value('SELECT COUNT(*) FROM pipeline_stages WHERE pipeline_id=?', [$pid]));
        $stages = DB::select('SELECT * FROM pipeline_stages WHERE pipeline_id=? ORDER BY sort_order', [$pid]);
        $deal = DB::insert('deals', ['organization_id' => $fx['orgA'], 'pipeline_id' => $pid, 'stage_id' => $stages[0]['id'], 'title' => 'Rent 1', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $post = ['stages' => [], 'move_to' => [$stages[0]['id'] => $stages[1]['id']]];
        foreach (array_reverse($stages) as $i => $s) {
            $post['stages'][$i] = ['id' => $s['id'], 'name' => $s['name'] . ' X', 'probability' => 40, 'color' => '#123456', 'flag' => $s['is_won'] ? 'won' : ($s['is_lost'] ? 'lost' : ''), 'delete' => $s['id'] == $stages[0]['id'] ? '1' : ''];
        }
        $post['stages']['n1'] = ['name' => 'Brand new', 'probability' => 5, 'color' => '#000000', 'flag' => ''];
        $c->post("/pipelines/$pid/stages", $post);
        Assert::equals(6, (int) DB::value('SELECT COUNT(*) FROM pipeline_stages WHERE pipeline_id=?', [$pid]), 'one deleted one added');
        Assert::equals((int) $stages[1]['id'], (int) DB::value('SELECT stage_id FROM deals WHERE id=?', [$deal]), 'deal moved');
        Assert::equals('Brand new', DB::value('SELECT name FROM pipeline_stages WHERE pipeline_id=? ORDER BY sort_order DESC LIMIT 1', [$pid]));
        $c->post("/pipelines/$pid/delete");
        Assert::true((bool) DB::value('SELECT id FROM pipelines WHERE id=?', [$pid]), 'kept');
        DB::delete('deals', ['id' => $deal]);
        $c->post("/pipelines/$pid/delete");
        Assert::true(!DB::value('SELECT id FROM pipelines WHERE id=?', [$pid]), 'deleted');
    },
    'notes, interactions, attachments, messaging' => function (TestClient $c, array $fx) use ($tmpFile) {
        $c->loginAs($fx['adminA']);
        $id = DB::insert('contacts', ['organization_id' => $fx['orgA'], 'first_name' => 'Note', 'email' => 'note@x.test', 'phone' => '+15550001111', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->post("/records/contact/$id/notes", ['body' => 'First note']);
        $c->post("/records/contact/$id/notes", ['body' => 'Called them', 'kind' => 'call', 'outcome' => 'Interested', 'duration' => '5']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM notes WHERE notable_type='contact' AND notable_id=?", [$id]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM activities WHERE subject_type='contact' AND subject_id=? AND type='call'", [$id]));
        $nid = (int) DB::value("SELECT id FROM notes WHERE notable_id=? AND notable_type='contact'", [$id]);
        $c->post("/notes/$nid/pin");
        Assert::equals(1, (int) DB::value('SELECT is_pinned FROM notes WHERE id=?', [$nid]));
        $r = $c->request('POST', "/records/contact/$id/attachments", [], [], null, ['file' => $tmpFile('hello world', 'notes.txt')]);
        Assert::true($r->isRedirect(), 'upload redirect ' . $r->status . ' ' . strip_tags(substr($r->body, 0, 300)));
        $aid = (int) DB::value("SELECT id FROM attachments WHERE attachable_type='contact' AND attachable_id=?", [$id]);
        Assert::true($aid > 0, 'attachment saved');
        Assert::status(200, $c->get("/attachments/$aid"));
        $c->request('POST', "/records/contact/$id/attachments", [], [], null, ['file' => $tmpFile('<?php echo 1;', 'evil.php')]);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM attachments WHERE attachable_id=? AND attachable_type='contact'", [$id]), 'php rejected');
        Assert::status(200, $c->get("/contacts/$id"));
        App\Services\Comm\Mailer::$fakeOutbox = [];
        $c->post("/records/contact/$id/send/email", ['subject' => 'Hi <b>', 'body' => 'Hello there']);
        Assert::equals(1, count(App\Services\Comm\Mailer::$fakeOutbox), 'email sent');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM activities WHERE subject_type='contact' AND subject_id=? AND type='email'", [$id]));
        $c->post("/records/contact/$id/send/whatsapp", ['text' => 'Hi']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE channel='whatsapp' AND related_id=? AND status='failed'", [$id]), 'wa failure logged');
        $c->post("/attachments/$aid/delete");
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM attachments WHERE id=?', [$aid]));
        $c->post("/notes/$nid/delete");
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM notes WHERE id=?', [$nid]));
    },
    'tenant isolation for records and files' => function (TestClient $c, array $fx) use ($tmpFile) {
        $c->loginAs($fx['adminA']);
        $id = DB::insert('contacts', ['organization_id' => $fx['orgA'], 'first_name' => 'Secret', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->request('POST', "/records/contact/$id/attachments", [], [], null, ['file' => $tmpFile('secret', 'a.txt')]);
        $aid = (int) DB::value("SELECT id FROM attachments WHERE attachable_id=? AND attachable_type='contact'", [$id]);
        Assert::true($aid > 0, 'file');
        $stage = (int) DB::value('SELECT id FROM pipeline_stages WHERE organization_id=? LIMIT 1', [$fx['orgA']]);
        $pipe = (int) DB::value('SELECT pipeline_id FROM pipeline_stages WHERE id=?', [$stage]);
        $deal = DB::insert('deals', ['organization_id' => $fx['orgA'], 'pipeline_id' => $pipe, 'stage_id' => $stage, 'title' => 'A deal', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->loginAs($fx['adminB']);
        Assert::status(404, $c->get("/contacts/$id"));
        Assert::status(404, $c->get("/deals/$deal"));
        Assert::status(404, $c->get("/attachments/$aid"));
        Assert::notContains('Secret', $c->get('/contacts')->body);
        $c->post("/contacts/$id", ['first_name' => 'Hacked']);
        Assert::equals('Secret', DB::value('SELECT first_name FROM contacts WHERE id=?', [$id]));
        $c->post("/records/contact/$id/notes", ['body' => 'x']);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM notes WHERE notable_id=? AND notable_type='contact'", [$id]));
        Assert::status(404, $c->get("/records/contact/$id/privacy-export"));
    },
    'sales executive sees only own contacts' => function (TestClient $c, array $fx) {
        $mine = DB::insert('contacts', ['organization_id' => $fx['orgA'], 'first_name' => 'MineOnly', 'owner_id' => $fx['salesA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $other = DB::insert('contacts', ['organization_id' => $fx['orgA'], 'first_name' => 'OtherPersons', 'owner_id' => $fx['salesA2'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->loginAs($fx['salesA']);
        $list = $c->get('/contacts');
        Assert::contains('MineOnly', $list->body);
        Assert::notContains('OtherPersons', $list->body);
        Assert::status(404, $c->get("/contacts/$other"));
        Assert::status(200, $c->get("/contacts/$mine"));
        Assert::status(403, $c->get('/contacts/export'));
        Assert::status(403, $c->post("/contacts/$mine/delete"));
    },
    'csv import: preview, import, duplicates skipped' => function (TestClient $c, array $fx) use ($tmpFile) {
        $c->loginAs($fx['adminA']);
        DB::insert('leads', ['organization_id' => $fx['orgA'], 'full_name' => 'Existing', 'email' => 'dupe@x.test', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        Assert::status(200, $c->get('/leads/import'));
        Assert::contains('first_name', $c->get('/leads/import/template')->body);
        $csv = "Name,E-mail,Mobile,Company,Source,Priority,Budget\nAlpha One,alpha@x.test,+44 7700 900123,Acme,Website,high,5000\nDupe Person,dupe@x.test,,,,,\nBeta Two,beta@x.test,,,,urgent,\n";
        $r = $c->request('POST', '/leads/import/preview', [], [], null, ['file' => $tmpFile($csv, 'leads.csv')]);
        Assert::status(200, $r);
        Assert::contains('Map columns', $r->body);
        preg_match('/name="token" value="([a-f0-9]+)"/', $r->body, $m);
        Assert::true(!empty($m[1]), 'token');
        Assert::contains('value="full_name" selected', $r->body, 'auto-mapped name');
        $before = (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id=?', [$fx['orgA']]);
        $c->post('/leads/import', ['token' => $m[1], 'mapping' => ['full_name', 'email', 'phone', 'company_name', 'source', 'priority', 'value'], 'dedupe' => 'skip']);
        Assert::equals($before + 2, (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id=?', [$fx['orgA']]), 'two created');
        $alpha = DB::first("SELECT * FROM leads WHERE email='alpha@x.test'");
        Assert::equals('high', $alpha['priority']);
        Assert::equals('+447700900123', $alpha['phone']);
        Assert::equals(5000.0, (float) $alpha['value']);
        Assert::equals('website', DB::value('SELECT slug FROM lead_sources WHERE id=?', [$alpha['source_id']]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM leads WHERE email='dupe@x.test'"), 'duplicate skipped');
        // .xlsx import goes through the built-in zip reader (no zip extension needed)
        $book = App\Services\Exporter::xlsx(['n' => 'Name', 'e' => 'Email', 'p' => 'Phone'], [['n' => 'Xavier Xlsx', 'e' => 'xavier@x.test', 'p' => '+1 555 010 4477'], ['n' => 'Yara Xlsx', 'e' => 'yara@x.test', 'p' => '']]);
        $r = $c->request('POST', '/leads/import/preview', [], [], null, ['file' => $tmpFile($book, 'leads.xlsx')]);
        Assert::status(200, $r);
        preg_match('/name="token" value="([a-f0-9]+)"/', $r->body, $m);
        $c->post('/leads/import', ['token' => $m[1], 'mapping' => ['full_name', 'email', 'phone'], 'dedupe' => 'skip']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM leads WHERE email='xavier@x.test' AND full_name='Xavier Xlsx'"), 'xlsx row imported');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM leads WHERE email='yara@x.test'"));
        $c->request('POST', '/contacts/import', [], [], null, ['file' => $tmpFile("first_name,email,company\nImp,imp@x.test,ImpCo\n", 'c.csv')]);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM contacts WHERE email='imp@x.test'"));
    },
    'privacy export and erasure' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $id = DB::insert('contacts', ['organization_id' => $fx['orgA'], 'first_name' => 'Gdpr', 'email' => 'gdpr@x.test', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        DB::insert('notes', ['organization_id' => $fx['orgA'], 'notable_type' => 'contact', 'notable_id' => $id, 'body' => 'private', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $r = $c->get("/records/contact/$id/privacy-export");
        Assert::status(200, $r);
        Assert::contains('gdpr@x.test', $r->body);
        $c->post("/records/contact/$id/erase", ['confirm' => 'nope']);
        Assert::equals('gdpr@x.test', DB::value('SELECT email FROM contacts WHERE id=?', [$id]), 'needs confirmation');
        $c->post("/records/contact/$id/erase", ['confirm' => 'ERASE']);
        Assert::true(DB::value('SELECT email FROM contacts WHERE id=?', [$id]) === null, 'email erased');
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM notes WHERE notable_type='contact' AND notable_id=?", [$id]));
        Assert::equals(2, (int) DB::value('SELECT COUNT(*) FROM privacy_requests WHERE subject_id=?', [$id]));
        Assert::status(200, $c->get('/settings/data-export'));
    },
    'web form submission creates lead' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $r = $c->ajax('POST', '/settings/web-form/regenerate');
        $key = json_decode($r->body, true)['key'] ?? null;
        Assert::true((bool) $key, 'key generated: ' . $r->status . ' ' . substr($r->body, 0, 200));
        $c->logout();
        $r = $c->request('POST', "/f/$key", ['full_name' => 'Web Visitor', 'email' => 'web@x.test', 'message' => 'Call me', 'consent' => '1']);
        Assert::status(200, $r);
        Assert::contains('Thank you', $r->body);
        $lead = DB::first("SELECT * FROM leads WHERE email='web@x.test'");
        Assert::true($lead && (int) $lead['organization_id'] === $fx['orgA'], 'lead in org A');
        Assert::equals(1, (int) $lead['consent_marketing']);
        Assert::equals('website', DB::value('SELECT slug FROM lead_sources WHERE id=?', [$lead['source_id']]));
        $c->request('POST', "/f/$key", ['full_name' => 'Bot', 'email' => 'bot@x.test', 'website_url' => 'spam']);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM leads WHERE email='bot@x.test'"), 'honeypot');
        Assert::status(404, $c->request('POST', '/f/wrongkeywrongkeywrong', ['email' => 'a@b.c']));
    },
    'page smoke: forms and filtered lists render' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $co = DB::insert('companies', ['organization_id' => $fx['orgA'], 'name' => 'SmokeCo', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $cu = DB::insert('customers', ['organization_id' => $fx['orgA'], 'name' => 'SmokeCust', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $pid = (int) DB::value('SELECT id FROM pipelines WHERE organization_id=? AND is_default=1', [$fx['orgA']]);
        $st = (int) DB::value('SELECT id FROM pipeline_stages WHERE pipeline_id=? ORDER BY sort_order LIMIT 1', [$pid]);
        $d = DB::insert('deals', ['organization_id' => $fx['orgA'], 'pipeline_id' => $pid, 'stage_id' => $st, 'title' => 'SmokeDeal', 'owner_id' => $fx['adminA'], 'company_id' => $co, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        foreach (["/companies/$co/edit", '/companies/create', '/customers/create', "/customers/$cu/edit", "/deals/$d/edit", "/deals?pipeline_id=$pid", "/deals/board?pipeline_id=$pid&q=Smoke", "/companies/$co", '/contacts/create?company_id=' . $co, '/companies/export?format=xls', '/customers/export'] as $u) {
            Assert::status(200, $c->get($u), $u);
        }
        $lead = DB::insert('leads', ['organization_id' => $fx['orgA'], 'full_name' => 'Lead Note', 'phone' => '+15551112222', 'owner_id' => $fx['adminA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->post("/records/lead/$lead/notes", ['body' => 'Spoke', 'kind' => 'call']);
        Assert::true(DB::value('SELECT last_contacted_at FROM leads WHERE id=?', [$lead]) !== null, 'lead touched');
        Assert::status(200, $c->get("/records/lead/$lead/privacy-export"));
    },
];
