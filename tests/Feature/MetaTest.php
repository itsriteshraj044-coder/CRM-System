<?php
use App\Core\DB;
use App\Core\Http;
use App\Core\Settings;
use App\Core\Tenant;

/** Fake Graph API. $state lets tests tweak responses; every call is recorded in $GLOBALS['graph_calls']. */
function fakeGraph(array &$state): void
{
    $GLOBALS['graph_calls'] = [];
    Http::$fake = function (string $method, string $url, array $opts) use (&$state) {
        $params = ($opts['query'] ?? []) + ($opts['form'] ?? []);
        $path = preg_replace('#^https://graph\.facebook\.com/v[\d.]+/#', '', $url);
        $GLOBALS['graph_calls'][] = [$method, $path, $params];
        $ok = fn ($data) => ['status' => 200, 'body' => json_encode($data)];
        if (isset($state['fail'][$path])) {
            [$status, $code, $msg, $transient] = $state['fail'][$path] + [3 => false];
            if (!isset($state['fail_once'][$path]) || $state['fail_once'][$path]-- > 0) {
                return ['status' => $status, 'body' => json_encode(['error' => ['message' => $msg, 'code' => $code, 'is_transient' => $transient]])];
            }
        }
        return match (true) {
            $path === 'oauth/access_token' && isset($params['code']) => $ok(['access_token' => 'SHORT_TOKEN', 'expires_in' => 3600]),
            $path === 'oauth/access_token' => $ok(['access_token' => 'LONG_USER_TOKEN_' . ($state['org'] ?? 'A'), 'expires_in' => 5184000]),
            $path === 'me' => $ok(['id' => ($state['org'] ?? 'A') === 'A' ? '900100' : '900200', 'name' => 'FB User ' . ($state['org'] ?? 'A')]),
            $path === 'me/permissions' => $ok(['data' => [['permission' => 'leads_retrieval', 'status' => 'granted'], ['permission' => 'pages_show_list', 'status' => 'granted']]]),
            $path === 'me/accounts' => $ok(['data' => [
                ['id' => '1111', 'name' => 'Acme Page', 'category' => 'Real Estate', 'access_token' => 'PAGE_TOKEN_1111_' . ($state['org'] ?? 'A'), 'instagram_business_account' => ['id' => '17800', 'username' => 'acme']],
                ['id' => '2222', 'name' => 'Other Page', 'category' => 'Brand', 'access_token' => 'PAGE_TOKEN_2222_' . ($state['org'] ?? 'A')],
            ]]),
            str_ends_with($path, '/subscribed_apps') && $method === 'POST' => $ok(['success' => true]),
            str_ends_with($path, '/subscribed_apps') => $ok(['data' => [['id' => '123456789', 'subscribed_fields' => ['leadgen']]]]),
            $path === '1111/leadgen_forms' => $ok(['data' => [['id' => 'F1', 'name' => 'Spring Campaign Form', 'status' => 'ACTIVE', 'locale' => 'en_US', 'questions' => [['key' => 'full_name', 'label' => 'Full name', 'type' => 'FULL_NAME'], ['key' => 'email', 'label' => 'Email', 'type' => 'EMAIL'], ['key' => 'budget_range', 'label' => 'Budget?', 'type' => 'CUSTOM']]]]]),
            $path === '2222/leadgen_forms' => $ok(['data' => []]),
            preg_match('#^F1/leads$#', $path) === 1 => $ok(['data' => $state['form_leads'] ?? []]),
            $path === 'debug_token' => $ok(['data' => ['is_valid' => true, 'expires_at' => time() + 50 * 86400, 'scopes' => ['leads_retrieval']]]),
            isset($state['leads'][$path]) => $ok($state['leads'][$path]),
            default => ['status' => 404, 'body' => json_encode(['error' => ['message' => "Unknown fake path $path", 'code' => 100]])],
        };
    };
}

function metaLead(string $id, string $platform = 'fb', ?string $email = null): array
{
    return [
        'id' => $id, 'created_time' => gmdate('c'), 'form_id' => 'F1', 'ad_id' => 'AD1', 'ad_name' => 'Ad One', 'adset_id' => 'AS1', 'adset_name' => 'Set One',
        'campaign_id' => 'C1', 'campaign_name' => 'Spring Sale', 'platform' => $platform, 'is_organic' => false,
        'field_data' => [
            ['name' => 'full_name', 'values' => ['Priya Sharma']], ['name' => 'email', 'values' => [$email ?? "lead$id@example.com"]],
            ['name' => 'phone_number', 'values' => ['+91 98765 43210']], ['name' => 'city', 'values' => ['Pune']], ['name' => 'budget_range', 'values' => ['50-75 lakh']],
        ],
    ];
}

