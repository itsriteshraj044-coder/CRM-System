<?php
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Http;
use App\Core\Tenant;
use App\Services\Inbox;

const MSG_TWILIO_TOKEN = 'twilio_auth_token_test';
const MSG_TWILIO_SID = 'AC00000000000000000000000000000001';

/** Active WhatsApp + Twilio SMS integrations for org A, and an Http fake that records every outgoing request. */
function msgSetup(array $fx, array $sms = []): void
{
    $rows = [
        'whatsapp' => ['WhatsApp Business', ['phone_number_id' => '555000777', 'business_account_id' => '', 'access_token' => 'WA_TOKEN_MSG']],
        'sms' => ['SMS Gateway', $sms + ['driver' => 'twilio', 'account_sid' => MSG_TWILIO_SID, 'auth_token' => MSG_TWILIO_TOKEN, 'from' => '+15005550006']],
    ];
    foreach ($rows as $provider => [$name, $cfg]) {
        DB::upsert('integrations', [
            'organization_id' => $fx['orgA'], 'provider' => $provider, 'name' => $name, 'config' => Crypto::encryptArray($cfg),
            'is_active' => 1, 'status' => 'connected', 'created_at' => DB::now(), 'updated_at' => DB::now(),
        ], ['config', 'is_active', 'status', 'updated_at']);
    }
    $GLOBALS['msg_http'] = [];
    Http::$fake = function (string $method, string $url, array $opts) {
        $GLOBALS['msg_http'][] = [$method, $url, $opts];
        if (str_contains($url, 'api.twilio.com')) {
            return ['status' => 201, 'body' => json_encode(['sid' => 'SMOUT' . count($GLOBALS['msg_http'])])];
        }
        return ['status' => 200, 'body' => json_encode(['messages' => [['id' => 'wamid.MSG' . count($GLOBALS['msg_http'])]]])];
    };
}

/** Consenting lead in org A owned by salesA. */
function msgLead(array $fx, string $first, ?string $phone, string $city, ?string $email = null): int
{
    return DB::insert('leads', [
        'organization_id' => $fx['orgA'], 'first_name' => $first, 'last_name' => 'Msg', 'full_name' => $first . ' Msg', 'email' => $email, 'phone' => $phone,
        'city' => $city, 'consent_marketing' => 1, 'owner_id' => $fx['salesA'], 'created_at' => DB::now(), 'updated_at' => DB::now(),
    ]);
}

function msgSmsKey(array $fx): string
{
    return (string) Tenant::run($fx['orgA'], fn () => Inbox::smsWebhookKey());
}

/** POST a Twilio inbound SMS webhook, signed with $token (null = valid token, '' = no signature header). */
function msgTwilio(TestClient $c, string $key, array $params, ?string $token = null): App\Core\Response
{
    $params += ['To' => '+15005550006', 'AccountSid' => MSG_TWILIO_SID, 'NumMedia' => '0'];
    $params['_token'] = 'x'; // keeps TestClient from adding a CSRF token; it is signed like any other parameter
    $url = 'http://crm.test/webhooks/sms/twilio/' . $key;
    $headers = [];
    if ($token !== '') {
        $headers['HTTP_X_TWILIO_SIGNATURE'] = Inbox::twilioSignature($url, $params, $token ?? MSG_TWILIO_TOKEN);
    }
    return $c->request('POST', '/webhooks/sms/twilio/' . $key, $params, $headers);
}

