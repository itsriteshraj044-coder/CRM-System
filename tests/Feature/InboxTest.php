<?php
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Http;
use App\Core\Settings;
use App\Core\Tenant;

const INBOX_PID_A = '555000111';
const INBOX_PID_B = '555000222';

/** Meta app secret + an active WhatsApp integration for org A and org B (stored like IntegrationController does). */
function inboxSetup(array $fx): void
{
    Settings::setPlatform('meta.app_secret', 'test_app_secret', true);
    foreach ([[$fx['orgA'], INBOX_PID_A, 'WA_TOKEN_A'], [$fx['orgB'], INBOX_PID_B, 'WA_TOKEN_B']] as [$org, $pid, $token]) {
        DB::upsert('integrations', [
            'organization_id' => $org, 'provider' => 'whatsapp', 'name' => 'WhatsApp Business',
            'config' => Crypto::encryptArray(['phone_number_id' => $pid, 'business_account_id' => '', 'access_token' => $token]),
            'is_active' => 1, 'status' => 'connected', 'created_at' => DB::now(), 'updated_at' => DB::now(),
        ], ['config', 'is_active', 'status', 'updated_at']);
    }
    $GLOBALS['inbox_http'] = [];
    Http::$fake = function (string $method, string $url, array $opts) {
        $GLOBALS['inbox_http'][] = [$method, $url, $opts];
        return ['status' => 200, 'body' => json_encode(['messages' => [['id' => 'wamid.OUT' . count($GLOBALS['inbox_http'])]]])];
    };
}

function inboxWaPayload(string $pid, string $from, string $wamid, string $text, ?int $ts = null, string $name = 'Wa Customer'): array
{
    return ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA1', 'changes' => [['field' => 'messages', 'value' => [
        'messaging_product' => 'whatsapp',
        'metadata' => ['display_phone_number' => '15550001111', 'phone_number_id' => $pid],
        'contacts' => [['profile' => ['name' => $name], 'wa_id' => $from]],
        'messages' => [['from' => $from, 'id' => $wamid, 'timestamp' => (string) ($ts ?? time()), 'type' => 'text', 'text' => ['body' => $text]]],
    ]]]]]];
}

function inboxWebhook(TestClient $c, array $payload, ?string $sig = null): App\Core\Response
{
    $body = json_encode($payload);
    $sig ??= 'sha256=' . hash_hmac('sha256', $body, 'test_app_secret');
    $headers = ['CONTENT_TYPE' => 'application/json'];
    if ($sig !== '') {
        $headers['HTTP_X_HUB_SIGNATURE_256'] = $sig;
    }
    return $c->request('POST', '/webhooks/whatsapp', [], $headers, $body);
}

function inboxLead(int $org, int $owner, string $name, ?string $email, ?string $phone): int
{
    return DB::insert('leads', ['organization_id' => $org, 'full_name' => $name, 'email' => $email, 'phone' => $phone, 'owner_id' => $owner, 'created_at' => DB::now(), 'updated_at' => DB::now()]);
}

/** WhatsApp thread for a lead of salesA (org A) whose customer last wrote $ago seconds ago. */
function inboxWaThread(TestClient $c, array $fx, string $digits, string $name, int $ago): array
{
    $lead = inboxLead($fx['orgA'], $fx['salesA'], $name, null, '+' . $digits);
    Assert::status(200, inboxWebhook($c, inboxWaPayload(INBOX_PID_A, $digits, 'wamid.IN.' . $digits, 'Hello there', time() - $ago)));
    $thread = DB::first("SELECT * FROM inbox_threads WHERE organization_id = ? AND channel = 'whatsapp' AND address = ?", [$fx['orgA'], $digits]);
    Assert::true($thread !== null, 'thread created by the webhook');
    Assert::equals($lead, (int) $thread['related_id'], 'thread linked to the lead with that phone');
    return [$lead, (int) $thread['id']];
}

