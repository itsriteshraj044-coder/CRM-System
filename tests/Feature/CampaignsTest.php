<?php
use App\Core\DB;
use App\Services\Campaigns;
use App\Services\Comm\Mailer;

/** Insert a lead in org A directly (fields default to a consenting lead with a unique email). */
$cmpLead = function (array $fx, array $data): int {
    $first = $data['first_name'] ?? 'Lead';
    $last = $data['last_name'] ?? 'Person';
    return DB::insert('leads', $data + [
        'organization_id' => $fx['orgA'], 'first_name' => $first, 'last_name' => $last, 'full_name' => trim("$first $last"),
        'email' => 'lead-' . bin2hex(random_bytes(4)) . '@cmp.test', 'consent_marketing' => 1, 'owner_id' => $fx['salesA'],
        'created_at' => DB::now(), 'updated_at' => DB::now(),
    ]);
};

/** A user in org A with an "own" data scope and campaign view/create/send permissions (created once). */
$cmpScopedUser = function (array $fx): int {
    $org = $fx['orgA'];
    $roleId = (int) DB::value("SELECT id FROM roles WHERE organization_id = ? AND slug = 'cmp-own-sender'", [$org]);
    if (!$roleId) {
        $roleId = DB::insert('roles', ['organization_id' => $org, 'name' => 'Campaign sender (own)', 'slug' => 'cmp-own-sender', 'data_scope' => 'own', 'is_admin' => 0, 'is_system' => 0, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        foreach (['campaigns.view', 'campaigns.create', 'campaigns.send'] as $perm) {
            DB::query('INSERT IGNORE INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE `key` = ?', [$roleId, $perm]);
        }
    }
    $userId = (int) DB::value('SELECT id FROM users WHERE email = ?', ['cmp-own@a.test']);
    if (!$userId) {
        $userId = DB::insert('users', ['organization_id' => $org, 'role_id' => $roleId, 'name' => 'Olive Own', 'email' => 'cmp-own@a.test', 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'calendar_token' => bin2hex(random_bytes(12)), 'created_at' => DB::now(), 'updated_at' => DB::now()]);
    }
    return $userId;
};

/** Create a campaign over HTTP as the logged-in user and return its row. */
$cmpCreate = function (TestClient $c, array $data): array {
    $r = $c->post('/campaigns', $data + ['channel' => 'email']);
    $row = DB::first('SELECT * FROM campaigns WHERE name = ? ORDER BY id DESC LIMIT 1', [$data['name']]);
    Assert::true($row !== null, 'campaign created: ' . $data['name'] . ' (HTTP ' . $r->status . ' ' . ($r->headers['Location'] ?? '') . ')');
    Assert::redirectTo('/campaigns/' . $row['id'], $r);
    return $row;
};

$cmpOutboxTo = fn (string $email): array => array_values(array_filter(Mailer::$fakeOutbox ?? [], fn ($m) => $m['to'] === $email));

$cmpCount = function (TestClient $c, array $query): array {
    $r = $c->ajax('GET', '/campaigns/audience', $query);
    Assert::status(200, $r, 'audience count');
    $data = json_decode($r->body, true);
    Assert::true(is_array($data), 'audience count returns JSON');
    return $data;
};

return [
    'placeholders render per recipient; templates can be created, edited and deleted' => function (TestClient $c, array $fx) {
        $vars = ['first_name' => 'Priya', 'last_name' => 'Sharma', 'full_name' => 'Priya Sharma', 'company' => 'Acme', 'city' => '', 'owner_name' => 'Sam', 'org_name' => 'Org A'];
        Assert::equals('Hi Priya Sharma (Acme) from Org A — owner Sam, city , {{unknown}}',
            Campaigns::render('Hi {{first_name}} {{ last_name }} ({{company}}) from {{org_name}} — owner {{owner_name}}, city {{city}}, {{unknown}}', $vars));
        Assert::equals('Dear Priya Sharma', Campaigns::render('Dear {{full_name}}', $vars));
        $html = Campaigns::emailHtml("Hello {{first_name}}\n<b>bold</b>", $vars, 'http://crm.test/u/x.y');
        Assert::contains('Hello Priya<br />', $html);
        Assert::contains('&lt;b&gt;bold&lt;/b&gt;', $html, 'body is escaped');
        Assert::contains('http://crm.test/u/x.y', $html);

        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/campaigns/templates/create'));
        Assert::redirectTo('/campaigns/templates', $c->post('/campaigns/templates', ['name' => 'CMP Welcome', 'channel' => 'email', 'subject' => 'Welcome {{first_name}}', 'body' => 'Hello {{full_name}}, greetings from {{org_name}}.']));
        $t = DB::first("SELECT * FROM message_templates WHERE name = 'CMP Welcome'");
        Assert::true($t !== null, 'template stored');
        Assert::equals($fx['orgA'], (int) $t['organization_id']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'message_template.created' AND entity_id = ?", [$t['id']]));
        // email templates need a subject; whatsapp templates drop it
        $c->post('/campaigns/templates', ['name' => 'CMP No subject', 'channel' => 'email', 'body' => 'x']);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM message_templates WHERE name = 'CMP No subject'"));
        $c->post('/campaigns/templates', ['name' => 'CMP WhatsApp', 'channel' => 'whatsapp', 'subject' => 'ignored', 'body' => 'Hi {{first_name}}']);
        Assert::true(DB::value("SELECT subject FROM message_templates WHERE name = 'CMP WhatsApp'") === null, 'non-email template has no subject');

        $list = $c->get('/campaigns/templates');
        Assert::status(200, $list);
        Assert::contains('CMP Welcome', $list->body);
        Assert::status(200, $c->get('/campaigns/templates/' . $t['id'] . '/edit'));
        $create = $c->get('/campaigns/create', ['template_id' => $t['id']]);
        Assert::status(200, $create);
        Assert::contains('Welcome {{first_name}}', $create->body, 'template prefilled into the builder');
        Assert::redirectTo('/campaigns/templates', $c->post('/campaigns/templates/' . $t['id'], ['name' => 'CMP Welcome v2', 'channel' => 'email', 'subject' => 'Hey {{first_name}}', 'body' => 'Body v2']));
        Assert::equals('CMP Welcome v2', DB::value('SELECT name FROM message_templates WHERE id = ?', [$t['id']]));

        // another organization cannot see or change it
        $c->loginAs($fx['adminB']);
        Assert::status(404, $c->get('/campaigns/templates/' . $t['id'] . '/edit'));
        Assert::status(404, $c->post('/campaigns/templates/' . $t['id'] . '/delete'));
        Assert::notContains('CMP Welcome', $c->get('/campaigns/templates')->body);

        $c->loginAs($fx['adminA']);
        Assert::redirectTo('/campaigns/templates', $c->post('/campaigns/templates/' . $t['id'] . '/delete'));
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM message_templates WHERE id = ?', [$t['id']]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'message_template.deleted' AND entity_id = ?", [$t['id']]));
    },

    'audience count honours marketing consent, unsubscribes and the sender data scope' => function (TestClient $c, array $fx) use ($cmpLead, $cmpScopedUser, $cmpCount) {
        $own = $cmpScopedUser($fx);
        $city = 'CmpCount-' . bin2hex(random_bytes(3));
        $cmpLead($fx, ['city' => $city, 'first_name' => 'Ok', 'phone' => '+91 98765 43210']);
        $cmpLead($fx, ['city' => $city, 'first_name' => 'NoConsent', 'consent_marketing' => 0]);
        $unsubEmail = 'unsub-' . bin2hex(random_bytes(4)) . '@cmp.test';
        $cmpLead($fx, ['city' => $city, 'first_name' => 'Unsub', 'email' => $unsubEmail]);
        DB::insert('marketing_unsubscribes', ['organization_id' => $fx['orgA'], 'channel' => 'email', 'address' => $unsubEmail, 'source' => 'test', 'created_at' => DB::now()]);
        $cmpLead($fx, ['city' => $city, 'first_name' => 'NoEmail', 'email' => null]);
        $cmpLead($fx, ['city' => $city, 'first_name' => 'Mine', 'owner_id' => $own]);

        $c->loginAs($fx['adminA']);
        $n = $cmpCount($c, ['channel' => 'email', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        Assert::equals(5, $n['matched'], 'matched');
        Assert::equals(1, $n['no_consent'], 'no consent excluded');
        Assert::equals(2, $n['eligible'], 'eligible');
        Assert::equals(1, $n['unsubscribed'], 'unsubscribed skipped');
        Assert::equals(1, $n['invalid'], 'missing email skipped');
        Assert::equals(2, $n['skipped']);
        $sms = $cmpCount($c, ['channel' => 'sms', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        Assert::equals(1, $sms['eligible'], 'only one consenting lead has a phone');
        $owner = $cmpCount($c, ['channel' => 'email', 'audience' => ['entity' => 'lead', 'city' => $city, 'owner_id' => $own]]);
        Assert::equals(1, $owner['eligible'], 'owner filter');

        // A user with an "own" data scope can only target records they own
        $c->loginAs($own);
        $n = $cmpCount($c, ['channel' => 'email', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        Assert::equals(1, $n['matched'], 'scoped matched');
        Assert::equals(1, $n['eligible'], 'scoped eligible');
        // Customers need no consent flag, but unsubscribes still apply
        $custUnsub = 'cust-unsub-' . bin2hex(random_bytes(4)) . '@cmp.test';
        foreach (['cust-' . bin2hex(random_bytes(4)) . '@cmp.test', $custUnsub] as $mail) {
            DB::insert('customers', ['organization_id' => $fx['orgA'], 'name' => 'Cust ' . $mail, 'email' => $mail, 'owner_id' => $own, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        }
        DB::insert('marketing_unsubscribes', ['organization_id' => $fx['orgA'], 'channel' => 'email', 'address' => $custUnsub, 'source' => 'test', 'created_at' => DB::now()]);
        $cu = $cmpCount($c, ['channel' => 'email', 'audience' => ['entity' => 'customer']]);
        Assert::equals(2, $cu['matched'], 'scoped customers matched');
        Assert::equals(0, $cu['no_consent']);
        Assert::equals(1, $cu['eligible'], 'customer eligible without consent flag');
        Assert::equals(1, $cu['unsubscribed']);

        // The same filters in another organization see nothing of org A
        $c->loginAs($fx['adminB']);
        $b = $cmpCount($c, ['channel' => 'email', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        Assert::equals(0, $b['matched'], 'org B sees no org A leads');
        // a foreign owner id is rejected
        $r = $c->ajax('GET', '/campaigns/audience', ['channel' => 'email', 'audience' => ['entity' => 'lead', 'owner_id' => $fx['salesA']]]);
        Assert::status(422, $r, 'foreign owner id');
    },

    'sending through the cron job delivers each message exactly once, even when run twice' => function (TestClient $c, array $fx) use ($cmpLead, $cmpCreate, $cmpOutboxTo) {
        $city = 'CmpSend-' . bin2hex(random_bytes(3));
        $alice = 'alice-' . bin2hex(random_bytes(4)) . '@cmp.test';
        $bob = 'bob-' . bin2hex(random_bytes(4)) . '@cmp.test';
        $gone = 'gone-' . bin2hex(random_bytes(4)) . '@cmp.test';
        $cmpLead($fx, ['city' => $city, 'first_name' => 'Alice', 'last_name' => 'Able', 'email' => $alice, 'company_name' => 'Able Co']);
        $cmpLead($fx, ['city' => $city, 'first_name' => 'Bob', 'last_name' => 'Baker', 'email' => strtoupper($bob)]);
        $cmpLead($fx, ['city' => $city, 'first_name' => 'Gone', 'email' => $gone]);
        DB::insert('marketing_unsubscribes', ['organization_id' => $fx['orgA'], 'channel' => 'email', 'address' => $gone, 'source' => 'test', 'created_at' => DB::now()]);

        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/campaigns/create'));
        $camp = $cmpCreate($c, ['name' => 'CMP Send once', 'subject' => 'Hello {{first_name}}', 'body' => "Hi {{full_name}} of {{company}},\nnews from {{org_name}}.", 'audience' => ['entity' => 'lead', 'city' => $city]]);
        $id = (int) $camp['id'];
        Assert::equals('draft', $camp['status']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'campaign.created' AND entity_id = ?", [$id]));
        $show = $c->get('/campaigns/' . $id);
        Assert::status(200, $show);
        Assert::contains('CMP Send once', $show->body);
        Assert::status(200, $c->get('/campaigns'));
        Assert::status(200, $c->get('/campaigns/' . $id . '/edit'));

        Mailer::$fakeOutbox = [];
        Assert::redirectTo('/campaigns/' . $id, $c->post('/campaigns/' . $id . '/send', ['mode' => 'now']));
        $row = DB::first('SELECT * FROM campaigns WHERE id = ?', [$id]);
        Assert::equals('sending', $row['status']);
        Assert::equals(3, (int) $row['total_recipients'], 'snapshot taken');
        Assert::equals(1, (int) $row['skipped_count'], 'unsubscribed address skipped');
        Assert::equals(0, count(Mailer::$fakeOutbox), 'nothing is sent inside the request');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'campaign.sent' AND entity_id = ?", [$id]));
        // the snapshot is taken once: a second send is refused
        $c->post('/campaigns/' . $id . '/send', ['mode' => 'now']);
        Assert::equals(3, (int) DB::value('SELECT COUNT(*) FROM campaign_recipients WHERE campaign_id = ?', [$id]));
        Assert::redirectTo('/campaigns/' . $id, $c->get('/campaigns/' . $id . '/edit'));

        App\Jobs\CampaignSender::run();
        App\Jobs\CampaignSender::run();
        $toAlice = $cmpOutboxTo($alice);
        Assert::equals(1, count($toAlice), 'alice got exactly one email');
        Assert::equals(1, count($cmpOutboxTo($bob)), 'bob got exactly one email (address normalised)');
        Assert::equals(0, count($cmpOutboxTo($gone)), 'unsubscribed address got nothing');
        Assert::equals('Hello Alice', $toAlice[0]['subject']);
        Assert::contains('Hi Alice Able of Able Co,<br />', $toAlice[0]['html']);
        Assert::contains('news from Org A.', $toAlice[0]['html']);
        Assert::contains('/u/', $toAlice[0]['html'], 'unsubscribe link included');

        $row = DB::first('SELECT * FROM campaigns WHERE id = ?', [$id]);
        Assert::equals('sent', $row['status']);
        Assert::equals(2, (int) $row['sent_count']);
        Assert::equals(0, (int) $row['failed_count']);
        Assert::equals(1, (int) $row['skipped_count']);
        Assert::true($row['finished_at'] !== null, 'finished_at set');
        Assert::equals(2, (int) DB::value("SELECT COUNT(*) FROM campaign_recipients WHERE campaign_id = ? AND status = 'sent' AND sent_at IS NOT NULL", [$id]));
        Assert::equals(2, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE related_type = 'campaign' AND related_id = ? AND status = 'sent'", [$id]));

        $show = $c->get('/campaigns/' . $id, ['rstatus' => 'skipped']);
        Assert::status(200, $show);
        Assert::contains($gone, $show->body);
        Assert::contains('Unsubscribed', $show->body);
        Assert::notContains($alice, $show->body, 'recipient filter');
        // finished campaigns cannot be cancelled or re-sent
        $c->post('/campaigns/' . $id . '/cancel');
        Assert::equals('sent', DB::value('SELECT status FROM campaigns WHERE id = ?', [$id]));
    },

    'unsubscribe link works and later campaigns skip that address' => function (TestClient $c, array $fx) use ($cmpLead, $cmpCreate, $cmpOutboxTo) {
        $city = 'CmpUnsub-' . bin2hex(random_bytes(3));
        $email = 'optout-' . bin2hex(random_bytes(4)) . '@cmp.test';
        $cmpLead($fx, ['city' => $city, 'first_name' => 'Opal', 'email' => $email]);
        $c->loginAs($fx['adminA']);
        $first = $cmpCreate($c, ['name' => 'CMP Unsub first', 'subject' => 'News', 'body' => 'Hello {{first_name}}', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        $c->post('/campaigns/' . $first['id'] . '/send', ['mode' => 'now']);
        App\Jobs\CampaignSender::run();
        $mails = $cmpOutboxTo($email);
        Assert::equals(1, count($mails), 'first campaign delivered');
        Assert::true((bool) preg_match('#/u/([A-Za-z0-9_.-]+)#', $mails[0]['html'], $m), 'unsubscribe link in the email');
        $token = $m[1];

        $c->logout();
        $page = $c->get('/u/' . $token);
        Assert::status(200, $page);
        Assert::contains('Unsubscribe?', $page->body);
        Assert::notContains($email, $page->body, 'address is masked');
        $tampered = substr($token, 0, -1) . (substr($token, -1) === 'a' ? 'b' : 'a');
        Assert::status(404, $c->get('/u/' . $tampered), 'tampered token');
        Assert::status(404, $c->get('/u/' . App\Services\Campaigns::unsubscribeToken($fx['orgA'], 'email', 'someone-else@cmp.test') . 'x'), 'garbage token');
        $done = $c->post('/u/' . $token);
        Assert::status(200, $done);
        Assert::contains('You are unsubscribed', $done->body);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM marketing_unsubscribes WHERE organization_id = ? AND channel = 'email' AND address = ?", [$fx['orgA'], $email]));
        $c->post('/u/' . $token);
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM marketing_unsubscribes WHERE organization_id = ? AND address = ?', [$fx['orgA'], $email]), 'idempotent');
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM marketing_unsubscribes WHERE organization_id = ? AND address = ?', [$fx['orgB'], $email]), 'only that organization');
        Assert::contains('You are unsubscribed', $c->get('/u/' . $token)->body);

        $c->loginAs($fx['adminA']);
        $second = $cmpCreate($c, ['name' => 'CMP Unsub second', 'subject' => 'More news', 'body' => 'Hello again', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        $c->post('/campaigns/' . $second['id'] . '/send', ['mode' => 'now']);
        $r = DB::first('SELECT * FROM campaign_recipients WHERE campaign_id = ?', [$second['id']]);
        Assert::equals('skipped', $r['status']);
        Assert::equals('Unsubscribed', $r['error']);
        App\Jobs\CampaignSender::run();
        Assert::equals(1, count($cmpOutboxTo($email)), 'no further email after unsubscribing');
        Assert::equals('sent', DB::value('SELECT status FROM campaigns WHERE id = ?', [$second['id']]), 'campaign completes');
    },

    'another organization gets 404 for a campaign and cannot send, cancel or delete it' => function (TestClient $c, array $fx) use ($cmpCreate) {
        $c->loginAs($fx['adminA']);
        $camp = $cmpCreate($c, ['name' => 'CMP Org A private', 'subject' => 'S', 'body' => 'B', 'audience' => ['entity' => 'lead', 'city' => 'Nowhere-xyz']]);
        $id = (int) $camp['id'];
        $c->loginAs($fx['adminB']);
        Assert::status(404, $c->get('/campaigns/' . $id));
        Assert::status(404, $c->get('/campaigns/' . $id . '/edit'));
        Assert::status(404, $c->post('/campaigns/' . $id, ['name' => 'Hijacked', 'channel' => 'email', 'subject' => 'x', 'body' => 'x']));
        Assert::status(404, $c->post('/campaigns/' . $id . '/send', ['mode' => 'now']));
        Assert::status(404, $c->post('/campaigns/' . $id . '/cancel'));
        Assert::status(404, $c->post('/campaigns/' . $id . '/delete'));
        Assert::notContains('CMP Org A private', $c->get('/campaigns')->body);
        $row = DB::first('SELECT * FROM campaigns WHERE id = ?', [$id]);
        Assert::equals('draft', $row['status']);
        Assert::equals('CMP Org A private', $row['name']);
        Assert::true($row['deleted_at'] === null);
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM campaign_recipients WHERE campaign_id = ?', [$id]));
    },

    'permissions: view needed to open campaigns, send needed to send; schedule, cancel and delete are audited' => function (TestClient $c, array $fx) use ($cmpLead, $cmpCreate, $cmpOutboxTo) {
        $c->loginAs($fx['adminA']);
        $camp = $cmpCreate($c, ['name' => 'CMP Perms', 'subject' => 'S', 'body' => 'B', 'audience' => ['entity' => 'lead', 'city' => 'Nowhere-perm']]);
        $id = (int) $camp['id'];

        // sales executive: no campaigns.* at all
        $c->loginAs($fx['salesA']);
        Assert::status(403, $c->get('/campaigns'));
        Assert::status(403, $c->get('/campaigns/' . $id));
        Assert::status(403, $c->ajax('GET', '/campaigns/audience', ['channel' => 'email']));
        Assert::status(403, $c->get('/campaigns/templates'));
        // sales manager: campaigns.view only
        $c->loginAs($fx['managerA']);
        Assert::status(200, $c->get('/campaigns'));
        Assert::status(200, $c->get('/campaigns/templates'));
        Assert::status(403, $c->get('/campaigns/create'));
        Assert::status(403, $c->post('/campaigns', ['name' => 'CMP Manager', 'channel' => 'email', 'subject' => 'S', 'body' => 'B']));
        Assert::status(403, $c->post('/campaigns/' . $id . '/send', ['mode' => 'now']));
        Assert::status(403, $c->post('/campaigns/' . $id . '/cancel'));
        Assert::status(403, $c->post('/campaigns/' . $id . '/delete'));
        Assert::status(403, $c->post('/campaigns/templates', ['name' => 'CMP T', 'channel' => 'sms', 'body' => 'x']));
        Assert::equals('draft', DB::value('SELECT status FROM campaigns WHERE id = ?', [$id]));

        // schedule in the future: the job leaves it alone
        $c->loginAs($fx['adminA']);
        $c->post('/campaigns/' . $id . '/send', ['mode' => 'schedule', 'scheduled_at' => '2001-01-01T10:00']);
        Assert::equals('draft', DB::value('SELECT status FROM campaigns WHERE id = ?', [$id]), 'past schedule rejected');
        Assert::redirectTo('/campaigns/' . $id, $c->post('/campaigns/' . $id . '/send', ['mode' => 'schedule', 'scheduled_at' => gmdate('Y-m-d\TH:i', time() + 3 * 86400)]));
        Assert::equals('scheduled', DB::value('SELECT status FROM campaigns WHERE id = ?', [$id]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'campaign.scheduled' AND entity_id = ?", [$id]));
        App\Jobs\CampaignSender::run();
        Assert::equals('scheduled', DB::value('SELECT status FROM campaigns WHERE id = ?', [$id]), 'not due yet');
        Assert::redirectTo('/campaigns/' . $id, $c->post('/campaigns/' . $id . '/cancel'));
        Assert::equals('cancelled', DB::value('SELECT status FROM campaigns WHERE id = ?', [$id]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'campaign.cancelled' AND entity_id = ?", [$id]));
        Assert::redirectTo('/campaigns', $c->post('/campaigns/' . $id . '/delete'));
        Assert::true(DB::value('SELECT deleted_at FROM campaigns WHERE id = ?', [$id]) !== null, 'soft deleted');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'campaign.deleted' AND entity_id = ?", [$id]));
        Assert::status(404, $c->get('/campaigns/' . $id));

        // a scheduled campaign that is due is started and delivered by the job
        $city = 'CmpSched-' . bin2hex(random_bytes(3));
        $email = 'sched-' . bin2hex(random_bytes(4)) . '@cmp.test';
        $cmpLead($fx, ['city' => $city, 'first_name' => 'Sky', 'email' => $email]);
        $due = $cmpCreate($c, ['name' => 'CMP Due', 'subject' => 'Due {{first_name}}', 'body' => 'B', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        $c->post('/campaigns/' . $due['id'] . '/send', ['mode' => 'schedule', 'scheduled_at' => gmdate('Y-m-d\TH:i', time() + 3 * 86400)]);
        Assert::equals('scheduled', DB::value('SELECT status FROM campaigns WHERE id = ?', [$due['id']]));
        DB::update('campaigns', ['scheduled_at' => gmdate('Y-m-d H:i:s', time() - 60)], ['id' => $due['id']]);
        App\Jobs\CampaignSender::run();
        Assert::equals('sent', DB::value('SELECT status FROM campaigns WHERE id = ?', [$due['id']]));
        $mails = $cmpOutboxTo($email);
        Assert::equals(1, count($mails), 'scheduled campaign delivered once');
        Assert::equals('Due Sky', $mails[0]['subject']);
    },
];
