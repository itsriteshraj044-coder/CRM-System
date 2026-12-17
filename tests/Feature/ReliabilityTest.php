<?php
use App\Core\DB;
use App\Core\Http;
use App\Core\Tenant;
use App\Services\Automation\Automation;
use App\Services\LeadService;
use App\Services\Meta\WebhookProcessor;

return [
    'wait/resume ping-pong between workflows stops at the chain limit' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $statuses = DB::select('SELECT id, name FROM lead_statuses WHERE organization_id = ? AND is_won = 0 AND is_lost = 0 ORDER BY sort_order LIMIT 2', [$org]);
        [$a, $b] = $statuses;
        $mk = fn (string $name, array $from, array $to) => DB::insert('automation_workflows', [
            'organization_id' => $org, 'name' => $name, 'trigger_event' => 'lead.status_changed', 'is_active' => 1,
            'conditions' => json_encode([['field' => 'status', 'operator' => 'equals', 'value' => (string) $from['id']], ['field' => 'city', 'operator' => 'equals', 'value' => 'Loopville']]),
            'actions' => json_encode([['type' => 'wait', 'minutes' => 1], ['type' => 'update_lead', 'field' => 'status_id', 'value' => $to['id']]]),
            'created_at' => DB::now(), 'updated_at' => DB::now(),
        ]);
        $w1 = $mk('Ping', $a, $b);
        $w2 = $mk('Pong', $b, $a);
        $lead = Tenant::run($org, fn () => LeadService::create(['full_name' => 'Loop Lead', 'city' => 'Loopville', 'status_id' => $b['id']], ['notify' => false]));
        Tenant::run($org, fn () => LeadService::update($lead, ['status_id' => $a['id']], true)); // starts the ping-pong
        for ($i = 0; $i < 15; $i++) {
            DB::query("UPDATE automation_queue SET run_at = ? WHERE status = 'pending' AND workflow_id IN (?, ?)", [gmdate('Y-m-d H:i:s', time() - 60), $w1, $w2]);
            Automation::cron();
        }
        $jobs = (int) DB::value('SELECT COUNT(*) FROM automation_queue WHERE workflow_id IN (?, ?)', [$w1, $w2]);
        Assert::true($jobs >= 3, "the ping-pong really ran ($jobs jobs)");
        Assert::true($jobs <= Automation::MAX_CHAIN + 1, "loop stopped (queued $jobs jobs)");
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM automation_queue WHERE status = 'pending' AND workflow_id IN (?, ?)", [$w1, $w2]), 'nothing left pending');
        DB::query('DELETE FROM automation_workflows WHERE id IN (?, ?)', [$w1, $w2]);
    },
    'time trigger reaches every lead even beyond one batch of 200' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $wf = DB::insert('automation_workflows', [
            'organization_id' => $org, 'name' => 'Bulk stale', 'trigger_event' => 'lead.not_contacted', 'trigger_config' => json_encode(['minutes' => 5]), 'is_active' => 1,
            'conditions' => json_encode([['field' => 'city', 'operator' => 'equals', 'value' => 'Batchpur']]), 'actions' => json_encode([['type' => 'add_note', 'body' => 'stale']]),
            'created_at' => DB::now(), 'updated_at' => DB::now(),
        ]);
        $old = gmdate('Y-m-d H:i:s', time() - 3600);
        for ($i = 0; $i < 230; $i++) {
            DB::insert('leads', ['organization_id' => $org, 'full_name' => "Batch $i", 'city' => 'Batchpur', 'created_at' => $old, 'updated_at' => $old]);
        }
        Automation::cron();
        Automation::cron();
        Assert::equals(230, (int) DB::value('SELECT COUNT(*) FROM automation_logs WHERE workflow_id = ?', [$wf]), 'second run picks up the rest');
        Automation::cron();
        Assert::equals(230, (int) DB::value('SELECT COUNT(*) FROM automation_logs WHERE workflow_id = ?', [$wf]), 'no repeats');
        DB::query("DELETE FROM leads WHERE organization_id = ? AND city = 'Batchpur'", [$org]);
        DB::delete('automation_workflows', ['id' => $wf]);
    },
    'queue jobs orphaned by a crashed worker are marked failed' => function (TestClient $c, array $fx) {
        $wf = DB::insert('automation_workflows', ['organization_id' => $fx['orgA'], 'name' => 'Orphan', 'trigger_event' => 'lead.created', 'is_active' => 1, 'conditions' => '[]', 'actions' => '[]', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $job = DB::insert('automation_queue', ['organization_id' => $fx['orgA'], 'workflow_id' => $wf, 'subject_type' => 'lead', 'subject_id' => 1, 'step_index' => 1, 'run_at' => DB::now(), 'status' => 'running', 'attempts' => 1, 'started_at' => gmdate('Y-m-d H:i:s', time() - 7200), 'created_at' => DB::now()]);
        $fresh = DB::insert('automation_queue', ['organization_id' => $fx['orgA'], 'workflow_id' => $wf, 'subject_type' => 'lead', 'subject_id' => 1, 'step_index' => 1, 'run_at' => DB::now(), 'status' => 'running', 'attempts' => 1, 'started_at' => DB::now(), 'created_at' => DB::now()]);
        Automation::cron();
        Assert::equals('failed', DB::value('SELECT status FROM automation_queue WHERE id = ?', [$job]));
        Assert::equals('running', DB::value('SELECT status FROM automation_queue WHERE id = ?', [$fresh]), 'a job running right now is left alone');
        DB::delete('automation_workflows', ['id' => $wf]);
    },
    'meta webhook events stop retrying after the attempt limit' => function (TestClient $c, array $fx) {
        $id = DB::insert('meta_webhook_events', ['object' => 'page', 'field' => 'leadgen', 'page_id' => '999', 'leadgen_id' => 'L-cap', 'payload' => '{}', 'signature_valid' => 1, 'status' => 'failed', 'attempts' => WebhookProcessor::MAX_ATTEMPTS, 'received_at' => DB::now()]);
        Assert::equals('skipped', WebhookProcessor::process($id));
        DB::update('meta_webhook_events', ['status' => 'processing', 'received_at' => gmdate('Y-m-d H:i:s', time() - 3600)], ['id' => $id]);
        WebhookProcessor::retryDue();
        Assert::equals('failed', DB::value('SELECT status FROM meta_webhook_events WHERE id = ?', [$id]));
        Assert::equals(WebhookProcessor::MAX_ATTEMPTS, (int) DB::value('SELECT attempts FROM meta_webhook_events WHERE id = ?', [$id]), 'not attempted again');
    },
    'unsigned webhook junk is truncated and capped' => function (TestClient $c, array $fx) {
        $before = (int) DB::value('SELECT COUNT(*) FROM meta_webhook_events WHERE signature_valid = 0');
        WebhookProcessor::store(str_repeat('x', 50000), false);
        $row = DB::first('SELECT * FROM meta_webhook_events WHERE signature_valid = 0 ORDER BY id DESC LIMIT 1');
        Assert::true(strlen($row['payload']) <= 2000, 'payload truncated');
        DB::query("UPDATE meta_webhook_events SET received_at = UTC_TIMESTAMP() WHERE signature_valid = 0");
        for ($i = 0; $i < 210; $i++) {
            WebhookProcessor::store('junk', false);
        }
        Assert::true((int) DB::value('SELECT COUNT(*) FROM meta_webhook_events WHERE signature_valid = 0') <= max($before + 1, 200), 'capped per hour');
    },
    'ssrf guard rejects internal addresses in every form' => function () {
        foreach (['127.0.0.1', '10.1.2.3', '192.168.1.1', '169.254.169.254', '100.64.0.1', '0.0.0.0', '::1', 'fd00::1', 'fe80::1', '::ffff:127.0.0.1', '64:ff9b::a00:1'] as $ip) {
            Assert::true(!Http::isPublicIp($ip), "$ip is internal");
        }
        foreach (['8.8.8.8', '2606:4700:4700::1111'] as $ip) {
            Assert::true(Http::isPublicIp($ip), "$ip is public");
        }
        foreach (['http://127.0.0.1/', 'http://[::1]:8080/', 'http://[::ffff:10.0.0.1]/', 'ftp://8.8.8.8/', 'file:///etc/passwd', 'http://localhost/'] as $u) {
            $blocked = false;
            try {
                Http::publicTarget($u);
            } catch (RuntimeException) {
                $blocked = true;
            }
            Assert::true($blocked, "$u blocked");
        }
        $pin = Http::publicTarget('https://8.8.8.8/hook');
        Assert::equals(['host' => '8.8.8.8', 'port' => 443, 'ip' => '8.8.8.8'], $pin);
    },
    'redirect targets are limited to this application' => function (TestClient $c, array $fx) {
        Assert::true(is_own_url('http://crm.test/leads'));
        Assert::true(!is_own_url('http://crm.test.evil.net/leads'), 'look-alike host');
        Assert::equals('/fallback', local_path('//evil.com', '/fallback'));
        Assert::equals('/fallback', local_path('https://evil.com', '/fallback'));
        Assert::equals('/fallback', local_path('/\\evil.com', '/fallback'));
        Assert::equals('/tasks?x=1', local_path('/tasks?x=1', '/fallback'));
        $c->loginAs($fx['adminA']);
        $r = $c->post('/tasks', ['title' => 'Redirect probe', 'type' => 'todo', 'priority' => 'low', '_back' => 'https://evil.example/phish']);
        Assert::true(!str_contains((string) ($r->headers['Location'] ?? ''), 'evil.example'), 'no off-site redirect');
        $r = $c->request('POST', '/leads/bulk', ['action' => 'nothing', 'ids' => [1]], ['HTTP_REFERER' => 'http://crm.test.evil.net/x']);
        Assert::true(!str_contains((string) ($r->headers['Location'] ?? ''), 'evil.net'), 'referer look-alike ignored');
    },
    'own-scope users cannot reach records outside their scope through links or bulk actions' => function (TestClient $c, array $fx) {
        $org = $fx['orgA'];
        $other = Tenant::run($org, fn () => LeadService::create(['full_name' => 'Not Yours', 'owner_id' => $fx['salesA2']], ['skip_automation' => true, 'notify' => false]));
        $c->loginAs($fx['salesA']);
        $stage = (int) DB::value('SELECT s.id FROM pipeline_stages s JOIN pipelines p ON p.id = s.pipeline_id WHERE s.organization_id = ? AND p.is_default = 1 AND s.is_won = 0 AND s.is_lost = 0 ORDER BY s.sort_order LIMIT 1', [$org]);
        $own = Tenant::run($org, fn () => LeadService::create(['full_name' => 'Yours', 'owner_id' => $fx['salesA']], ['skip_automation' => true, 'notify' => false]));
        $c->post('/deals', ['title' => 'Legit deal', 'stage_id' => $stage, 'lead_id' => $own]);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM deals WHERE title = 'Legit deal'"), 'control: own lead can be linked');
        $c->post('/tasks', ['title' => 'Legit task', 'type' => 'todo', 'priority' => 'low', 'related_type' => 'lead', 'related_id' => $own]);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM tasks WHERE title = 'Legit task'"), 'control: own lead task');
        $c->post('/deals', ['title' => 'Sneaky deal', 'stage_id' => $stage, 'lead_id' => $other]);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM deals WHERE title = 'Sneaky deal'"), 'deal linked to invisible lead refused');
        Assert::true(!DB::value('SELECT deal_id FROM leads WHERE id = ?', [$other]), 'foreign lead untouched');
        $c->post('/tasks', ['title' => 'Sneaky task', 'type' => 'todo', 'priority' => 'low', 'related_type' => 'lead', 'related_id' => $other]);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM tasks WHERE title = 'Sneaky task'"), 'task linked to invisible lead refused');
        $mine = DB::insert('contacts', ['organization_id' => $org, 'first_name' => 'Mine', 'owner_id' => $fx['salesA'], 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $r = $c->post('/contacts/bulk', ['action' => 'assign', 'ids' => [$mine], 'owner_id' => $fx['salesA2']]);
        Assert::status(403, $r);
        Assert::equals($fx['salesA'], (int) DB::value('SELECT owner_id FROM contacts WHERE id = ?', [$mine]));
    },
];
