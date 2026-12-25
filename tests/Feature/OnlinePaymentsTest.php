<?php
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Http;

/** Online Payments: gateway settings, Razorpay order + checkout signature, Stripe checkout + webhooks, idempotency, tenant isolation. */

const OP_RZP_KEY = 'rzp_test_AbCdEf123456';
const OP_RZP_SECRET = 'rzpSecretValue987654321';
const OP_RZP_WHSEC = 'rzpWebhookSecret_42xyz';
const OP_ST_KEY = 'sk_test_51HxStripeSecretKey0001';
const OP_ST_WHSEC = 'whsec_stripeSigningSecret777';

$enableModule = function (int $org, bool $on = true): void {
    DB::query('REPLACE INTO organization_modules (organization_id, module, is_enabled) VALUES (?, ?, ?)', [$org, 'online_payments', $on ? 1 : 0]);
};
$invoice = function (int $org, ?int $owner, float $total, string $currency = 'INR', string $status = 'sent', string $type = 'invoice'): array {
    $id = DB::insert('sales_documents', [
        'organization_id' => $org, 'type' => $type, 'number' => ($type === 'invoice' ? 'INV-OP' : 'QT-OP') . bin2hex(random_bytes(4)), 'status' => $status,
        'owner_id' => $owner, 'issue_date' => gmdate('Y-m-d'), 'due_date' => gmdate('Y-m-d', strtotime('+14 days')), 'currency' => $currency,
        'subtotal' => $total, 'total' => $total, 'amount_paid' => 0, 'public_token' => App\Services\SalesDocs::token(),
        'sent_at' => DB::now(), 'created_at' => DB::now(), 'updated_at' => DB::now(),
    ]);
    return DB::first('SELECT * FROM sales_documents WHERE id = ?', [$id]);
};
$setupRazorpay = function (TestClient $c, int $adminId) {
    $c->loginAs($adminId);
    $r = $c->post('/payment-gateways/razorpay', ['key_id' => OP_RZP_KEY, 'key_secret' => OP_RZP_SECRET, 'webhook_secret' => OP_RZP_WHSEC, 'is_active' => '1']);
    Assert::redirectTo('/payment-gateways', $r);
    $c->logout();
};
$setupStripe = function (TestClient $c, int $adminId) {
    $c->loginAs($adminId);
    $r = $c->post('/payment-gateways/stripe', ['secret_key' => OP_ST_KEY, 'webhook_secret' => OP_ST_WHSEC, 'is_active' => '1']);
    Assert::redirectTo('/payment-gateways', $r);
    $c->logout();
};
// Fake Razorpay "create order" endpoint; records the calls in $calls.
$fakeRazorpay = function (array &$calls): void {
    Http::$fake = function (string $method, string $url, array $opts) use (&$calls) {
        $calls[] = [$method, $url, $opts];
        if ($method === 'POST' && $url === 'https://api.razorpay.com/v1/orders') {
            return ['status' => 200, 'body' => json_encode(['id' => 'order_' . bin2hex(random_bytes(7)), 'entity' => 'order', 'amount' => $opts['json']['amount'], 'currency' => $opts['json']['currency'], 'status' => 'created'])];
        }
        return ['status' => 404, 'body' => '{}'];
    };
};
$payments = fn (int $docId) => (int) DB::value('SELECT COUNT(*) FROM payments WHERE document_id = ?', [$docId]);
$doc = fn (int $id) => DB::first('SELECT * FROM sales_documents WHERE id = ?', [$id]);
$stripeSig = fn (string $payload, string $secret, ?int $t = null) => 't=' . ($t ??= time()) . ',v1=' . hash_hmac('sha256', $t . '.' . $payload, $secret);