return [
    'WhatsApp campaign with an approved template sends the template payload with per-recipient parameters' => function (TestClient $c, array $fx) {
        msgSetup($fx);
        $city = 'MsgWa-' . bin2hex(random_bytes(3));
        msgLead($fx, 'Tara', '+91 98111 70001', $city);
        msgLead($fx, 'Uma', '+91 98111 70011', $city);

        $c->loginAs($fx['adminA']);
        $r = $c->post('/campaigns', [
            'name' => 'MSG WA template', 'channel' => 'whatsapp', 'body' => '', 'wa_mode' => 'template',
            'wa_template' => ['name' => 'diwali_offer', 'language' => 'hi', 'params' => ['{{first_name}}', '', '20% off at {{org_name}}']],
            'audience' => ['entity' => 'lead', 'city' => $city],
        ]);
        $camp = DB::first("SELECT * FROM campaigns WHERE name = 'MSG WA template' ORDER BY id DESC LIMIT 1");
        Assert::true($camp !== null, 'campaign created (HTTP ' . $r->status . ')');
        Assert::redirectTo('/campaigns/' . $camp['id'], $r);
        $tpl = json_decode((string) $camp['wa_template'], true);
        Assert::equals('diwali_offer', $tpl['name']);
        Assert::equals('hi', $tpl['language']);
        Assert::equals(['{{first_name}}', '20% off at {{org_name}}'], $tpl['params'], 'empty parameters dropped, order kept');
        $show = $c->get('/campaigns/' . $camp['id']);
        Assert::status(200, $show);
        Assert::contains('diwali_offer', $show->body);
        Assert::status(200, $c->get('/campaigns/' . $camp['id'] . '/edit'));

        // Template mode without a name is rejected; free text without a body too
        $c->post('/campaigns', ['name' => 'MSG WA bad', 'channel' => 'whatsapp', 'body' => '', 'wa_mode' => 'template', 'wa_template' => ['name' => 'Bad Name!'], 'audience' => ['entity' => 'lead', 'city' => $city]]);
        $c->post('/campaigns', ['name' => 'MSG WA bad', 'channel' => 'whatsapp', 'body' => '', 'wa_mode' => 'text', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM campaigns WHERE name = 'MSG WA bad'"));

        Assert::redirectTo('/campaigns/' . $camp['id'], $c->post('/campaigns/' . $camp['id'] . '/send', ['mode' => 'now']));
        $GLOBALS['msg_http'] = [];
        App\Jobs\CampaignSender::run();
        $graph = array_values(array_filter($GLOBALS['msg_http'], fn ($h) => str_contains($h[1], 'graph.facebook.com') && str_contains($h[1], '/555000777/messages')));
        Assert::equals(2, count($graph), 'one Graph API call per recipient');
        $byTo = [];
        foreach ($graph as $h) {
            $byTo[$h[2]['json']['to']] = $h[2]['json'];
        }
        $p = $byTo['919811170001'] ?? null;
        Assert::true($p !== null, 'Tara addressed by digits');
        Assert::equals('template', $p['type']);
        Assert::equals('diwali_offer', $p['template']['name']);
        Assert::equals('hi', $p['template']['language']['code']);
        Assert::equals('body', $p['template']['components'][0]['type']);
        $params = $p['template']['components'][0]['parameters'];
        Assert::equals(2, count($params));
        Assert::equals(['type' => 'text', 'text' => 'Tara'], $params[0], 'placeholder rendered per recipient');
        Assert::equals('20% off at Org A', $params[1]['text'], 'fixed text with placeholder');
        Assert::equals('Uma', $byTo['919811170011']['template']['components'][0]['parameters'][0]['text']);
        Assert::true(!isset($p['text']), 'no free-text body');
        $row = DB::first('SELECT * FROM campaigns WHERE id = ?', [$camp['id']]);
        Assert::equals('sent', $row['status']);
        Assert::equals(2, (int) $row['sent_count']);

        // WhatsApp message templates carry the approved template too, and the builder picks it up
        Assert::redirectTo('/campaigns/templates', $c->post('/campaigns/templates', [
            'name' => 'MSG WA tpl', 'channel' => 'whatsapp', 'body' => '', 'wa_template' => ['name' => 'follow_up', 'language' => 'en_US', 'params' => "{{first_name}}\nToday"],
        ]));
        $mt = DB::first("SELECT * FROM message_templates WHERE name = 'MSG WA tpl'");
        Assert::equals(['name' => 'follow_up', 'language' => 'en_US', 'params' => ['{{first_name}}', 'Today']], json_decode((string) $mt['wa_template'], true));
        $c->post('/campaigns', ['name' => 'MSG from tpl', 'channel' => 'whatsapp', 'template_id' => $mt['id'], 'audience' => ['entity' => 'lead', 'city' => $city]]);
        Assert::equals('follow_up', json_decode((string) DB::value("SELECT wa_template FROM campaigns WHERE name = 'MSG from tpl'"), true)['name'] ?? null, 'template copied into the campaign');
    },

    'SMS STOP via signed Twilio webhook records the opt-out (no auto reply) and later SMS campaigns skip that number' => function (TestClient $c, array $fx) {
        msgSetup($fx);
        $key = msgSmsKey($fx);
        Assert::true(strlen($key) >= 20, 'webhook key generated');
        $city = 'MsgStop-' . bin2hex(random_bytes(3));
        $stopLead = msgLead($fx, 'Stella', '+91 98111 70002', $city);
        msgLead($fx, 'Ravi', '+91 98111 70003', $city);

        $GLOBALS['msg_http'] = [];
        $r = msgTwilio($c, $key, ['From' => '+919811170002', 'Body' => '  Stop ', 'MessageSid' => 'SMIN0001']);
        Assert::status(200, $r);
        Assert::contains('<Response/>', $r->body);
        Assert::contains('text/xml', (string) ($r->headers['Content-Type'] ?? ''));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM marketing_unsubscribes WHERE organization_id = ? AND channel = 'sms' AND address = '919811170002' AND source = 'sms_stop'", [$fx['orgA']]));
        $log = DB::first("SELECT * FROM message_logs WHERE organization_id = ? AND provider_message_id = 'SMIN0001'", [$fx['orgA']]);
        Assert::true($log !== null, 'inbound SMS stored');
        Assert::equals('sms', $log['channel']);
        Assert::equals('inbound', $log['direction']);
        Assert::equals('received', $log['status']);
        Assert::equals('lead', $log['related_type']);
        Assert::equals($stopLead, (int) $log['related_id'], 'matched to the lead by phone');
        $thread = DB::first('SELECT * FROM inbox_threads WHERE id = ?', [$log['thread_id']]);
        Assert::equals('sms', $thread['channel']);
        Assert::equals('919811170002', $thread['address']);
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM inbox_events WHERE thread_id = ? AND type = 'opt_out'", [$thread['id']]), 'system note recorded');
        Assert::equals(0, count($GLOBALS['msg_http']), 'no confirmation SMS sent');
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE organization_id = ? AND thread_id = ? AND direction = 'outbound'", [$fx['orgA'], $thread['id']]));
        Assert::true((int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'inbox.message' AND url = ?", [$fx['salesA'], '/inbox/' . $thread['id']]) >= 1, 'lead owner notified');
        // Retries are de-duplicated on MessageSid
        Assert::status(200, msgTwilio($c, $key, ['From' => '+919811170002', 'Body' => 'Stop', 'MessageSid' => 'SMIN0001']));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE provider_message_id = 'SMIN0001'"));

        $c->loginAs($fx['salesA']);
        $page = $c->get('/inbox/' . $thread['id']);
        Assert::status(200, $page);
        Assert::contains('opted out of SMS marketing', $page->body, 'system note shown in the thread');

        // SMS campaign: the opted-out number is skipped; the others get the STOP suffix
        $c->loginAs($fx['adminA']);
        $c->post('/campaigns', ['name' => 'MSG SMS stop', 'channel' => 'sms', 'body' => 'Hi {{first_name}}, new listings this week.', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        $camp = DB::first("SELECT * FROM campaigns WHERE name = 'MSG SMS stop' ORDER BY id DESC LIMIT 1");
        Assert::true($camp !== null, 'sms campaign created');
        Assert::equals(1, (int) $camp['sms_optout_suffix'], 'suffix on by default');
        $c->post('/campaigns/' . $camp['id'] . '/send', ['mode' => 'now']);
        $skipped = DB::first("SELECT * FROM campaign_recipients WHERE campaign_id = ? AND address = '919811170002'", [$camp['id']]);
        Assert::equals('skipped', $skipped['status']);
        Assert::equals('Unsubscribed', $skipped['error']);
        $GLOBALS['msg_http'] = [];
        App\Jobs\CampaignSender::run();
        $twilio = array_values(array_filter($GLOBALS['msg_http'], fn ($h) => str_contains($h[1], 'api.twilio.com')));
        Assert::equals(1, count($twilio), 'only the subscribed number was texted');
        Assert::contains('9811170003', $twilio[0][2]['form']['To']);
        Assert::equals("Hi Ravi, new listings this week.\nReply STOP to opt out", $twilio[0][2]['form']['Body']);

        // Suffix can be switched off
        $c->post('/campaigns', ['name' => 'MSG SMS nosuffix', 'channel' => 'sms', 'body' => 'Plain {{first_name}}', 'sms_optout_suffix' => '0', 'audience' => ['entity' => 'lead', 'city' => $city]]);
        $plain = DB::first("SELECT * FROM campaigns WHERE name = 'MSG SMS nosuffix' ORDER BY id DESC LIMIT 1");
        Assert::equals(0, (int) $plain['sms_optout_suffix']);
        $c->post('/campaigns/' . $plain['id'] . '/send', ['mode' => 'now']);
        $GLOBALS['msg_http'] = [];
        App\Jobs\CampaignSender::run();
        $twilio = array_values(array_filter($GLOBALS['msg_http'], fn ($h) => str_contains($h[1], 'api.twilio.com')));
        Assert::equals(1, count($twilio));
        Assert::equals('Plain Ravi', $twilio[0][2]['form']['Body'] ?? null, 'no suffix when switched off');

        // START removes the opt-out (Hindi "बंद" opts out again)
        Assert::status(200, msgTwilio($c, $key, ['From' => '+919811170002', 'Body' => 'start', 'MessageSid' => 'SMIN0002']));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM marketing_unsubscribes WHERE organization_id = ? AND channel = 'sms' AND address = '919811170002'", [$fx['orgA']]));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM inbox_events WHERE thread_id = ? AND type = 'opt_in'", [$thread['id']]));
        Assert::status(200, msgTwilio($c, $key, ['From' => '+919811170002', 'Body' => 'बंद', 'MessageSid' => 'SMIN0003']));
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM marketing_unsubscribes WHERE organization_id = ? AND channel = 'sms' AND address = '919811170002'", [$fx['orgA']]));
        Assert::equals('stop', Inbox::optKeyword('Stop All'));
        Assert::equals(null, Inbox::optKeyword('please stop calling me'), 'only whole-message keywords');
    },

    'Twilio webhook: bad or missing signature is 403 and nothing is stored; fails closed without an auth token' => function (TestClient $c, array $fx) {
        msgSetup($fx);
        $key = msgSmsKey($fx);
        $before = (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE channel = 'sms' AND direction = 'inbound'");
        Assert::status(403, msgTwilio($c, $key, ['From' => '+919811170004', 'Body' => 'STOP', 'MessageSid' => 'SMBAD1'], 'wrong_token'));
        Assert::status(403, msgTwilio($c, $key, ['From' => '+919811170004', 'Body' => 'STOP', 'MessageSid' => 'SMBAD2'], ''));
        // Signed for a different body: tampered parameters
        $params = ['From' => '+919811170004', 'Body' => 'hello', 'MessageSid' => 'SMBAD3', 'To' => '+15005550006', 'AccountSid' => MSG_TWILIO_SID, 'NumMedia' => '0', '_token' => 'x'];
        $sig = Inbox::twilioSignature('http://crm.test/webhooks/sms/twilio/' . $key, $params, MSG_TWILIO_TOKEN);
        $params['Body'] = 'STOP';
        Assert::status(403, $c->request('POST', '/webhooks/sms/twilio/' . $key, $params, ['HTTP_X_TWILIO_SIGNATURE' => $sig]));
        Assert::status(404, msgTwilio($c, str_repeat('k', 32), ['From' => '+919811170004', 'Body' => 'hi', 'MessageSid' => 'SMBAD4']), 'unknown key');
        // No Twilio auth token configured: even a request "signed" with an empty token is refused
        msgSetup($fx, ['auth_token' => '']);
        Assert::status(403, msgTwilio($c, $key, ['From' => '+919811170004', 'Body' => 'STOP', 'MessageSid' => 'SMBAD5'], 'x'));
        $params = ['From' => '+919811170004', 'Body' => 'STOP', 'MessageSid' => 'SMBAD6', 'To' => '+15005550006', 'AccountSid' => MSG_TWILIO_SID, 'NumMedia' => '0', '_token' => 'x'];
        Assert::status(403, $c->request('POST', '/webhooks/sms/twilio/' . $key, $params, ['HTTP_X_TWILIO_SIGNATURE' => Inbox::twilioSignature('http://crm.test/webhooks/sms/twilio/' . $key, $params, '')]));
        Assert::equals($before, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE channel = 'sms' AND direction = 'inbound'"), 'nothing stored');
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM marketing_unsubscribes WHERE address = '919811170004'"));
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM inbox_threads WHERE address = '919811170004'"));

        // The webhook URL is shown to admins on the Inbox page, not to sales users
        msgSetup($fx);
        $c->loginAs($fx['adminA']);
        Assert::contains('/webhooks/sms/twilio/' . $key, $c->get('/inbox')->body);
        $c->loginAs($fx['salesA']);
        Assert::notContains('/webhooks/sms/twilio/', $c->get('/inbox')->body);
    },

    'unread is per user: opening or marking unread only affects the current user; unread-count JSON is per user' => function (TestClient $c, array $fx) {
        msgSetup($fx);
        $key = msgSmsKey($fx);
        msgLead($fx, 'Paula', '+91 98111 70005', 'MsgUnread');
        $counts = function (int $user) use ($c): array {
            $c->loginAs($user);
            $r = $c->ajax('GET', '/inbox/unread-count');
            Assert::status(200, $r);
            $j = json_decode($r->body, true);
            Assert::true(isset($j['threads'], $j['messages']), 'unread JSON shape');
            return $j;
        };
        $a0 = $counts($fx['salesA']);
        $b0 = $counts($fx['adminA']);
        Assert::status(200, msgTwilio($c, $key, ['From' => '+919811170005', 'Body' => 'Is the 2BHK available?', 'MessageSid' => 'SMUR1']));
        Assert::status(200, msgTwilio($c, $key, ['From' => '+919811170005', 'Body' => 'And the price?', 'MessageSid' => 'SMUR2']));
        $threadId = (int) DB::value("SELECT id FROM inbox_threads WHERE organization_id = ? AND channel = 'sms' AND address = '919811170005'", [$fx['orgA']]);
        Assert::true($threadId > 0, 'thread created');
        $unread = fn (int $user) => (int) Tenant::run($fx['orgA'], fn () => Inbox::unreadFor($threadId, $user));
        Assert::equals(2, $unread($fx['salesA']));
        Assert::equals(2, $unread($fx['adminA']));
        $a1 = $counts($fx['salesA']);
        Assert::equals($a0['threads'] + 1, $a1['threads'], 'user A has one more unread conversation');
        Assert::equals($a0['messages'] + 2, $a1['messages']);

        // User A (salesA) opens the thread: read for A only
        $c->loginAs($fx['salesA']);
        Assert::status(200, $c->get('/inbox/' . $threadId));
        Assert::equals(0, $unread($fx['salesA']));
        Assert::equals(2, $unread($fx['adminA']), 'user B still has it unread');
        Assert::equals($a0['threads'], $counts($fx['salesA'])['threads']);
        $b1 = $counts($fx['adminA']);
        Assert::equals($b0['threads'] + 1, $b1['threads']);
        Assert::equals($b0['messages'] + 2, $b1['messages']);
        $c->loginAs($fx['adminA']);
        Assert::contains('Paula Msg', $c->get('/inbox', ['box' => 'unread'])->body, 'still in B\'s unread folder');
        $c->loginAs($fx['salesA']);
        Assert::notContains('Paula Msg', $c->get('/inbox', ['box' => 'unread'])->body, 'not in A\'s unread folder');

        // A marks it unread again: only the newest message, only for A
        Assert::status(302, $c->post('/inbox/' . $threadId . '/read', ['unread' => '1']));
        Assert::equals(1, $unread($fx['salesA']));
        Assert::equals(2, $unread($fx['adminA']));
        // B opens it; A keeps their unread state
        $c->loginAs($fx['adminA']);
        Assert::status(200, $c->get('/inbox/' . $threadId));
        Assert::equals(0, $unread($fx['adminA']));
        Assert::equals(1, $unread($fx['salesA']));
        Assert::equals($b0['threads'], $counts($fx['adminA'])['threads']);
        // A new inbound message is unread for both again
        Assert::status(200, msgTwilio($c, $key, ['From' => '+919811170005', 'Body' => 'Hello?', 'MessageSid' => 'SMUR3']));
        Assert::equals(1, $unread($fx['adminA']));
        Assert::equals(2, $unread($fx['salesA']));
        Assert::equals(1, (int) DB::value('SELECT COUNT(*) FROM inbox_thread_reads WHERE thread_id = ? AND user_id = ?', [$threadId, $fx['salesA']]));
    },

    'GDPR erase scrubs inbox threads linked to the record or using its email / phone' => function (TestClient $c, array $fx) {
        msgSetup($fx);
        $key = msgSmsKey($fx);
        $email = 'erase-' . bin2hex(random_bytes(4)) . '@msg.test';
        $lead = msgLead($fx, 'Eraser', '+91 98111 70006', 'MsgErase', $email);
        msgLead($fx, 'Keeper', '+91 98111 70007', 'MsgErase');
        Assert::status(200, msgTwilio($c, $key, ['From' => '+919811170006', 'Body' => 'My secret address is 12 Baker St', 'MessageSid' => 'SMER1']));
        Assert::status(200, msgTwilio($c, $key, ['From' => '+919811170007', 'Body' => 'Keep me', 'MessageSid' => 'SMER2']));
        $smsThread = (int) DB::value("SELECT id FROM inbox_threads WHERE organization_id = ? AND channel = 'sms' AND address = '919811170006'", [$fx['orgA']]);
        $keepThread = (int) DB::value("SELECT id FROM inbox_threads WHERE organization_id = ? AND channel = 'sms' AND address = '919811170007'", [$fx['orgA']]);
        // An unlinked email thread whose address is the erased email (and a WhatsApp thread on the same phone)
        $emailThread = (int) Tenant::run($fx['orgA'], function () use ($email) {
            $id = Inbox::threadFor('email', $email);
            DB::update('inbox_threads', ['related_type' => null, 'related_id' => null, 'display_name' => 'Eraser Msg', 'last_preview' => 'Hello Eraser'], ['id' => $id]);
            return $id;
        });
        $waThread = (int) Tenant::run($fx['orgA'], fn () => Inbox::threadFor('whatsapp', '919811170006', null, 'Eraser WA'));
        Assert::true($smsThread > 0 && $emailThread > 0 && $waThread > 0, 'threads exist');

        $c->loginAs($fx['adminA']);
        Assert::status(302, $c->post('/records/lead/' . $lead . '/erase', ['confirm' => 'ERASE']));
        foreach ([$smsThread, $emailThread, $waThread] as $tid) {
            $t = DB::first('SELECT * FROM inbox_threads WHERE id = ?', [$tid]);
            Assert::equals('erased-' . $tid, $t['address'], 'address scrubbed');
            Assert::true($t['last_preview'] === null, 'preview cleared');
            Assert::true($t['display_name'] === null, 'display name cleared');
        }
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM message_logs WHERE thread_id = ? AND body IS NOT NULL', [$smsThread]), 'message bodies cleared');
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM message_logs WHERE organization_id = ? AND body LIKE '%Baker St%'", [$fx['orgA']]));
        Assert::equals('919811170007', DB::value('SELECT address FROM inbox_threads WHERE id = ?', [$keepThread]), 'other threads untouched');
        Assert::equals('Keep me', DB::value('SELECT last_preview FROM inbox_threads WHERE id = ?', [$keepThread]));
        $c->loginAs($fx['salesA']);
        Assert::notContains('Baker St', $c->get('/inbox')->body);
    },
];
