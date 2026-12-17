<?php
/** Fork C: tasks, calendar, notifications, automation, assignment rules, integrations, API keys, REST API. */

use App\Core\DB;
use App\Core\Http;
use App\Core\Tenant;
use App\Services\Automation\Automation;
use App\Services\LeadService;

$json = fn (App\Core\Response $r) => json_decode($r->body, true);

return [
    // ------------------------------------------------------------------ tasks
    'task create, list, update, complete, delete' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $r = $c->post('/tasks', ['title' => 'Call Acme', 'type' => 'call', 'priority' => 'high', 'due_at' => '2030-01-05T10:00', 'assigned_to' => $fx['salesA']]);
        Assert::redirectTo('/tasks', $r);
        $t = DB::first('SELECT * FROM tasks WHERE title = ? AND organization_id = ?', ['Call Acme', $fx['orgA']]);
        Assert::true($t !== null, 'task stored');
        Assert::equals($fx['salesA'], (int) $t['assigned_to']);
        Assert::true((int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'task.assigned'", [$fx['salesA']]) >= 1, 'assignee notified');
        $page = $c->get('/tasks', ['view' => 'all']);
        Assert::status(200, $page);
        Assert::contains('Call Acme', $page->body);
        $c->post('/tasks/' . $t['id'], ['title' => 'Call Acme Corp', 'type' => 'call', 'priority' => 'urgent', 'assigned_to' => $fx['salesA']]);
        Assert::equals('urgent', DB::value('SELECT priority FROM tasks WHERE id = ?', [$t['id']]));
        $c->post('/tasks/' . $t['id'] . '/complete');
        Assert::equals('completed', DB::value('SELECT status FROM tasks WHERE id = ?', [$t['id']]));
        $c->post('/tasks/' . $t['id'] . '/delete');
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM tasks WHERE id = ?', [$t['id']]));
    },
    'sales executive only sees own tasks and cannot assign to others' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $c->post('/tasks', ['title' => 'Secret task for Sara', 'type' => 'todo', 'priority' => 'low', 'assigned_to' => $fx['salesA2']]);
        $id = (int) DB::value('SELECT id FROM tasks WHERE title = ?', ['Secret task for Sara']);
        $c->loginAs($fx['salesA']);
        $page = $c->get('/tasks', ['view' => 'all']);
        Assert::status(200, $page);
        Assert::notContains('Secret task for Sara', $page->body);
        $r = $c->post('/tasks/' . $id, ['title' => 'Hijack', 'type' => 'todo', 'priority' => 'low']);
        Assert::status(403, $r);
        $r = $c->post('/tasks', ['title' => 'Push to Sara', 'type' => 'todo', 'priority' => 'low', 'assigned_to' => $fx['salesA2']]);
        Assert::status(403, $r);
    },
    'tasks reject related record from another organization' => function (TestClient $c, array $fx) {
        $leadB = Tenant::run($fx['orgB'], fn () => LeadService::create(['full_name' => 'B Lead'], ['skip_automation' => true]));
        $c->loginAs($fx['adminA']);
        $r = $c->post('/tasks', ['title' => 'Cross', 'type' => 'todo', 'priority' => 'low', 'related_type' => 'lead', 'related_id' => $leadB]);
        Assert::true($r->isRedirect());
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM tasks WHERE title = ?', ['Cross']));
    },

    // ------------------------------------------------------------------ calendar
    'calendar page and ICS feed' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $c->post('/tasks', ['title' => 'Demo, with comma; semi', 'type' => 'meeting', 'priority' => 'medium', 'due_at' => date('Y-m-d') . 'T15:00']);
        $r = $c->get('/calendar');
        Assert::status(200, $r);
        Assert::contains('Demo, with comma; semi', $r->body);
        $token = DB::value('SELECT calendar_token FROM users WHERE id = ?', [$fx['adminA']]);
        $c->logout();
        $ics = $c->get('/calendar/feed/' . $token . '.ics');
        Assert::status(200, $ics);
        Assert::contains('text/calendar', $ics->headers['Content-Type']);
        Assert::contains('BEGIN:VEVENT', $ics->body);
        Assert::contains('Demo\, with comma\; semi', $ics->body);
        Assert::status(404, $c->get('/calendar/feed/doesnotexist0000000000.ics'));
    },

    // ------------------------------------------------------------------ notifications
    'notifications feed, open and read all' => function (TestClient $c, array $fx) use ($json) {
        Tenant::run($fx['orgA'], function () use ($fx) {
            App\Services\Notifier::notify($fx['managerA'], 'test', 'Hello manager', 'Body text', '/tasks', false);
            App\Services\Notifier::notify($fx['managerA'], 'test', 'Evil link', '', 'https://evil.example', false);
        });
        $c->loginAs($fx['managerA']);
        $r = $c->ajax('GET', '/notifications/feed');
        Assert::status(200, $r);
        $d = $json($r);
        Assert::true($d['unread'] >= 2, 'unread count');
        Assert::equals('Evil link', $d['items'][0]['title']);
        $open = $c->get('/notifications/' . $d['items'][0]['id'] . '/open');
        Assert::redirectTo('/notifications', $open);
        $open2 = $c->get('/notifications/' . $d['items'][1]['id'] . '/open');
        Assert::redirectTo('/tasks', $open2);
        Assert::status(200, $c->get('/notifications'));
        $c->post('/notifications/read-all');
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL', [$fx['managerA']]));
        // cannot open someone else's notification
        $other = (int) DB::value('SELECT id FROM notifications WHERE user_id <> ? LIMIT 1', [$fx['managerA']]);
        if ($other) {
            $c->get('/notifications/' . $other . '/open');
            Assert::true(DB::value('SELECT read_at FROM notifications WHERE id = ?', [$other]) === null, 'foreign notification untouched');
        }
    },

    // ------------------------------------------------------------------ automation
    'workflow builder pages render' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/automation'));
        $r = $c->get('/automation/create');
        Assert::status(200, $r);
        Assert::contains('wf-canvas', $r->body);
        Assert::status(200, $c->get('/automation/logs'));
        $id = (int) DB::value('SELECT id FROM automation_workflows WHERE organization_id = ? LIMIT 1', [$fx['orgA']]);
        Assert::status(200, $c->get('/automation/' . $id . '/edit'));
    },
    'workflow create validates and runs on lead.created' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $bad = $c->post('/automation', ['name' => 'Bad', 'trigger_event' => 'lead.created', 'conditions' => '[]', 'actions' => json_encode([['type' => 'rm_rf']])]);
        Assert::true($bad->isRedirect());
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM automation_workflows WHERE name = 'Bad'"));
        $bad2 = $c->post('/automation', ['name' => 'Bad2', 'trigger_event' => 'lead.created', 'conditions' => '[]', 'actions' => json_encode([['type' => 'webhook', 'url' => 'http://127.0.0.1/admin']])]);
        Assert::true($bad2->isRedirect());
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM automation_workflows WHERE name = 'Bad2'"));

        $r = $c->post('/automation', [
            'name' => 'VIP lead flow', 'trigger_event' => 'lead.created', 'trigger_config' => '{}',
            'conditions' => json_encode([['field' => 'city', 'operator' => 'equals', 'value' => 'Pune']]),
            'actions' => json_encode([
                ['type' => 'create_task', 'title' => 'Call {{lead.full_name}}', 'task_type' => 'call', 'priority' => 'high', 'due_minutes' => 10, 'assign_to' => 'owner'],
                ['type' => 'notify_owner', 'title' => 'VIP: {{lead.full_name}}', 'body' => 'From {{lead.city}}'],
            ]),
        ]);
        Assert::redirectTo('/automation', $r);
        $wfId = (int) DB::value("SELECT id FROM automation_workflows WHERE name = 'VIP lead flow'");
        Assert::true($wfId > 0, 'workflow saved');

        $leadId = Tenant::run($fx['orgA'], fn () => LeadService::create(['full_name' => 'Priya Pune', 'city' => 'Pune', 'owner_id' => $fx['salesA']]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM tasks WHERE related_type = 'lead' AND related_id = ? AND title = 'Call Priya Pune'", [$leadId]));
        Assert::equals('success', DB::value('SELECT status FROM automation_logs WHERE workflow_id = ? ORDER BY id DESC LIMIT 1', [$wfId]));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = 'VIP: Priya Pune'", [$fx['salesA']]) === 1, 'owner notified');

        // non-matching condition → nothing
        $other = Tenant::run($fx['orgA'], fn () => LeadService::create(['full_name' => 'Delhi Dev', 'city' => 'Delhi']));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM tasks WHERE related_type = 'lead' AND related_id = ? AND title LIKE 'Call %'", [$other]));

        // test endpoint
        $t = $c->ajax('POST', '/automation/' . $wfId . '/test', ['subject_id' => $leadId]);
        Assert::status(200, $t);
        Assert::true(json_decode($t->body, true)['ran'] === true, 'test ran');
        // toggle off → no longer fires
        $c->post('/automation/' . $wfId . '/toggle');
        Assert::equals(0, (int) DB::value('SELECT is_active FROM automation_workflows WHERE id = ?', [$wfId]));
    },
    'wait action queues remaining steps and cron runs them' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $c->post('/automation', ['name' => 'Delayed note', 'trigger_event' => 'lead.created', 'conditions' => json_encode([['field' => 'city', 'operator' => 'equals', 'value' => 'Goa']]),
            'actions' => json_encode([['type' => 'wait', 'minutes' => 30], ['type' => 'add_note', 'body' => 'Checked in on {{lead.full_name}}']])]);
        $wfId = (int) DB::value("SELECT id FROM automation_workflows WHERE name = 'Delayed note'");
        $leadId = Tenant::run($fx['orgA'], fn () => LeadService::create(['full_name' => 'Gina Goa', 'city' => 'Goa']));
        $job = DB::first('SELECT * FROM automation_queue WHERE workflow_id = ? AND subject_id = ?', [$wfId, $leadId]);
        Assert::true($job && $job['status'] === 'pending', 'queued');
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM notes WHERE notable_type = 'lead' AND notable_id = ?", [$leadId]));
        DB::update('automation_queue', ['run_at' => gmdate('Y-m-d H:i:s', time() - 60)], ['id' => $job['id']]);
        Automation::cron();
        Assert::equals('done', DB::value('SELECT status FROM automation_queue WHERE id = ?', [$job['id']]));
        Assert::equals('Checked in on Gina Goa', DB::value("SELECT body FROM notes WHERE notable_type = 'lead' AND notable_id = ?", [$leadId]));
    },
    'not-contacted time trigger fires once' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        $c->post('/automation', ['name' => 'Stale lead alert', 'trigger_event' => 'lead.not_contacted', 'trigger_config' => json_encode(['minutes' => 15]),
            'conditions' => json_encode([['field' => 'city', 'operator' => 'equals', 'value' => 'Nagpur']]),
            'actions' => json_encode([['type' => 'notify_user', 'user_id' => $fx['managerA'], 'title' => 'Stale: {{lead.full_name}}', 'body' => '']])]);
        $wfId = (int) DB::value("SELECT id FROM automation_workflows WHERE name = 'Stale lead alert'");
        Assert::equals(15, json_decode((string) DB::value('SELECT trigger_config FROM automation_workflows WHERE id = ?', [$wfId]), true)['minutes']);
        $leadId = Tenant::run($fx['orgA'], fn () => LeadService::create(['full_name' => 'Nina Nagpur', 'city' => 'Nagpur']));
        Automation::cron();
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM automation_logs WHERE workflow_id = ?', [$wfId]), 'too early');
        DB::update('leads', ['created_at' => gmdate('Y-m-d H:i:s', time() - 3600)], ['id' => $leadId]);
        Automation::cron();
        Automation::cron();
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM automation_logs WHERE workflow_id = ?', [$wfId]), 'fired exactly once');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = 'Stale: Nina Nagpur'", [$fx['managerA']]));
    },

    // ------------------------------------------------------------------ assignment
    'round-robin assignment rule alternates and test endpoint dry-runs' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/assignment-rules'));
        $instagram = (int) DB::value("SELECT id FROM lead_sources WHERE organization_id = ? AND slug = 'instagram-ads'", [$fx['orgA']]);
        $r = $c->post('/assignment-rules', ['name' => 'IG round robin', 'method' => 'round_robin', 'user_ids' => [$fx['salesA'], $fx['salesA2']], 'priority' => 1,
            'conditions' => json_encode([['field' => 'source', 'operator' => 'equals', 'value' => (string) $instagram]])]);
        Assert::redirectTo('/assignment-rules', $r);
        $ruleId = (int) DB::value("SELECT id FROM lead_assignment_rules WHERE name = 'IG round robin'");
        $owners = [];
        foreach ([1, 2, 3] as $i) {
            $lid = Tenant::run($fx['orgA'], fn () => LeadService::create(['full_name' => "IG $i", 'source_id' => $instagram], ['auto_assign' => true, 'skip_automation' => true]));
            $owners[] = (int) DB::value('SELECT owner_id FROM leads WHERE id = ?', [$lid]);
        }
        Assert::equals([$fx['salesA'], $fx['salesA2'], $fx['salesA']], $owners, 'alternates');
        $before = DB::first('SELECT last_user_id, assigned_count FROM lead_assignment_rules WHERE id = ?', [$ruleId]);
        $t = $c->ajax('POST', '/assignment-rules/test', ['lead' => ['source' => (string) $instagram]]);
        Assert::status(200, $t);
        $d = json_decode($t->body, true);
        Assert::equals('IG round robin', $d['rule']);
        Assert::equals($fx['salesA2'], $d['user_id']);
        Assert::equals($before, DB::first('SELECT last_user_id, assigned_count FROM lead_assignment_rules WHERE id = ?', [$ruleId]), 'dry run did not advance pointer');
        // rule with other-tenant user is rejected
        $r = $c->post('/assignment-rules', ['name' => 'Bad users', 'method' => 'round_robin', 'user_ids' => [$fx['salesB']], 'conditions' => '[]']);
        Assert::true($r->isRedirect());
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM lead_assignment_rules WHERE name = 'Bad users'"));
        $c->post('/assignment-rules/' . $ruleId . '/toggle');
        Assert::equals(0, (int) DB::value('SELECT is_active FROM lead_assignment_rules WHERE id = ?', [$ruleId]));
        $c->ajax('POST', '/assignment-rules/reorder', ['ids' => [$ruleId]]);
        $c->post('/assignment-rules/' . $ruleId . '/delete');
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM lead_assignment_rules WHERE id = ?', [$ruleId]));
    },
    'sales executive cannot manage assignment rules' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['salesA']);
        Assert::status(403, $c->get('/assignment-rules'));
    },

    // ------------------------------------------------------------------ integrations
    'integrations save encrypted config and tests handle failures' => function (TestClient $c, array $fx) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/integrations'));
        $r = $c->post('/integrations/whatsapp', ['phone_number_id' => '1234567890', 'business_account_id' => '', 'access_token' => 'EAAG-secret-token', 'is_active' => '1']);
        Assert::redirectTo('/integrations', $r);
        $raw = DB::value("SELECT config FROM integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$fx['orgA']]);
        Assert::true(str_starts_with($raw, 'enc:v1:'), 'encrypted');
        Assert::notContains('EAAG-secret-token', $raw);
        // page never renders the secret
        Assert::notContains('EAAG-secret-token', $c->get('/integrations')->body);
        // keep secret when left blank
        $c->post('/integrations/whatsapp', ['phone_number_id' => '1234567891', 'access_token' => '', 'is_active' => '1']);
        $cfg = App\Core\Crypto::decryptArray(DB::value("SELECT config FROM integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$fx['orgA']]));
        Assert::equals('EAAG-secret-token', $cfg['access_token']);

        Http::$fake = fn ($m, $u) => ['status' => 400, 'body' => json_encode(['error' => ['message' => 'Invalid OAuth access token.']])];
        $t = $c->ajax('POST', '/integrations/whatsapp/test');
        Assert::status(422, $t);
        Assert::contains('Invalid OAuth', $t->body);
        Assert::equals('error', DB::value("SELECT status FROM integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$fx['orgA']]));
        Http::$fake = fn ($m, $u) => ['status' => 200, 'body' => json_encode(['display_phone_number' => '+1 555 0100', 'verified_name' => 'Org A'])];
        $t = $c->ajax('POST', '/integrations/whatsapp/test');
        Assert::status(200, $t);
        Assert::equals('connected', DB::value("SELECT status FROM integrations WHERE organization_id = ? AND provider = 'whatsapp'", [$fx['orgA']]));

        // Twilio SMS
        $c->post('/integrations/sms', ['driver' => 'twilio', 'account_sid' => 'AC' . str_repeat('a', 32), 'auth_token' => 'tok', 'from' => '+15550001', 'is_active' => '1']);
        $calls = [];
        Http::$fake = function ($m, $u, $o) use (&$calls) { $calls[] = [$m, $u, $o]; return ['status' => 201, 'body' => json_encode(['sid' => 'SM123'])]; };
        $t = $c->ajax('POST', '/integrations/sms/test', ['to' => '+15557778888']);
        Assert::status(200, $t);
        Assert::contains('api.twilio.com', $calls[0][1]);
        Assert::equals('sent', DB::value("SELECT status FROM message_logs WHERE organization_id = ? AND channel = 'sms' ORDER BY id DESC LIMIT 1", [$fx['orgA']]));
        Http::$fake = fn () => ['status' => 401, 'body' => json_encode(['message' => 'Authenticate'])];
        $t = $c->ajax('POST', '/integrations/sms/test', ['to' => '+15557778888']);
        Assert::status(422, $t);
        Http::$fake = null;
        Assert::status(200, $c->get('/integrations/messages', ['channel' => 'sms']));
        $c->post('/integrations/sms/disconnect');
        Assert::equals(null, DB::value("SELECT config FROM integrations WHERE organization_id = ? AND provider = 'sms'", [$fx['orgA']]));
        // sales exec cannot manage
        $c->loginAs($fx['salesA']);
        Assert::status(403, $c->post('/integrations/smtp', ['host' => 'x']));
    },

    // ------------------------------------------------------------------ API
    'api keys and REST API v1' => function (TestClient $c, array $fx) use ($json) {
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/api-keys'));
        $c->post('/api-keys', ['name' => 'Website', 'expires_in' => 'never']);
        $page = $c->get('/api-keys');
        preg_match('/value="(nx_[A-Za-z0-9_-]+)"/', $page->body, $m);
        Assert::true(!empty($m[1]), 'token shown once');
        $token = $m[1];
        Assert::notContains($token, $c->get('/api-keys')->body, 'not shown twice');
        $c->logout();
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];

        Assert::status(401, $c->json('GET', '/api/v1/me'));
        Assert::status(401, $c->json('GET', '/api/v1/me', [], ['HTTP_AUTHORIZATION' => 'Bearer nx_wrong']));
        $me = $c->json('GET', '/api/v1/me', [], $auth);
        Assert::status(200, $me);
        Assert::equals('admin@a.test', $json($me)['data']['email']);
        Assert::status(200, $c->json('GET', '/api/v1/reference', [], $auth));

        $cr = $c->json('POST', '/api/v1/leads', ['full_name' => 'Api Person', 'email' => 'API@Example.com', 'phone' => '+1 555 222 3333'], $auth);
        Assert::status(201, $cr);
        $lead = $json($cr)['data'];
        Assert::equals('api@example.com', $lead['email']);
        Assert::true(!isset($lead['organization_id']), 'organization_id hidden');
        Assert::equals('API', $lead['source']);
        $dup = $c->json('POST', '/api/v1/leads?dedupe=1', ['full_name' => 'Again', 'email' => 'api@example.com'], $auth);
        Assert::status(409, $dup);
        Assert::equals($lead['id'], $json($dup)['existing_id']);
        Assert::status(422, $c->json('POST', '/api/v1/leads', ['email' => 'not-an-email'], $auth));

        $list = $c->json('GET', '/api/v1/leads?q=Api%20Person', [], $auth);
        Assert::status(200, $list);
        Assert::equals(1, $json($list)['meta']['total']);
        $up = $c->json('PUT', '/api/v1/leads/' . $lead['id'], ['city' => 'Austin', 'priority' => 'high'], $auth);
        Assert::status(200, $up);
        Assert::equals('Austin', $json($up)['data']['city']);
        Assert::status(201, $c->json('POST', '/api/v1/leads/' . $lead['id'] . '/notes', ['body' => 'Called via API'], $auth));

        // cross-tenant
        $leadB = Tenant::run($fx['orgB'], fn () => LeadService::create(['full_name' => 'Org B secret'], ['skip_automation' => true]));
        Assert::status(404, $c->json('GET', '/api/v1/leads/' . $leadB, [], $auth));
        Assert::status(404, $c->json('PUT', '/api/v1/leads/' . $leadB, ['city' => 'x'], $auth));
        $statusB = (int) DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? LIMIT 1', [$fx['orgB']]);
        Assert::status(422, $c->json('PUT', '/api/v1/leads/' . $lead['id'], ['status_id' => $statusB], $auth));

        // contacts / deals / tasks
        $ct = $c->json('POST', '/api/v1/contacts', ['first_name' => 'Cara', 'email' => 'cara@example.com'], $auth);
        Assert::status(201, $ct);
        Assert::status(200, $c->json('GET', '/api/v1/contacts/' . $json($ct)['data']['id'], [], $auth));
        $dl = $c->json('POST', '/api/v1/deals', ['title' => 'API deal', 'value' => 5000, 'contact_id' => $json($ct)['data']['id']], $auth);
        Assert::status(201, $dl);
        $deal = $json($dl)['data'];
        $won = (int) DB::value('SELECT id FROM pipeline_stages WHERE pipeline_id = ? AND is_won = 1', [$deal['pipeline_id']]);
        $mv = $c->json('PUT', '/api/v1/deals/' . $deal['id'], ['stage_id' => $won], $auth);
        Assert::status(200, $mv);
        Assert::equals('won', $json($mv)['data']['status']);
        Assert::status(200, $c->json('GET', '/api/v1/deals', [], $auth));
        Assert::status(201, $c->json('POST', '/api/v1/tasks', ['title' => 'API task', 'related_type' => 'lead', 'related_id' => $lead['id']], $auth));
        Assert::status(200, $c->json('GET', '/api/v1/tasks', [], $auth));

        Assert::status(200, $c->json('DELETE', '/api/v1/leads/' . $lead['id'], [], $auth));
        Assert::status(404, $c->json('GET', '/api/v1/leads/' . $lead['id'], [], $auth));

        // revoke
        $c->loginAs($fx['adminA']);
        $kid = (int) DB::value("SELECT id FROM api_keys WHERE name = 'Website'");
        $c->post('/api-keys/' . $kid . '/revoke');
        $c->logout();
        Assert::status(401, $c->json('GET', '/api/v1/me', [], $auth));
    },
    'api respects permissions of key owner' => function (TestClient $c, array $fx) use ($json) {
        // a sales exec key: create via DB for speed
        $token = 'nx_' . App\Core\Crypto::randomToken(32);
        Tenant::run($fx['orgA'], fn () => App\Models\ApiKey::create(['user_id' => $fx['salesA'], 'name' => 'exec', 'key_prefix' => substr($token, 0, 10), 'key_hash' => App\Core\Crypto::hashToken($token)]));
        $auth = ['HTTP_AUTHORIZATION' => 'Bearer ' . $token];
        $mine = Tenant::run($fx['orgA'], fn () => LeadService::create(['full_name' => 'Mine', 'owner_id' => $fx['salesA']], ['skip_automation' => true]));
        $theirs = Tenant::run($fx['orgA'], fn () => LeadService::create(['full_name' => 'Theirs', 'owner_id' => $fx['salesA2']], ['skip_automation' => true]));
        Assert::status(200, $c->json('GET', '/api/v1/leads/' . $mine, [], $auth));
        Assert::status(404, $c->json('GET', '/api/v1/leads/' . $theirs, [], $auth));
        Assert::status(403, $c->json('DELETE', '/api/v1/leads/' . $mine, [], $auth));
    },
];