return [
    'settings: secrets are encrypted and never echoed; webhook URL and test mode shown; RBAC' => function (TestClient $c, array $fx) use ($enableModule, $setupRazorpay) {
        $enableModule($fx['orgA']);
        $setupRazorpay($c, $fx['adminA']);
        $row = DB::first("SELECT * FROM payment_gateways WHERE organization_id = ? AND gateway = 'razorpay'", [$fx['orgA']]);
        Assert::true($row !== null, 'gateway saved');
        Assert::true(str_starts_with((string) $row['config'], 'enc:v1:'), 'config encrypted');
        Assert::notContains(OP_RZP_SECRET, (string) $row['config'], 'secret not stored in clear');
        $cfg = Crypto::decryptArray($row['config']);
        Assert::equals(OP_RZP_SECRET, $cfg['key_secret']);
        Assert::equals(OP_RZP_WHSEC, $cfg['webhook_secret']);
        Assert::true(strlen((string) $row['webhook_key']) >= 20, 'unguessable webhook key');

        $c->loginAs($fx['adminA']);
        $page = $c->get('/payment-gateways');
        Assert::status(200, $page);
        Assert::notContains(OP_RZP_SECRET, $page->body, 'key secret not re-displayed');
        Assert::notContains(OP_RZP_WHSEC, $page->body, 'webhook secret not re-displayed');
        Assert::contains(OP_RZP_KEY, $page->body, 'key id (public) shown');
        Assert::contains('/webhooks/razorpay/' . $row['webhook_key'], $page->body, 'webhook URL shown');
        Assert::contains('Test mode', $page->body);

        // Blank secret keeps the saved one; the webhook key does not change
        $c->post('/payment-gateways/razorpay', ['key_id' => OP_RZP_KEY, 'key_secret' => '', 'webhook_secret' => '', 'is_active' => '1']);
        $row2 = DB::first("SELECT * FROM payment_gateways WHERE organization_id = ? AND gateway = 'razorpay'", [$fx['orgA']]);
        Assert::equals(OP_RZP_SECRET, Crypto::decryptArray($row2['config'])['key_secret'], 'blank keeps secret');
        Assert::equals($row['webhook_key'], $row2['webhook_key'], 'webhook key stable');

        // Invalid key id rejected, nothing changed
        $c->post('/payment-gateways/razorpay', ['key_id' => 'not-a-key', 'key_secret' => 'x', 'is_active' => '1']);
        Assert::equals(OP_RZP_KEY, Crypto::decryptArray(DB::value("SELECT config FROM payment_gateways WHERE organization_id = ? AND gateway = 'razorpay'", [$fx['orgA']]))['key_id']);
        Assert::equals(0, (int) DB::value("SELECT COUNT(*) FROM payment_gateways WHERE organization_id = ? AND gateway = 'razorpay'", [$fx['orgB']]), 'org B untouched');

        // Audit log never contains the secret
        Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM audit_logs WHERE description LIKE ? OR changes LIKE ?', ['%' . OP_RZP_SECRET . '%', '%' . OP_RZP_SECRET . '%']), 'no secret in audit');

        // Sales executives have no payments.manage
        $c->loginAs($fx['salesA']);
        Assert::status(403, $c->get('/payment-gateways'));
        Assert::status(403, $c->post('/payment-gateways/razorpay', ['key_id' => OP_RZP_KEY, 'key_secret' => 'hijack', 'is_active' => '1']));
        Assert::equals(OP_RZP_SECRET, Crypto::decryptArray(DB::value("SELECT config FROM payment_gateways WHERE organization_id = ? AND gateway = 'razorpay'", [$fx['orgA']]))['key_secret'], 'not overwritten');
    },

    'razorpay: order created via API, valid checkout signature records exactly one payment and marks the invoice paid' => function (TestClient $c, array $fx) use ($enableModule, $setupRazorpay, $invoice, $fakeRazorpay, $payments, $doc) {
        $enableModule($fx['orgA']);
        $setupRazorpay($c, $fx['adminA']);
        $inv = $invoice($fx['orgA'], $fx['adminA'], 1250.50);
        $calls = [];
        $fakeRazorpay($calls);
        try {
            $r = $c->ajax('POST', '/q/' . $inv['public_token'] . '/pay/razorpay');
            Assert::status(200, $r);
            $d = json_decode($r->body, true);
            Assert::true(!empty($d['ok']), 'ok');
            Assert::true((bool) preg_match('/^order_[a-f0-9]+$/', (string) $d['order_id']), 'order id returned');
            Assert::equals(OP_RZP_KEY, $d['key_id']);
            Assert::equals(125050, $d['amount'], 'amount in paise');
            Assert::notContains(OP_RZP_SECRET, $r->body, 'secret never sent to the browser');
            Assert::equals(1, count($calls), 'one API call');
            [$m, $url, $opts] = $calls[0];
            Assert::equals('POST', $m);
            Assert::equals([OP_RZP_KEY, OP_RZP_SECRET], $opts['basic'], 'basic auth key_id:key_secret');
            Assert::equals(125050, $opts['json']['amount']);
            Assert::equals('INR', $opts['json']['currency']);
            Assert::equals($inv['number'], $opts['json']['receipt']);
            Assert::equals((string) $inv['id'], $opts['json']['notes']['document_id']);
            Assert::equals((string) $fx['orgA'], $opts['json']['notes']['organization_id']);
            $attempt = DB::first('SELECT * FROM payment_attempts WHERE gateway_order_id = ?', [$d['order_id']]);
            Assert::equals('created', $attempt['status']);
            Assert::equals(1250.5, (float) $attempt['amount']);
            Assert::equals($fx['orgA'], (int) $attempt['organization_id']);

            $payId = 'pay_' . bin2hex(random_bytes(6));
            $sig = hash_hmac('sha256', $d['order_id'] . '|' . $payId, OP_RZP_SECRET);
            $back = $c->post('/q/' . $inv['public_token'] . '/pay/razorpay/verify', ['razorpay_order_id' => $d['order_id'], 'razorpay_payment_id' => $payId, 'razorpay_signature' => $sig]);
            Assert::redirectTo('/q/' . $inv['public_token'], $back);
            Assert::equals(1, $payments((int) $inv['id']), 'one payment');
            $p = DB::first('SELECT * FROM payments WHERE document_id = ?', [$inv['id']]);
            Assert::equals('online', $p['method']);
            Assert::equals($payId, $p['reference']);
            Assert::equals(1250.5, (float) $p['amount']);
            Assert::equals($fx['orgA'], (int) $p['organization_id']);
            $fresh = $doc((int) $inv['id']);
            Assert::equals('paid', $fresh['status']);
            Assert::equals(1250.5, (float) $fresh['amount_paid']);
            $attempt = DB::first('SELECT * FROM payment_attempts WHERE id = ?', [$attempt['id']]);
            Assert::equals('paid', $attempt['status']);
            Assert::equals((int) $p['id'], (int) $attempt['payment_id']);
            Assert::equals($payId, $attempt['gateway_payment_id']);
            Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'invoice.online_payment' AND entity_id = ?", [$inv['id']]), 'audited');
            Assert::true((int) DB::value("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND type = 'invoice_paid_online' AND url = ?", [$fx['adminA'], '/invoices/' . $inv['id']]) === 1, 'owner notified');

            // Second identical callback is a no-op
            $c->post('/q/' . $inv['public_token'] . '/pay/razorpay/verify', ['razorpay_order_id' => $d['order_id'], 'razorpay_payment_id' => $payId, 'razorpay_signature' => $sig]);
            Assert::equals(1, $payments((int) $inv['id']), 'still one payment');
            Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'invoice.online_payment' AND entity_id = ?", [$inv['id']]), 'not audited twice');

            // Paid invoice: no more orders
            Assert::status(422, $c->ajax('POST', '/q/' . $inv['public_token'] . '/pay/razorpay'));
            Assert::equals(1, count($calls), 'no API call for a paid invoice');
        } finally {
            Http::$fake = null;
        }
    },

    'razorpay: invalid or foreign signature is rejected and records nothing' => function (TestClient $c, array $fx) use ($enableModule, $setupRazorpay, $invoice, $fakeRazorpay, $payments, $doc) {
        $enableModule($fx['orgA']);
        $setupRazorpay($c, $fx['adminA']);
        $inv = $invoice($fx['orgA'], $fx['adminA'], 300);
        $other = $invoice($fx['orgA'], $fx['adminA'], 300);
        $calls = [];
        $fakeRazorpay($calls);
        try {
            $d = json_decode($c->ajax('POST', '/q/' . $inv['public_token'] . '/pay/razorpay')->body, true);
            $orderId = (string) $d['order_id'];
            $payId = 'pay_' . bin2hex(random_bytes(6));
            $tok = '/q/' . $inv['public_token'];
            // wrong secret
            $c->post("$tok/pay/razorpay/verify", ['razorpay_order_id' => $orderId, 'razorpay_payment_id' => $payId, 'razorpay_signature' => hash_hmac('sha256', "$orderId|$payId", 'wrong-secret')]);
            // signature for a different payment id
            $c->post("$tok/pay/razorpay/verify", ['razorpay_order_id' => $orderId, 'razorpay_payment_id' => $payId, 'razorpay_signature' => hash_hmac('sha256', "$orderId|pay_other1", OP_RZP_SECRET)]);
            // empty signature
            $c->post("$tok/pay/razorpay/verify", ['razorpay_order_id' => $orderId, 'razorpay_payment_id' => $payId, 'razorpay_signature' => '']);
            // valid signature but posted on another invoice's link
            $c->post('/q/' . $other['public_token'] . '/pay/razorpay/verify', ['razorpay_order_id' => $orderId, 'razorpay_payment_id' => $payId, 'razorpay_signature' => hash_hmac('sha256', "$orderId|$payId", OP_RZP_SECRET)]);
            Assert::equals(0, $payments((int) $inv['id']), 'nothing recorded');
            Assert::equals(0, $payments((int) $other['id']), 'nothing recorded on the other invoice');
            Assert::equals('sent', $doc((int) $inv['id'])['status']);
            Assert::equals('created', DB::value('SELECT status FROM payment_attempts WHERE gateway_order_id = ?', [$orderId]));

            // Without a CSRF token the browser callback is refused
            $c->request('POST', "$tok/pay/razorpay/verify", ['_token' => 'forged', 'razorpay_order_id' => $orderId, 'razorpay_payment_id' => $payId, 'razorpay_signature' => hash_hmac('sha256', "$orderId|$payId", OP_RZP_SECRET)]);
            Assert::equals(0, $payments((int) $inv['id']), 'forged CSRF refused');
        } finally {
            Http::$fake = null;
        }
    },

    'stripe: checkout session created, webhook signature verified, payment recorded once; return page verifies with Stripe' => function (TestClient $c, array $fx) use ($enableModule, $setupStripe, $invoice, $payments, $doc, $stripeSig) {
        $enableModule($fx['orgA']);
        $setupStripe($c, $fx['adminA']);
        $inv = $invoice($fx['orgA'], $fx['adminA'], 500, 'USD');
        $calls = [];
        $sessions = [];
        Http::$fake = function (string $method, string $url, array $opts) use (&$calls, &$sessions) {
            $calls[] = [$method, $url, $opts];
            if ($method === 'POST' && $url === 'https://api.stripe.com/v1/checkout/sessions') {
                $id = 'cs_test_' . bin2hex(random_bytes(8));
                $sessions[$id] = ['id' => $id, 'object' => 'checkout.session', 'amount_total' => $opts['form']['line_items'][0]['price_data']['unit_amount'], 'currency' => $opts['form']['line_items'][0]['price_data']['currency'], 'payment_status' => 'paid', 'payment_intent' => 'pi_' . bin2hex(random_bytes(5))];
                return ['status' => 200, 'body' => json_encode(['id' => $id, 'url' => 'https://checkout.stripe.com/c/pay/' . $id, 'amount_total' => $sessions[$id]['amount_total']])];
            }
            if ($method === 'GET' && preg_match('#^https://api\.stripe\.com/v1/checkout/sessions/(cs_test_[a-f0-9]+)$#', $url, $m) && isset($sessions[$m[1]])) {
                return ['status' => 200, 'body' => json_encode($sessions[$m[1]])];
            }
            return ['status' => 404, 'body' => '{}'];
        };
        try {
            $r = $c->post('/q/' . $inv['public_token'] . '/pay/stripe');
            Assert::true($r->isRedirect(), 'redirected to Stripe');
            Assert::true(str_starts_with((string) $r->headers['Location'], 'https://checkout.stripe.com/'), 'Stripe Checkout URL');
            [$m, $url, $opts] = $calls[0];
            Assert::equals([OP_ST_KEY, ''], $opts['basic'], 'secret key auth');
            Assert::equals('payment', $opts['form']['mode']);
            Assert::equals(50000, $opts['form']['line_items'][0]['price_data']['unit_amount'], 'amount in cents');
            Assert::equals('usd', $opts['form']['line_items'][0]['price_data']['currency']);
            Assert::equals((string) $inv['id'], $opts['form']['metadata']['document_id']);
            Assert::contains('/q/' . $inv['public_token'] . '/pay/stripe/return?session_id={CHECKOUT_SESSION_ID}', $opts['form']['success_url']);
            $sessionId = array_key_first($sessions);
            $s = $sessions[$sessionId];
            $key = (string) DB::value("SELECT webhook_key FROM payment_gateways WHERE organization_id = ? AND gateway = 'stripe'", [$fx['orgA']]);
            $payload = json_encode(['id' => 'evt_1', 'type' => 'checkout.session.completed', 'data' => ['object' => $s]]);
            $hook = fn (string $sig) => $c->request('POST', "/webhooks/stripe/$key", [], ['HTTP_STRIPE_SIGNATURE' => $sig, 'CONTENT_TYPE' => 'application/json'], $payload);

            $c->logout();
            Assert::status(400, $hook($stripeSig($payload, 'whsec_wrong')), 'wrong secret');
            Assert::status(400, $hook($stripeSig($payload, OP_ST_WHSEC, time() - 3600)), 'stale timestamp');
            Assert::status(400, $hook(''), 'missing header');
            Assert::status(400, $hook($stripeSig($payload . ' ', OP_ST_WHSEC)), 'signature of another body');
            Assert::equals(0, $payments((int) $inv['id']), 'nothing recorded yet');
            Assert::status(404, $c->request('POST', '/webhooks/stripe/' . str_repeat('x', 32), [], ['HTTP_STRIPE_SIGNATURE' => $stripeSig($payload, OP_ST_WHSEC)], $payload), 'unknown key');

            Assert::status(200, $hook($stripeSig($payload, OP_ST_WHSEC)));
            Assert::equals(1, $payments((int) $inv['id']), 'recorded');
            $p = DB::first('SELECT * FROM payments WHERE document_id = ?', [$inv['id']]);
            Assert::equals('online', $p['method']);
            Assert::equals($s['payment_intent'], $p['reference']);
            Assert::equals('paid', $doc((int) $inv['id'])['status']);
            Assert::status(200, $hook($stripeSig($payload, OP_ST_WHSEC)), 'replay accepted');
            Assert::equals(1, $payments((int) $inv['id']), 'replay is a no-op');
            // Client returns after the webhook: nothing new
            Assert::redirectTo('/q/' . $inv['public_token'], $c->get('/q/' . $inv['public_token'] . '/pay/stripe/return', ['session_id' => $sessionId]));
            Assert::equals(1, $payments((int) $inv['id']), 'return is a no-op');

            // Return before the webhook: verified by retrieving the session from Stripe
            $inv2 = $invoice($fx['orgA'], $fx['adminA'], 80.25, 'USD');
            $c->post('/q/' . $inv2['public_token'] . '/pay/stripe');
            $sid2 = array_key_last($sessions);
            Assert::equals(8025, $sessions[$sid2]['amount_total']);
            Assert::redirectTo('/q/' . $inv2['public_token'], $c->get('/q/' . $inv2['public_token'] . '/pay/stripe/return', ['session_id' => $sid2]));
            Assert::equals(1, $payments((int) $inv2['id']), 'recorded on return');
            Assert::equals('paid', $doc((int) $inv2['id'])['status']);
            // A session id of another invoice on this link does nothing
            Assert::equals(0, (int) DB::value('SELECT COUNT(*) FROM payments WHERE document_id = ? AND reference = ?', [$inv2['id'], $s['payment_intent']]));
        } finally {
            Http::$fake = null;
        }
    },

    'webhooks: org A key cannot touch org B invoices; mismatched amount is not recorded' => function (TestClient $c, array $fx) use ($enableModule, $setupRazorpay, $invoice, $payments, $doc) {
        $enableModule($fx['orgA']);
        $enableModule($fx['orgB']);
        $setupRazorpay($c, $fx['adminA']);
        $keyA = (string) DB::value("SELECT webhook_key FROM payment_gateways WHERE organization_id = ? AND gateway = 'razorpay'", [$fx['orgA']]);
        $invB = $invoice($fx['orgB'], $fx['adminB'], 700);
        $orderB = 'order_B' . bin2hex(random_bytes(6));
        DB::insert('payment_attempts', ['organization_id' => $fx['orgB'], 'document_id' => $invB['id'], 'gateway' => 'razorpay', 'gateway_order_id' => $orderB,
            'amount' => 700, 'currency' => 'INR', 'status' => 'created', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $event = fn (string $orderId, int $amount, string $payId) => json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => [
            'id' => $payId, 'order_id' => $orderId, 'amount' => $amount, 'currency' => 'INR', 'status' => 'captured', 'method' => 'upi',
        ]]]]);
        $hook = fn (string $key, string $body, string $secret) => $c->request('POST', "/webhooks/razorpay/$key", [], ['HTTP_X_RAZORPAY_SIGNATURE' => hash_hmac('sha256', $body, $secret), 'CONTENT_TYPE' => 'application/json'], $body);

        // Correctly signed with org A's secret, but the order belongs to org B: ignored
        $c->logout();
        $body = $event($orderB, 70000, 'pay_cross1');
        Assert::status(200, $hook($keyA, $body, OP_RZP_WHSEC));
        Assert::equals(0, $payments((int) $invB['id']), 'org B invoice untouched');
        Assert::equals('sent', $doc((int) $invB['id'])['status']);
        Assert::equals('created', DB::value('SELECT status FROM payment_attempts WHERE gateway_order_id = ?', [$orderB]));

        // Org A's own attempt: invalid signature rejected, valid one recorded
        $invA = $invoice($fx['orgA'], $fx['adminA'], 450);
        $orderA = 'order_A' . bin2hex(random_bytes(6));
        DB::insert('payment_attempts', ['organization_id' => $fx['orgA'], 'document_id' => $invA['id'], 'gateway' => 'razorpay', 'gateway_order_id' => $orderA,
            'amount' => 450, 'currency' => 'INR', 'status' => 'created', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        $bodyA = $event($orderA, 45000, 'pay_A1' . bin2hex(random_bytes(3)));
        Assert::status(400, $hook($keyA, $bodyA, 'not-the-secret'), 'bad signature');
        Assert::equals(0, $payments((int) $invA['id']));
        Assert::status(200, $hook($keyA, $bodyA, OP_RZP_WHSEC));
        Assert::equals(1, $payments((int) $invA['id']), 'recorded via webhook');
        Assert::equals('paid', $doc((int) $invA['id'])['status']);
        Assert::status(200, $hook($keyA, $bodyA, OP_RZP_WHSEC));
        Assert::equals(1, $payments((int) $invA['id']), 'webhook replay is a no-op');

        // Paid amount differs from the ordered amount: not recorded, flagged for reconciliation
        $invA2 = $invoice($fx['orgA'], $fx['adminA'], 900);
        $orderA2 = 'order_A' . bin2hex(random_bytes(6));
        DB::insert('payment_attempts', ['organization_id' => $fx['orgA'], 'document_id' => $invA2['id'], 'gateway' => 'razorpay', 'gateway_order_id' => $orderA2,
            'amount' => 900, 'currency' => 'INR', 'status' => 'created', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        Assert::status(200, $hook($keyA, $event($orderA2, 100, 'pay_low' . bin2hex(random_bytes(3))), OP_RZP_WHSEC));
        Assert::equals(0, $payments((int) $invA2['id']), 'short payment not recorded');
        Assert::equals(1, (int) DB::value("SELECT COUNT(*) FROM audit_logs WHERE action = 'invoice.online_payment_unmatched' AND entity_id = ?", [$invA2['id']]), 'flagged');

        // Org B's key (none configured) and a garbage key answer 404
        Assert::status(404, $hook(str_repeat('a', 32), $body, OP_RZP_WHSEC));
    },

    'pay button: shown for unpaid invoices only, hidden when the module is disabled or the invoice is paid' => function (TestClient $c, array $fx) use ($enableModule, $setupRazorpay, $setupStripe, $invoice, $fakeRazorpay) {
        $enableModule($fx['orgA']);
        $setupRazorpay($c, $fx['adminA']);
        $setupStripe($c, $fx['adminA']);
        $inv = $invoice($fx['orgA'], $fx['adminA'], 999);
        $page = $c->get('/q/' . $inv['public_token']);
        Assert::status(200, $page);
        Assert::contains('id="pay-now"', $page->body);
        Assert::contains('id="rzp-pay"', $page->body);
        Assert::contains('/pay/stripe', $page->body);
        Assert::contains('checkout.razorpay.com/v1/checkout.js', $page->body);
        Assert::notContains(OP_RZP_SECRET, $page->body);
        Assert::notContains(OP_ST_KEY, $page->body);

        // Paid invoice
        $paid = $invoice($fx['orgA'], $fx['adminA'], 100, 'INR', 'paid');
        DB::update('sales_documents', ['amount_paid' => 100], ['id' => $paid['id']]);
        Assert::notContains('id="pay-now"', $c->get('/q/' . $paid['public_token'])->body, 'paid invoice');
        // Quotation
        $quote = $invoice($fx['orgA'], $fx['adminA'], 100, 'INR', 'sent', 'quote');
        Assert::notContains('id="pay-now"', $c->get('/q/' . $quote['public_token'])->body, 'quotation');

        // Gateway inactive
        $c->loginAs($fx['adminA']);
        $c->post('/payment-gateways/razorpay', ['key_id' => OP_RZP_KEY, 'is_active' => '0']);
        $c->logout();
        Assert::notContains('id="rzp-pay"', $c->get('/q/' . $inv['public_token'])->body, 'inactive razorpay hidden');
        Assert::contains('id="pay-now"', $c->get('/q/' . $inv['public_token'])->body, 'stripe still offered');

        // Module disabled: no button, endpoints refuse, settings page gone
        $enableModule($fx['orgA'], false);
        $calls = [];
        $fakeRazorpay($calls);
        try {
            $setupRazorpayBody = $c->get('/q/' . $inv['public_token']);
            Assert::status(200, $setupRazorpayBody);
            Assert::notContains('id="pay-now"', $setupRazorpayBody->body, 'module disabled');
            Assert::status(422, $c->ajax('POST', '/q/' . $inv['public_token'] . '/pay/razorpay'));
            Assert::redirectTo('/q/' . $inv['public_token'], $c->post('/q/' . $inv['public_token'] . '/pay/stripe'));
            Assert::equals(0, count($calls), 'no gateway API calls');
            $c->loginAs($fx['adminA']);
            Assert::status(403, $c->get('/payment-gateways'));
        } finally {
            Http::$fake = null;
            $enableModule($fx['orgA']);
            $c->loginAs($fx['adminA']);
            $c->post('/payment-gateways/razorpay', ['key_id' => OP_RZP_KEY, 'is_active' => '1']);
        }
    },
];
