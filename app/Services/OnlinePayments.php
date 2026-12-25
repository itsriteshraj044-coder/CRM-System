<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\Http;
use App\Core\Logger;
use App\Core\Modules;
use App\Core\Tenant;
use App\Models\Payment;

/**
 * Online Payments (feature module "online_payments"): Razorpay Orders + Checkout and Stripe Checkout Sessions for the
 * outstanding balance of an invoice, started from its public share page.
 *
 * Credentials live in payment_gateways (config = encrypted JSON). Every checkout is a payment_attempts row created
 * on the server with the amount to collect; a payment is recorded only from a verified gateway signal (checkout
 * callback signature, Stripe session lookup or a signed webhook), only once per attempt, only for exactly the amount
 * that was ordered and never above the invoice's balance. All methods run inside the invoice organization's tenant.
 */
final class OnlinePayments
{
    public const GATEWAYS = ['razorpay' => 'Razorpay', 'stripe' => 'Stripe'];
    /** Config keys that are secrets: encrypted, never rendered back. */
    public const SECRETS = ['razorpay' => ['key_secret', 'webhook_secret'], 'stripe' => ['secret_key', 'webhook_secret']];
    /** Keys required before the gateway can take payments. */
    public const REQUIRED = ['razorpay' => ['key_id', 'key_secret'], 'stripe' => ['secret_key']];
    /** Invoice statuses that can still receive a payment (same as manual recording). */
    public const PAYABLE = ['draft', 'sent', 'partially_paid'];