return [
    'outbound email logged from a record appears in its thread (lazy sync + cron job)' => function (TestClient $c, array $fx) {
        $lead = inboxLead($fx['orgA'], $fx['salesA'], 'Ivy Inbox', 'Ivy.Inbox@Example.com', null);
        $c->loginAs($fx['salesA']);
        $r = $c->post('/records/lead/' . $lead . '/send/email', ['subject' => 'Brochure for Ivy', 'body' => "Hi Ivy,\nhere is the brochure."]);
        Assert::redirectTo('/leads/' . $lead, $r);
        $log = DB::first("SELECT * FROM message_logs WHERE organization_id = ? AND related_type = 'lead' AND related_id = ? ORDER BY id DESC LIMIT 1", [$fx['orgA'], $lead]);
        Assert::equals('sent', $log['status']);

        $r = $c->get('/inbox');
        Assert::status(200, $r);
        Assert::contains('Ivy Inbox', $r->body);
        $thread = DB::first("SELECT * FROM inbox_threads WHERE organization_id = ? AND channel = 'email' AND address = 'ivy.inbox@example.com'", [$fx['orgA']]);
        Assert::true($thread !== null, 'thread keyed on the lowercased address');
        Assert::equals('lead', $thread['related_type']);
        Assert::equals($lead, (int) $thread['related_id']);
        Assert::equals('outbound', $thread['last_direction']);
        Assert::equals(0, (int) $thread['unread_count'], 'outbound messages are never unread');
        Assert::equals((int) $thread['id'], (int) DB::value('SELECT thread_id FROM message_logs WHERE id = ?', [$log['id']]));

        $r = $c->get('/inbox/' . $thread['id']);
        Assert::status(200, $r);
        Assert::contains('Brochure for Ivy', $r->body);
        Assert::contains('here is the brochure.', $r->body);
        Assert::contains('/leads/' . $lead, $r->body, 'linked record chip');

        // Rows written elsewhere are picked up by the cron job; staff notification emails are not conversations.
        $res = Tenant::run($fx['orgA'], fn () => App\Services\Comm\Mailer::send('ivy.inbox@example.com', 'Second mail', '<p>Follow-up</p>', ['related_type' => 'lead', 'related_id' => $lead]));
        $staff = Tenant::run($fx['orgA'], fn () => App\Services\Comm\Mailer::send('sales1@a.test', 'Reminder', '<p>Task due</p>', ['user_id' => $fx['salesA']]));
        App\Jobs\InboxSync::run();
        Assert::equals((int) $thread['id'], (int) DB::value('SELECT thread_id FROM message_logs WHERE id = ?', [$res['log_id']]));
        Assert::equals(0, (int) DB::value('SELECT thread_id FROM message_logs WHERE id = ?', [$staff['log_id']]), 'staff email skipped');
        Assert::equals(2, (int) DB::value('SELECT message_count FROM inbox_threads WHERE id = ?', [$thread['id']]));
    },

    'signed WhatsApp webhook stores inbound message in the right organization' => function (TestClient $c, array $fx) {
        inboxSetup($fx);
        $lead = inboxLead($fx['orgA'], $fx['salesA'], 'Walter Whats', null, '+91 98111 22233');
        $r = inboxWebhook($c, inboxWaPayload(INBOX_PID_A, '919811122233', 'wamid.T1', 'Is the flat still available?'));
        Assert::status(200, $r);
        Assert::equals('EVENT_RECEIVED', $r->body);

        $log = DB::first("SELECT * FROM message_logs WHERE provider_message_id = 'wamid.T1'");
        Assert::true($log !== null, 'inbound message stored');
        Assert::equals($fx['orgA'], (int) $log['organization_id'], 'mapped to org A by phone_number_id');
        Assert::equals('inbound', $log['direction']);
        Assert::equals('received', $log['status']);
        Assert::equals('Is the flat still available?', $log['body']);
        Assert::equals('lead', $log['related_type']);
        Assert::equals($lead, (int) $log['related_id']);
        $thread = DB::first('SELECT * FROM inbox_threads WHERE id = ?', [$log['thread_id']]);
        Assert::equals('919811122233', $thread['address']);
        Assert::equals($lead, (int) $thread['related_id']);
        Assert::equals(1, (int) $thread['unread_count']);
        Assert::equals('inbound', $thread['last_direction']);
        Assert::true($thread['last_inbound_at'] !== null, 'window start recorded');
        Assert::true((int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'inbox.message'", [$fx['salesA']]) >= 1, 'lead owner notified');

        // Meta retries are de-duplicated
        Assert::status(200, inboxWebhook($c, inboxWaPayload(INBOX_PID_A, '919811122233', 'wamid.T1', 'Is the flat still available?')));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE provider_message_id = 'wamid.T1'"));
        Assert::equals(1, (int) DB::value('SELECT unread_count FROM inbox_threads WHERE id = ?', [$thread['id']]));

        // Same sender writing to org B's number lands in org B only
        Assert::status(200, inboxWebhook($c, inboxWaPayload(INBOX_PID_B, '919811122233', 'wamid.T2', 'Hello B')));
        Assert::equals($fx['orgB'], (int) DB::value("SELECT organization_id FROM message_logs WHERE provider_message_id = 'wamid.T2'"));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM inbox_threads WHERE organization_id = ? AND address = '919811122233'", [$fx['orgA']]));

        // Unknown sender: new lead with source WhatsApp when the organization has that source
        Assert::status(200, inboxWebhook($c, inboxWaPayload(INBOX_PID_A, '919800000999', 'wamid.T3', 'Hi, I saw your ad', null, 'Nina New')));
        $src = DB::value("SELECT id FROM lead_sources WHERE organization_id = ? AND slug = 'whatsapp'", [$fx['orgA']]);
        $t3 = DB::first("SELECT * FROM inbox_threads WHERE organization_id = ? AND address = '919800000999'", [$fx['orgA']]);
        Assert::true($t3 !== null, 'thread for unknown sender');
        if ($src) {
            $newLead = DB::first("SELECT * FROM leads WHERE organization_id = ? AND phone = '+919800000999'", [$fx['orgA']]);
            Assert::true($newLead !== null, 'lead created for unknown sender');
            Assert::equals('Nina New', $newLead['full_name']);
            Assert::equals((int) $src, (int) $newLead['source_id']);
            Assert::equals('lead', $t3['related_type']);
            Assert::equals((int) $newLead['id'], (int) $t3['related_id']);
        }

        // Delivery status callback updates the outbound message
        $out = DB::insert('message_logs', ['organization_id' => $fx['orgA'], 'channel' => 'whatsapp', 'recipient' => '919811122233', 'body' => 'Yes it is', 'status' => 'sent', 'provider_message_id' => 'wamid.OUTX', 'created_at' => DB::now()]);
        $status = ['object' => 'whatsapp_business_account', 'entry' => [['id' => 'WABA1', 'changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => INBOX_PID_A], 'statuses' => [['id' => 'wamid.OUTX', 'status' => 'delivered', 'timestamp' => (string) time(), 'recipient_id' => '919811122233']],
        ]]]]]];
        Assert::status(200, inboxWebhook($c, $status));
        Assert::equals('delivered', DB::value('SELECT status FROM message_logs WHERE id = ?', [$out]));
    },

    'WhatsApp webhook: bad or missing signature is rejected and nothing is stored; verify token handshake' => function (TestClient $c, array $fx) {
        inboxSetup($fx);
        $before = (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE direction = 'inbound'");
        Assert::status(403, inboxWebhook($c, inboxWaPayload(INBOX_PID_A, '919822233344', 'wamid.BAD1', 'forged'), 'sha256=' . hash_hmac('sha256', 'other body', 'test_app_secret')));
        Assert::status(403, inboxWebhook($c, inboxWaPayload(INBOX_PID_A, '919822233344', 'wamid.BAD2', 'forged'), 'sha256=deadbeef'));
        Assert::status(403, inboxWebhook($c, inboxWaPayload(INBOX_PID_A, '919822233344', 'wamid.BAD3', 'forged'), ''));
        Assert::equals($before, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE direction = 'inbound'"), 'nothing stored');
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM inbox_threads WHERE address = '919822233344'"));

        // Fails closed without an App Secret
        Settings::setPlatform('meta.app_secret', '');
        $payload = inboxWaPayload(INBOX_PID_A, '919822233344', 'wamid.BAD4', 'unsigned');
        Assert::status(403, inboxWebhook($c, $payload, 'sha256=' . hash_hmac('sha256', json_encode($payload), '')));
        Settings::setPlatform('meta.app_secret', 'test_app_secret', true);

        Settings::setPlatform('inbox.whatsapp_verify_token', 'wa-verify-123');
        $r = $c->get('/webhooks/whatsapp', ['hub.mode' => 'subscribe', 'hub.verify_token' => 'wa-verify-123', 'hub.challenge' => '424242']);
        Assert::status(200, $r);
        Assert::equals('424242', $r->body);
        Assert::status(403, $c->get('/webhooks/whatsapp', ['hub.mode' => 'subscribe', 'hub.verify_token' => 'wrong', 'hub.challenge' => '1']));
    },

    'WhatsApp reply outside the 24h window is refused; inside it is sent and threaded' => function (TestClient $c, array $fx) {
        inboxSetup($fx);
        [, $threadId] = inboxWaThread($c, $fx, '919833344455', 'Olga Old', 2 * 86400);
        $c->loginAs($fx['salesA']);
        $r = $c->get('/inbox/' . $threadId);
        Assert::status(200, $r);
        Assert::contains('24 hours', $r->body, 'window explained in the UI');
        Assert::equals(0, (int) DB::value('SELECT unread_count FROM inbox_threads WHERE id = ?', [$threadId]), 'opening marks read');

        $GLOBALS['inbox_http'] = [];
        $r = $c->post('/inbox/' . $threadId . '/reply', ['body' => 'Are you still interested?']);
        Assert::redirectTo('/inbox/' . $threadId, $r);
        Assert::equals(0, count($GLOBALS['inbox_http']), 'nothing sent to WhatsApp');
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE organization_id = ? AND thread_id = ? AND direction = 'outbound'", [$fx['orgA'], $threadId]));
        $r = $c->ajax('POST', '/inbox/' . $threadId . '/reply', ['body' => 'Are you still interested?']);
        Assert::status(422, $r);

        // The customer writes again: the window reopens and a free-form reply goes out
        Assert::status(200, inboxWebhook($c, inboxWaPayload(INBOX_PID_A, '919833344455', 'wamid.IN.again', 'Yes, call me')));
        $c->loginAs($fx['salesA']);
        $r = $c->post('/inbox/' . $threadId . '/reply', ['body' => 'Calling you in 5 minutes']);
        Assert::redirectTo('/inbox/' . $threadId, $r);
        Assert::equals(1, count($GLOBALS['inbox_http']), 'one WhatsApp API call');
        Assert::contains('/' . INBOX_PID_A . '/messages', $GLOBALS['inbox_http'][0][1]);
        $out = DB::first("SELECT * FROM message_logs WHERE organization_id = ? AND thread_id = ? AND direction = 'outbound'", [$fx['orgA'], $threadId]);
        Assert::true($out !== null, 'reply logged in message_logs and attached to the thread');
        Assert::equals('sent', $out['status']);
        Assert::equals('Calling you in 5 minutes', $out['body']);
        Assert::equals($fx['salesA'], (int) $out['user_id']);
        Assert::equals('outbound', DB::value('SELECT last_direction FROM inbox_threads WHERE id = ?', [$threadId]));
    },

    'data scope: own-scope users only see threads of their records or assigned to them' => function (TestClient $c, array $fx) {
        inboxSetup($fx);
        [, $threadId] = inboxWaThread($c, $fx, '919844455566', 'Sasha Scoped', 60);

        $c->loginAs($fx['salesA2']);
        Assert::status(404, $c->get('/inbox/' . $threadId));
        Assert::status(404, $c->post('/inbox/' . $threadId . '/reply', ['body' => 'sneaky']));
        $r = $c->get('/inbox');
        Assert::status(200, $r);
        Assert::notContains('Sasha Scoped', $r->body);

        $c->loginAs($fx['salesA']);
        Assert::contains('Sasha Scoped', $c->get('/inbox')->body);
        $j = json_decode($c->ajax('GET', '/inbox/unread-count')->body, true);
        Assert::true(isset($j['threads'], $j['messages']), 'unread JSON');

        // Assigning hands the conversation to a colleague (audited)
        $c->loginAs($fx['adminA']);
        Assert::status(302, $c->post('/inbox/' . $threadId . '/assign', ['assigned_to' => $fx['salesA2']]));
        Assert::equals($fx['salesA2'], (int) DB::value('SELECT assigned_to FROM inbox_threads WHERE id = ?', [$threadId]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE organization_id = ? AND action = 'inbox.assigned' AND entity_id = ?", [$fx['orgA'], $threadId]));
        $c->loginAs($fx['salesA2']);
        Assert::status(200, $c->get('/inbox/' . $threadId));

        // Close / reopen (audited)
        Assert::status(302, $c->post('/inbox/' . $threadId . '/status', ['status' => 'closed']));
        Assert::equals('closed', DB::value('SELECT status FROM inbox_threads WHERE id = ?', [$threadId]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE organization_id = ? AND action = 'inbox.closed' AND entity_id = ?", [$fx['orgA'], $threadId]));
        Assert::status(302, $c->post('/inbox/' . $threadId . '/status', ['status' => 'open']));
        Assert::equals('open', DB::value('SELECT status FROM inbox_threads WHERE id = ?', [$threadId]));
    },

    'cross-organization threads are 404 and inbox requires inbox.view' => function (TestClient $c, array $fx) {
        inboxSetup($fx);
        [, $threadId] = inboxWaThread($c, $fx, '919855566677', 'Carla Cross', 60);
        $c->loginAs($fx['adminB']);
        Assert::status(404, $c->get('/inbox/' . $threadId));
        Assert::status(404, $c->post('/inbox/' . $threadId . '/assign', ['assigned_to' => $fx['adminB']]));
        Assert::status(404, $c->post('/inbox/' . $threadId . '/status', ['status' => 'closed']));
        Assert::notContains('Carla Cross', $c->get('/inbox')->body);
        Assert::equals('open', DB::value('SELECT status FROM inbox_threads WHERE id = ?', [$threadId]));

        // A user from org A cannot assign to a user of org B either
        $c->loginAs($fx['adminA']);
        $c->post('/inbox/' . $threadId . '/assign', ['assigned_to' => $fx['adminB']]);
        Assert::equals(null, DB::value('SELECT assigned_to FROM inbox_threads WHERE id = ?', [$threadId]));

        $rid = (int) DB::value("SELECT id FROM roles WHERE organization_id = ? AND slug = 'marketing-executive'", [$fx['orgA']]);
        $mkt = DB::insert('users', ['organization_id' => $fx['orgA'], 'role_id' => $rid, 'name' => 'Mia NoInbox', 'email' => 'mia.noinbox@a.test', 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $c->loginAs($mkt);
        Assert::status(403, $c->get('/inbox'));
        Assert::status(403, $c->get('/inbox/' . $threadId));
        Assert::status(403, $c->ajax('GET', '/inbox/unread-count'));
    },
];