function signedWebhook(TestClient $c, array $payload, ?string $sig = null): App\Core\Response
{
    $body = json_encode($payload);
    $sig ??= 'sha256=' . hash_hmac('sha256', $body, 'test_app_secret');
    return $c->request('POST', '/webhooks/meta', [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => $sig], $body);
}

function leadgenPayload(string $leadgenId, string $pageId = '1111'): array
{
    return ['object' => 'page', 'entry' => [['id' => $pageId, 'time' => time(), 'changes' => [['field' => 'leadgen', 'value' => [
        'ad_id' => 'AD1', 'form_id' => 'F1', 'leadgen_id' => $leadgenId, 'created_time' => time(), 'page_id' => $pageId, 'adgroup_id' => 'AS1',
    ]]]]]];
}

/** Connect org via OAuth + select page 1111. */
function connectMeta(TestClient $c, int $userId, string $org, array &$state): void
{
    $state['org'] = $org;
    $c->loginAs($userId);
    $r = $c->get('/integrations/meta/connect');
    Assert::true(str_starts_with($r->headers['Location'] ?? '', 'https://www.facebook.com/'), 'redirects to Facebook: ' . ($r->headers['Location'] ?? $r->status));
    parse_str((string) parse_url($r->headers['Location'], PHP_URL_QUERY), $q);
    Assert::true(!empty($q['state']) && str_contains($q['scope'] ?? '', 'leads_retrieval'), 'state + scopes in login URL');
    $r = $c->get('/integrations/meta/callback', ['code' => 'AUTH_CODE', 'state' => $q['state']]);
    Assert::redirectTo('/integrations/meta', $r);
    $orgId = (int) DB::value('SELECT organization_id FROM users WHERE id = ?', [$userId]);
    $pageRow = (int) DB::value("SELECT id FROM meta_pages WHERE organization_id = ? AND page_id = '1111'", [$orgId]);
    Assert::true($pageRow > 0, 'pages stored');
    $r = $c->post('/integrations/meta/pages', ['pages' => [$pageRow]]);
    Assert::redirectTo('/integrations/meta', $r);
}