    public const RAZORPAY_API = 'https://api.razorpay.com/v1';
    public const STRIPE_API = 'https://api.stripe.com/v1';
    /** Stripe-Signature timestamp tolerance in seconds. */
    public const STRIPE_TOLERANCE = 300;

    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const THREE_DECIMAL = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];

    // ------------------------------------------------------------------ configuration

    /** The current organization's gateway row with its decrypted config (or null). */
    public static function gateway(string $gateway): ?array
    {
        if (!isset(self::GATEWAYS[$gateway])) {
            return null;
        }
        $row = DB::first('SELECT * FROM payment_gateways WHERE organization_id = ? AND gateway = ?', [Tenant::id(), $gateway]);
        if (!$row) {
            return null;
        }
        try {
            $row['config'] = Crypto::decryptArray($row['config']);
        } catch (\Throwable $e) {
            Logger::exception($e);
            $row['config'] = [];
        }
        return $row;
    }

    public static function configured(?array $row): bool
    {
        if (!$row || !$row['is_active']) {
            return false;
        }
        foreach (self::REQUIRED[$row['gateway']] as $k) {
            if (empty($row['config'][$k])) {
                return false;
            }
        }
        return true;
    }

    /** "test" / "live" from the key prefix (rzp_test_ / sk_test_), or null when unknown. */
    public static function mode(string $gateway, array $config): ?string
    {
        $key = (string) ($gateway === 'razorpay' ? ($config['key_id'] ?? '') : ($config['secret_key'] ?? ''));
        if ($key === '') {
            return null;
        }
        if (preg_match('/^(rzp|sk|rk)_test_/', $key)) {
            return 'test';
        }
        return preg_match('/^(rzp|sk|rk)_live_/', $key) ? 'live' : null;
    }

    public static function webhookUrl(string $gateway, string $webhookKey): string
    {
        return url('/webhooks/' . $gateway . '/' . $webhookKey);
    }

    /**
     * Gateways that can collect the balance of $doc right now (empty when the module is off, the document is not an
     * unpaid invoice, or nothing is configured). Keyed by gateway => label.
     */
    public static function available(array $doc): array
    {
        $org = (int) $doc['organization_id'];
        if ($doc['type'] !== 'invoice' || !in_array($doc['status'], self::PAYABLE, true) || SalesDocs::balance($doc) <= 0
            || !Modules::enabled('online_payments', $org)) {
            return [];
        }
        return Tenant::run($org, function () {
            $out = [];
            foreach (self::GATEWAYS as $gw => $label) {
                if (self::configured(self::gateway($gw))) {
                    $out[$gw] = $label;
                }
            }
            return $out;
        });
    }

    // ------------------------------------------------------------------ amounts

    /** Amount in the currency's smallest unit (paise / cents). */
    public static function minor(float $amount, string $currency): int
    {
        $currency = strtoupper($currency);
        $factor = in_array($currency, self::ZERO_DECIMAL, true) ? 1 : (in_array($currency, self::THREE_DECIMAL, true) ? 1000 : 100);
        return (int) round($amount * $factor);
    }

    // ------------------------------------------------------------------ starting a checkout

    /**
     * Create a Razorpay Order for the invoice's current balance and remember it as an attempt.
     * @return array{order_id: string, amount: int, currency: string, key_id: string, attempt_id: int}
     */
    public static function createRazorpayOrder(array $doc): array
    {
        $gw = self::gateway('razorpay');
        if (!self::configured($gw)) {
            throw new \RuntimeException('Online payment is not available for this invoice.');
        }
        $balance = SalesDocs::balance($doc);
        $currency = strtoupper((string) $doc['currency']);
        $minor = self::minor($balance, $currency);
        $c = $gw['config'];
        $r = Http::post(self::RAZORPAY_API . '/orders', [
            'basic' => [(string) $c['key_id'], (string) $c['key_secret']],
            'json' => [
                'amount' => $minor, 'currency' => $currency, 'receipt' => mb_substr((string) $doc['number'], 0, 40),
                'notes' => ['organization_id' => (string) $doc['organization_id'], 'document_id' => (string) $doc['id'], 'invoice' => (string) $doc['number']],
            ],
        ]);
        $orderId = (string) ($r['json']['id'] ?? '');
        if ($r['status'] < 200 || $r['status'] >= 300 || !preg_match('/^order_[A-Za-z0-9]+$/', $orderId)) {
            Logger::error('Razorpay order creation failed', ['status' => $r['status'], 'error' => $r['json']['error']['description'] ?? $r['error'], 'document_id' => $doc['id']]);
            throw new \RuntimeException('The payment could not be started. Please try again later.');
        }
        $attemptId = self::insertAttempt($doc, 'razorpay', $orderId, $balance, $currency, $r['json']);
        return ['order_id' => $orderId, 'amount' => $minor, 'currency' => $currency, 'key_id' => (string) $c['key_id'], 'attempt_id' => $attemptId];
    }

    /**
     * Create a Stripe Checkout Session for the invoice's current balance.
     * @return array{url: string, session_id: string, attempt_id: int}
     */
    public static function createStripeSession(array $doc): array
    {
        $gw = self::gateway('stripe');
        if (!self::configured($gw)) {
            throw new \RuntimeException('Online payment is not available for this invoice.');
        }
        $balance = SalesDocs::balance($doc);
        $currency = strtoupper((string) $doc['currency']);
        $minor = self::minor($balance, $currency);
        $share = SalesDocs::shareUrl($doc);
        $org = Tenant::org();
        $meta = ['organization_id' => (string) $doc['organization_id'], 'document_id' => (string) $doc['id'], 'invoice' => (string) $doc['number']];
        $r = Http::post(self::STRIPE_API . '/checkout/sessions', [
            'basic' => [(string) $gw['config']['secret_key'], ''],
            'form' => [
                'mode' => 'payment',
                'success_url' => $share . '/pay/stripe/return?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url' => $share . '?payment=cancelled',
                'client_reference_id' => (string) $doc['id'],
                'line_items' => [[
                    'quantity' => 1,
                    'price_data' => [
                        'currency' => strtolower($currency), 'unit_amount' => $minor,
                        'product_data' => ['name' => mb_substr('Invoice ' . $doc['number'] . (!empty($org['name']) ? ' · ' . $org['name'] : ''), 0, 250)],
                    ],
                ]],
                'metadata' => $meta,
                'payment_intent_data' => ['metadata' => $meta, 'description' => mb_substr('Invoice ' . $doc['number'], 0, 250)],
            ],
        ]);
        $id = (string) ($r['json']['id'] ?? '');
        $url = (string) ($r['json']['url'] ?? '');
        if ($r['status'] < 200 || $r['status'] >= 300 || !preg_match('/^cs_[A-Za-z0-9_]+$/', $id) || !str_starts_with($url, 'https://')) {
            Logger::error('Stripe checkout session creation failed', ['status' => $r['status'], 'error' => $r['json']['error']['message'] ?? $r['error'], 'document_id' => $doc['id']]);
            throw new \RuntimeException('The payment could not be started. Please try again later.');
        }
        $attemptId = self::insertAttempt($doc, 'stripe', $id, $balance, $currency, ['id' => $id, 'amount_total' => $r['json']['amount_total'] ?? null, 'expires_at' => $r['json']['expires_at'] ?? null]);
        return ['url' => $url, 'session_id' => $id, 'attempt_id' => $attemptId];
    }

    private static function insertAttempt(array $doc, string $gateway, string $orderId, float $amount, string $currency, array $raw): int
    {
        return DB::insert('payment_attempts', [
            'organization_id' => Tenant::id(), 'document_id' => (int) $doc['id'], 'gateway' => $gateway,
            'gateway_order_id' => $orderId, 'amount' => $amount, 'currency' => $currency, 'status' => 'created',
            'raw' => json_encode(['created' => $raw], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'created_at' => DB::now(), 'updated_at' => DB::now(),
        ]);
    }

    /** Attempt of the current organization by gateway order / session id. */
    public static function attempt(string $gateway, string $orderId, ?int $documentId = null): ?array
    {
        $sql = 'SELECT * FROM payment_attempts WHERE organization_id = ? AND gateway = ? AND gateway_order_id = ?';
        $params = [Tenant::id(), $gateway, $orderId];
        if ($documentId !== null) {
            $sql .= ' AND document_id = ?';
            $params[] = $documentId;
        }
        return DB::first($sql, $params);
    }

    // ------------------------------------------------------------------ verification

    /** Razorpay Checkout handler signature: HMAC-SHA256("order_id|payment_id", key_secret). */
    public static function verifyRazorpayCheckout(string $orderId, string $paymentId, string $signature, string $keySecret): bool
    {
        if ($orderId === '' || $paymentId === '' || $signature === '' || $keySecret === '') {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $orderId . '|' . $paymentId, $keySecret), strtolower($signature));
    }

    /** Razorpay webhook: X-Razorpay-Signature = HMAC-SHA256(raw body, webhook secret). */
    public static function verifyRazorpayWebhook(string $raw, ?string $signature, string $secret): bool
    {
        if ($secret === '' || !$signature || $raw === '') {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $raw, $secret), strtolower(trim($signature)));
    }

    /** Stripe webhook: Stripe-Signature "t=...,v1=..." with v1 = HMAC-SHA256("t.payload", secret) and a fresh t. */
    public static function verifyStripeWebhook(string $raw, ?string $header, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || !$header || $raw === '') {
            return false;
        }
        $t = null;
        $sigs = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($k === 't' && ctype_digit($v)) {
                $t = (int) $v;
            } elseif ($k === 'v1' && $v !== '') {
                $sigs[] = strtolower($v);
            }
        }
        if ($t === null || !$sigs || abs(($now ?? time()) - $t) > self::STRIPE_TOLERANCE) {
            return false;
        }
        $expected = hash_hmac('sha256', $t . '.' . $raw, $secret);
        foreach ($sigs as $sig) {
            if (hash_equals($expected, $sig)) {
                return true;
            }
        }
        return false;
    }

    /** Retrieve a Checkout Session from Stripe (used when the client returns from Checkout). */
    public static function fetchStripeSession(string $sessionId): ?array
    {
        $gw = self::gateway('stripe');
        if (!$gw || empty($gw['config']['secret_key']) || !preg_match('/^cs_[A-Za-z0-9_]+$/', $sessionId)) {
            return null;
        }
        $r = Http::get(self::STRIPE_API . '/checkout/sessions/' . rawurlencode($sessionId), [], ['basic' => [(string) $gw['config']['secret_key'], '']]);
        return $r['status'] === 200 && is_array($r['json']) ? $r['json'] : null;
    }

    // ------------------------------------------------------------------ recording

    /**
     * Record a successful gateway payment for an attempt. Idempotent: the attempt row is locked and a paid attempt is
     * never recorded twice. The paid amount must equal the ordered amount, and the ordered amount must still fit in
     * the balance; otherwise the attempt is marked paid without a payments row and the owner is asked to reconcile.
     *
     * @return array{recorded: bool, duplicate: bool, payment_id: ?int, status: string}
     */
    public static function record(int $attemptId, string $gatewayPaymentId, int $paidMinor, string $paidCurrency, array $raw = []): array
    {
        $result = DB::transaction(function () use ($attemptId, $gatewayPaymentId, $paidMinor, $paidCurrency, $raw) {
            $a = DB::first('SELECT * FROM payment_attempts WHERE id = ? AND organization_id = ? FOR UPDATE', [$attemptId, Tenant::id()]);
            if (!$a) {
                return ['recorded' => false, 'duplicate' => false, 'payment_id' => null, 'status' => 'missing'];
            }
            if ($a['status'] === 'paid') {
                return ['recorded' => false, 'duplicate' => true, 'payment_id' => $a['payment_id'] ? (int) $a['payment_id'] : null, 'status' => 'paid'];
            }
            $doc = DB::first('SELECT * FROM sales_documents WHERE id = ? AND organization_id = ? AND deleted_at IS NULL FOR UPDATE', [$a['document_id'], Tenant::id()]);
            $log = json_decode((string) $a['raw'], true) ?: [];
            $log['paid'] = $raw;
            $problem = null;
            if (!$doc || $doc['type'] !== 'invoice') {
                $problem = 'the invoice no longer exists';
            } elseif (!in_array($doc['status'], self::PAYABLE, true)) {
                $problem = 'the invoice is ' . SalesDocs::statusLabel('invoice', $doc['status']);
            } elseif (strtoupper($paidCurrency) !== strtoupper((string) $a['currency']) || $paidMinor !== self::minor((float) $a['amount'], (string) $a['currency'])) {
                $problem = 'the amount paid does not match the amount ordered';
            } elseif ((float) $a['amount'] > SalesDocs::balance($doc) + 0.004) {
                $problem = 'the amount exceeds the current balance due';
            }
            $paymentId = null;
            if ($problem === null) {
                $paymentId = Payment::create([
                    'document_id' => (int) $doc['id'], 'amount' => (float) $a['amount'], 'paid_at' => SalesDocs::today(),
                    'method' => 'online', 'reference' => mb_substr($gatewayPaymentId, 0, 190),
                    'notes' => self::GATEWAYS[$a['gateway']] . ' ' . ($a['gateway'] === 'stripe' ? 'checkout session ' : 'order ') . $a['gateway_order_id'],
                    'created_by' => null, 'created_at' => DB::now(),
                ]);
            } else {
                $log['reconcile'] = $problem;
            }
            DB::update('payment_attempts', [
                'status' => 'paid', 'gateway_payment_id' => mb_substr($gatewayPaymentId, 0, 190), 'payment_id' => $paymentId,
                'raw' => json_encode($log, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'updated_at' => DB::now(),
            ], ['id' => $attemptId, 'organization_id' => Tenant::id()]);
            [$from, $to] = $paymentId ? SalesDocs::refreshPayments((int) $doc['id']) : ['', ''];
            return ['recorded' => $paymentId !== null, 'duplicate' => false, 'payment_id' => $paymentId, 'status' => 'paid',
                '_doc' => $doc, '_attempt' => $a, '_from' => $from, '_to' => $to, '_problem' => $problem];
        });
        if (!$result['duplicate'] && $result['status'] === 'paid') {
            self::announce($result['_attempt'], $result['_doc'], $gatewayPaymentId, $result['_from'], $result['_to'], $result['_problem']);
        }
        return array_intersect_key($result, array_flip(['recorded', 'duplicate', 'payment_id', 'status']));
    }

    /** Audit, timeline and owner notification after a gateway payment. */
    private static function announce(array $a, ?array $doc, string $gatewayPaymentId, string $from, string $to, ?string $problem): void
    {
        $gwName = self::GATEWAYS[$a['gateway']];
        $money = money($a['amount'], $a['currency']);
        $number = $doc['number'] ?? ('#' . $a['document_id']);
        try {
            if ($problem === null) {
                $paidFull = $to === 'paid';
                Audit::log('invoice.online_payment', 'invoice', (int) $a['document_id'], "$number: online payment of $money received via $gwName ($gatewayPaymentId)" . ($paidFull ? ' (paid in full)' : ''),
                    $from !== $to ? ['status' => ['from' => $from, 'to' => $to]] : []);
                SalesDocs::logRelated($doc, 'updated', "Online payment of $money received via $gwName for invoice $number" . ($paidFull ? ' (paid in full)' : ''));
                if (!empty($doc['owner_id'])) {
                    Notifier::notify((int) $doc['owner_id'], 'invoice_paid_online', "Payment received for invoice $number",
                        "Your client paid $money online via $gwName (reference $gatewayPaymentId)." . ($paidFull ? ' The invoice is now paid in full.' : ''), '/invoices/' . $a['document_id']);
                }
            } else {
                Audit::log('invoice.online_payment_unmatched', 'invoice', (int) $a['document_id'], "$number: $gwName payment $gatewayPaymentId of $money was not recorded because $problem — reconcile or refund it in the $gwName dashboard");
                $notify = !empty($doc['owner_id']) ? [(int) $doc['owner_id']] : [];
                foreach ($notify as $uid) {
                    Notifier::notify($uid, 'invoice_payment_unmatched', "Online payment needs attention: invoice $number",
                        "A $gwName payment of $money ($gatewayPaymentId) was received but not recorded because $problem. Please reconcile it or refund it in your $gwName dashboard.", '/invoices/' . $a['document_id']);
                }
                if (!$notify) {
                    Notifier::notifyAdmins('invoice_payment_unmatched', "Online payment needs attention: invoice $number",
                        "A $gwName payment of $money ($gatewayPaymentId) was received but not recorded because $problem.", '/invoices/' . $a['document_id']);
                }
            }
        } catch (\Throwable $e) {
            Logger::exception($e);
        }
    }

    /** Mark an unpaid attempt as failed / expired (never downgrades a paid one). */
    public static function markAttempt(int $attemptId, string $status, array $raw = []): void
    {
        if (!in_array($status, ['failed', 'expired'], true)) {
            return;
        }
        $a = DB::first('SELECT raw FROM payment_attempts WHERE id = ? AND organization_id = ?', [$attemptId, Tenant::id()]);
        if (!$a) {
            return;
        }
        $log = json_decode((string) $a['raw'], true) ?: [];
        $log[$status] = $raw;
        DB::query("UPDATE payment_attempts SET status = ?, raw = ?, updated_at = ? WHERE id = ? AND organization_id = ? AND status = 'created'",
            [$status, json_encode($log, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), DB::now(), $attemptId, Tenant::id()]);
    }
}