return [
    'meta flow: configure app, connect, subscribe, receive webhook lead, assign + notify' => function (TestClient $c, array $fx) {
        Settings::setPlatform('meta.app_id', '123456789');
        Settings::setPlatform('meta.app_secret', 'test_app_secret', true);
        $state = [];
        fakeGraph($state);

        // Round-robin rule between two sales users of org A
        DB::insert('lead_assignment_rules', ['organization_id' => $fx['orgA'], 'name' => 'Meta RR', 'priority' => 1, 'is_active' => 1, 'conditions' => json_encode([['field' => 'platform', 'operator' => 'in', 'value' => 'fb,ig']]), 'method' => 'round_robin', 'user_ids' => json_encode([$fx['salesA'], $fx['salesA2']]), 'created_at' => DB::now(), 'updated_at' => DB::now()]);

        connectMeta($c, $fx['adminA'], 'A', $state);
        $acc = DB::first('SELECT * FROM meta_accounts WHERE organization_id = ?', [$fx['orgA']]);
        Assert::true(str_starts_with($acc['access_token'], 'enc:v1:'), 'user token encrypted at rest');
        Assert::true(!str_contains($acc['access_token'], 'LONG_USER_TOKEN'), 'no plaintext token');
        $page = DB::first("SELECT * FROM meta_pages WHERE organization_id = ? AND page_id = '1111'", [$fx['orgA']]);
        Assert::equals(1, (int) $page['is_selected']);
        Assert::equals(1, (int) $page['is_subscribed']);
        Assert::equals('acme', $page['instagram_username']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM meta_forms WHERE organization_id = ? AND form_id = 'F1'", [$fx['orgA']]));
        $subCall = array_values(array_filter($GLOBALS['graph_calls'], fn ($c) => $c[0] === 'POST' && $c[1] === '1111/subscribed_apps'))[0] ?? null;
        Assert::true($subCall && $subCall[2]['subscribed_fields'] === 'leadgen' && !empty($subCall[2]['appsecret_proof']), 'page subscribed to leadgen with appsecret_proof');

        // Webhook verification handshake
        $token = (string) Settings::platform('meta.webhook_verify_token');
        $r = $c->get('/webhooks/meta', ['hub.mode' => 'subscribe', 'hub.verify_token' => $token, 'hub.challenge' => '1158201444']);
        Assert::status(200, $r);
        Assert::equals('1158201444', $r->body);
        Assert::status(403, $c->get('/webhooks/meta', ['hub.mode' => 'subscribe', 'hub.verify_token' => 'wrong', 'hub.challenge' => 'x']));

        // Lead arrives
        $state['leads']['L100'] = metaLead('L100');
        $c->logout();
        $r = signedWebhook($c, leadgenPayload('L100'));
        Assert::status(200, $r);
        Assert::equals('EVENT_RECEIVED', $r->body);
        $lead = DB::first("SELECT * FROM leads WHERE meta_lead_id = 'L100'");
        Assert::true($lead !== null, 'lead created');
        Assert::equals($fx['orgA'], (int) $lead['organization_id'], 'lead in correct org');
        Assert::equals('Priya Sharma', $lead['full_name']);
        Assert::equals('+919876543210', $lead['phone']);
        Assert::equals('Pune', $lead['city']);
        Assert::equals('fb', $lead['meta_platform']);
        Assert::equals('Spring Sale', $lead['meta_campaign_name']);
        Assert::equals('F1', $lead['meta_form_id']);
        Assert::equals('facebook-ads', DB::value('SELECT slug FROM lead_sources WHERE id = ?', [$lead['source_id']]));
        Assert::equals($fx['salesA'], (int) $lead['owner_id'], 'assigned by round robin');
        Assert::contains('Budget range: 50-75 lakh', (string) $lead['description']);
        $leadCall = array_values(array_filter($GLOBALS['graph_calls'], fn ($c) => $c[1] === 'L100'))[0];
        Assert::equals('PAGE_TOKEN_1111_A', $leadCall[2]['access_token'], 'org A page token used');
        Assert::true(DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'lead.assigned'", [$fx['salesA']]) >= 1, 'owner notified');
        Assert::equals('processed', DB::value("SELECT status FROM meta_webhook_events WHERE leadgen_id = 'L100'"));
        Assert::equals('synced', DB::value("SELECT status FROM meta_lead_sync_logs WHERE leadgen_id = 'L100'"));
        // Starter workflow "New Meta lead → assign & create call task" created a call task for the owner
        Assert::true((int) DB::value("SELECT COUNT(*) FROM tasks WHERE organization_id = ? AND related_type = 'lead' AND related_id = ? AND type = 'call'", [$fx['orgA'], $lead['id']]) === 1, 'call task created by workflow');

        // Second lead (Instagram) goes to the next user
        $state['leads']['L101'] = metaLead('L101', 'ig');
        Assert::status(200, signedWebhook($c, leadgenPayload('L101')));
        $l2 = DB::first("SELECT * FROM leads WHERE meta_lead_id = 'L101'");
        Assert::equals('ig', $l2['meta_platform']);
        Assert::equals('instagram-ads', DB::value('SELECT slug FROM lead_sources WHERE id = ?', [$l2['source_id']]));
        Assert::equals($fx['salesA2'], (int) $l2['owner_id'], 'round robin alternates');

        // Duplicate delivery is ignored
        Assert::status(200, signedWebhook($c, leadgenPayload('L100')));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM leads WHERE meta_lead_id = 'L100'"));
        Assert::equals('duplicate', DB::value("SELECT status FROM meta_webhook_events WHERE leadgen_id = 'L100' ORDER BY id DESC LIMIT 1"));

        // Invalid signature rejected
        $state['leads']['L999'] = metaLead('L999');
        $r = signedWebhook($c, leadgenPayload('L999'), 'sha256=deadbeef');
        Assert::status(403, $r);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM leads WHERE meta_lead_id = 'L999'"));
        Assert::equals(0, (int) DB::value("SELECT signature_valid FROM meta_webhook_events ORDER BY id DESC LIMIT 1"));

        // Unknown page → ignored
        Assert::status(200, signedWebhook($c, leadgenPayload('L555', '9999')));
        Assert::equals('ignored', DB::value("SELECT status FROM meta_webhook_events WHERE leadgen_id = 'L555'"));

        // Meta screens render
        $c->loginAs($fx['adminA']);
        $r = $c->get('/integrations/meta');
        Assert::status(200, $r);
        Assert::contains('Acme Page', $r->body);
        Assert::contains('Spring Campaign Form', $r->body);
        Assert::status(200, $c->get('/integrations/meta/logs'));
    },

    'meta: same page in two orgs uses each org token and stays isolated' => function (TestClient $c, array $fx) {
        $state = [];
        fakeGraph($state);
        connectMeta($c, $fx['adminB'], 'B', $state);
        $state['leads']['L200'] = metaLead('L200');
        $c->logout();
        Assert::status(200, signedWebhook($c, leadgenPayload('L200')));
        Assert::equals(2, (int) DB::value("SELECT COUNT(*) FROM leads WHERE meta_lead_id = 'L200'"), 'one lead per connected org');
        $tokens = array_map(fn ($c) => $c[2]['access_token'], array_values(array_filter($GLOBALS['graph_calls'], fn ($c) => $c[1] === 'L200')));
        sort($tokens);
        Assert::equals(['PAGE_TOKEN_1111_A', 'PAGE_TOKEN_1111_B'], $tokens, 'each org fetched with its own token');
        // Org B admin cannot open org A's lead
        $leadA = (int) DB::value("SELECT id FROM leads WHERE meta_lead_id = 'L200' AND organization_id = ?", [$fx['orgA']]);
        $c->loginAs($fx['adminB']);
        Assert::status(404, $c->get('/leads/' . $leadA));
    },

    'meta: token error flags page + notifies admins, transient error retries with backoff' => function (TestClient $c, array $fx) {
        $state = [];
        fakeGraph($state);
        // Transient failure first, then success on retry
        $state['leads']['L300'] = metaLead('L300');
        $state['fail']['L300'] = [500, 2, 'Service temporarily unavailable', true];
        $state['fail_once']['L300'] = 2; // fail for both orgs on the first attempt
        Assert::status(200, signedWebhook($c, leadgenPayload('L300')));
        $ev = DB::first("SELECT * FROM meta_webhook_events WHERE leadgen_id = 'L300'");
        Assert::equals('failed', $ev['status']);
        Assert::true($ev['next_attempt_at'] !== null, 'retry scheduled');
        DB::query("UPDATE meta_webhook_events SET next_attempt_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = ?", [$ev['id']]);
        App\Services\Meta\WebhookProcessor::retryDue();
        Assert::equals('processed', DB::value('SELECT status FROM meta_webhook_events WHERE id = ?', [$ev['id']]));
        Assert::equals(2, (int) DB::value("SELECT COUNT(*) FROM leads WHERE meta_lead_id = 'L300'"));

        // Expired token (code 190) → page error + admin notification, no endless retries
        $state['leads']['L301'] = metaLead('L301');
        $state['fail']['L301'] = [400, 190, 'Error validating access token: Session has expired', false];
        $before = (int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'meta.reauth'", [$fx['adminA']]);
        Assert::status(200, signedWebhook($c, leadgenPayload('L301')));
        $ev = DB::first("SELECT * FROM meta_webhook_events WHERE leadgen_id = 'L301'");
        Assert::equals('failed', $ev['status']);
        Assert::true($ev['next_attempt_at'] === null, 'no retry for auth errors');
        Assert::equals('error', DB::value("SELECT status FROM meta_pages WHERE organization_id = ? AND page_id = '1111'", [$fx['orgA']]));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'meta.reauth'", [$fx['adminA']]) > $before, 'admins told to reconnect');
        // Reconnect clears the error
        unset($state['fail']['L301']);
        connectMeta($c, $fx['adminA'], 'A', $state);
        Assert::equals('active', DB::value("SELECT status FROM meta_pages WHERE organization_id = ? AND page_id = '1111'", [$fx['orgA']]));
    },

    'meta: reconciliation imports missed leads, skips disabled forms, sync now works' => function (TestClient $c, array $fx) {
        $state = [];
        fakeGraph($state);
        $state['form_leads'] = [metaLead('L400'), metaLead('L100'), metaLead('L401', 'ig')];
        Tenant::run($fx['orgA'], function () use ($fx) {
            $s = App\Services\Meta\MetaConnection::reconcile(time() - 86400);
            Assert::equals(2, $s['created'], 'two missed leads imported');
            Assert::equals(1, $s['duplicates']);
        });
        Assert::equals('reconcile', DB::value("SELECT channel FROM meta_lead_sync_logs WHERE leadgen_id = 'L400' AND organization_id = ?", [$fx['orgA']]));

        // Disable form → skipped
        DB::query("UPDATE meta_forms SET is_enabled = 0 WHERE organization_id = ? AND form_id = 'F1'", [$fx['orgA']]);
        $state['leads']['L402'] = metaLead('L402');
        Assert::status(200, signedWebhook($c, leadgenPayload('L402')));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM leads WHERE meta_lead_id = 'L402' AND organization_id = ?", [$fx['orgA']]));
        Assert::equals('skipped', DB::value("SELECT status FROM meta_lead_sync_logs WHERE leadgen_id = 'L402' AND organization_id = ?", [$fx['orgA']]));
        DB::query("UPDATE meta_forms SET is_enabled = 1 WHERE organization_id = ? AND form_id = 'F1'", [$fx['orgA']]);

        // Field mapping to a custom field
        $formId = (int) DB::value("SELECT id FROM meta_forms WHERE organization_id = ? AND form_id = 'F1'", [$fx['orgA']]);
        $c->loginAs($fx['adminA']);
        $r = $c->post('/integrations/meta/forms/' . $formId, ['is_enabled' => '1', 'mapping' => ['budget_range' => 'custom.preferred_location']]);
        Assert::redirectTo('/integrations/meta', $r);
        $state['form_leads'] = [metaLead('L403')];
        $r = $c->post('/integrations/meta/sync', ['days' => 2]);
        Assert::redirectTo('/integrations/meta', $r);
        $l = DB::first("SELECT * FROM leads WHERE meta_lead_id = 'L403' AND organization_id = ?", [$fx['orgA']]);
        Assert::equals('50-75 lakh', json_decode($l['custom'], true)['preferred_location'] ?? null, 'mapped into custom field');

        // Sales executive cannot manage Meta
        $c->loginAs($fx['salesA']);
        Assert::status(403, $c->post('/integrations/meta/sync'));
    },

    'meta: super admin settings + health pages' => function (TestClient $c, array $fx) {
        $state = [];
        fakeGraph($state);
        $c->loginAdmin($fx['admin_id']);
        Assert::status(200, $c->get('/admin/meta'));
        $r = $c->post('/admin/meta', ['app_id' => '123456789', 'app_secret' => '', 'graph_version' => 'v24.0', 'scopes' => ['ads_read']]);
        Assert::redirectTo('/admin/meta', $r);
        Assert::equals('test_app_secret', App\Services\Meta\MetaClient::appSecret(), 'blank secret keeps existing');
        Assert::true(str_starts_with((string) DB::value("SELECT value FROM platform_settings WHERE `key` = 'meta.app_secret'"), 'enc:v1:'), 'secret encrypted');
        $r = $c->get('/admin/integration-health');
        Assert::status(200, $r);
        Assert::contains('Org A', $r->body);
        $failed = (int) DB::value("SELECT id FROM meta_webhook_events WHERE status = 'failed' ORDER BY id DESC LIMIT 1");
        if ($failed) {
            Assert::status(200, $c->ajax('POST', '/admin/integration-health/events/' . $failed . '/retry'));
        }
        // cron runs the whole schedule without errors
        $res = App\Services\Cron::run(true);
        foreach ($res as $task => $out) {
            Assert::true(!isset($out['error']), "cron task $task: " . json_encode($out));
        }
    },
    'meta: one broken lead does not stop reconciliation of the rest' => function (TestClient $c, array $fx) {
        $state = [];
        fakeGraph($state);
        DB::query("UPDATE meta_forms SET is_enabled = 1 WHERE organization_id = ? AND form_id = 'F1'", [$fx['orgA']]);
        $broken = metaLead('L900');
        unset($broken['id']); // makes LeadIngestor throw
        $state['form_leads'] = [$broken, metaLead('L901')];
        Tenant::run($fx['orgA'], function () {
            $s = App\Services\Meta\MetaConnection::reconcile(time() - 86400);
            Assert::equals(1, $s['created'], 'the valid lead after the broken one is still imported');
            Assert::true(count($s['errors']) >= 1, 'broken lead reported');
        });
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM leads WHERE meta_lead_id = 'L901' AND organization_id = ?", [$fx['orgA']]));
        Assert::true((bool) DB::value("SELECT id FROM meta_lead_sync_logs WHERE organization_id = ? AND status = 'failed' AND message LIKE 'Lead import failed%'", [$fx['orgA']]), 'failure logged');
    },
];
