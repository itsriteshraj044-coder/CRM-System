<?php
declare(strict_types=1);

namespace App\Controllers\Webhook;

use App\Controllers\Controller;
use App\Controllers\PublicPaymentController;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Logger;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\OnlinePayments;

/**
 * Payment gateway webhooks (no session, no CSRF):
 *   POST /webhooks/razorpay/{key}  X-Razorpay-Signature = HMAC-SHA256(raw body, webhook secret)
 *   POST /webhooks/stripe/{key}    Stripe-Signature t=..,v1=.. = HMAC-SHA256("t.body", webhook secret), 5 min tolerance
 * {key} is the organization's unguessable per-gateway webhook key: it selects the organization whose secret is used,
 * and payments are only ever matched to that organization's own attempts. Anything unverifiable fails closed.
 */
final class PaymentWebhookController extends Controller
{
    /** @return array{0: ?array, 1: ?Response} [gateway row with decrypted config, error response] */
    private function boot(Request $request, string $gateway, string $key): array
    {
        if (!RateLimiter::attempt('payment-webhook:' . $request->ip(), 600, 60)) {
            return [null, Response::text('Too many requests', 429)];
        }
        if (strlen($request->body()) > 262144) {
            return [null, Response::text('Payload too large', 413)];
        }
        $row = strlen($key) >= 20 && strlen($key) <= 64
            ? DB::first('SELECT g.* FROM payment_gateways g JOIN organizations o ON o.id = g.organization_id AND o.deleted_at IS NULL WHERE g.webhook_key = ? AND g.gateway = ?', [$key, $gateway])
            : null;
        if (!$row || !hash_equals((string) $row['webhook_key'], $key)) {
            return [null, Response::text('Not found', 404)];
        }
        try {
            $row['config'] = Crypto::decryptArray($row['config']);
        } catch (\Throwable $e) {
            Logger::exception($e);
            return [null, Response::text('Not configured', 503)];
        }
        if (empty($row['config']['webhook_secret'])) {
            return [null, Response::text('Webhook secret not configured', 403)];
        }
        return [$row, null];
    }

    private function touch(array $row): void
    {
        DB::update('payment_gateways', ['last_webhook_at' => DB::now()], ['id' => $row['id'], 'organization_id' => $row['organization_id']]);
    }

    public function razorpay(Request $request, int|string $key): Response
    {
        [$row, $error] = $this->boot($request, 'razorpay', (string) $key);
        if ($error) {
            return $error;
        }
        $raw = $request->body();
        if (!OnlinePayments::verifyRazorpayWebhook($raw, $request->header('X-Razorpay-Signature'), (string) $row['config']['webhook_secret'])) {
            Logger::info('Razorpay webhook signature rejected', ['organization_id' => $row['organization_id']]);
            return Response::text('Invalid signature', 400);
        }
        $event = json_decode($raw, true);
        if (!is_array($event)) {
            return Response::text('Invalid payload', 400);
        }
        return Tenant::run((int) $row['organization_id'], function () use ($row, $event) {
            $this->touch($row);
            $type = (string) ($event['event'] ?? '');
            $payment = $event['payload']['payment']['entity'] ?? null;
            $order = $event['payload']['order']['entity'] ?? null;
            $orderId = (string) ($payment['order_id'] ?? $order['id'] ?? '');
            $attempt = $orderId !== '' ? OnlinePayments::attempt('razorpay', $orderId) : null;
            if (!$attempt) {
                return Response::json(['ok' => true, 'ignored' => 'unknown order']);
            }
            if (in_array($type, ['payment.captured', 'order.paid'], true) && is_array($payment)) {
                $status = (string) ($payment['status'] ?? '');
                if ($status !== 'captured' || !preg_match('/^pay_[A-Za-z0-9]+$/', (string) ($payment['id'] ?? ''))) {
                    return Response::json(['ok' => true, 'ignored' => 'not captured']);
                }
                $res = OnlinePayments::record((int) $attempt['id'], (string) $payment['id'], (int) ($payment['amount'] ?? -1), (string) ($payment['currency'] ?? ''),
                    ['source' => 'webhook', 'event' => $type, 'payment_id' => $payment['id'], 'amount' => $payment['amount'] ?? null, 'currency' => $payment['currency'] ?? null, 'method' => $payment['method'] ?? null]);
                return Response::json(['ok' => true, 'recorded' => $res['recorded'], 'duplicate' => $res['duplicate']]);
            }
            if ($type === 'payment.failed') {
                OnlinePayments::markAttempt((int) $attempt['id'], 'failed', ['event' => $type, 'payment_id' => $payment['id'] ?? null, 'reason' => $payment['error_description'] ?? null]);
            }
            return Response::json(['ok' => true]);
        });
    }

    public function stripe(Request $request, int|string $key): Response
    {
        [$row, $error] = $this->boot($request, 'stripe', (string) $key);
        if ($error) {
            return $error;
        }
        $raw = $request->body();
        if (!OnlinePayments::verifyStripeWebhook($raw, $request->header('Stripe-Signature'), (string) $row['config']['webhook_secret'])) {
            Logger::info('Stripe webhook signature rejected', ['organization_id' => $row['organization_id']]);
            return Response::text('Invalid signature', 400);
        }
        $event = json_decode($raw, true);
        if (!is_array($event)) {
            return Response::text('Invalid payload', 400);
        }
        return Tenant::run((int) $row['organization_id'], function () use ($row, $event) {
            $this->touch($row);
            $type = (string) ($event['type'] ?? '');
            $session = $event['data']['object'] ?? null;
            if (!is_array($session) || ($session['object'] ?? '') !== 'checkout.session') {
                return Response::json(['ok' => true, 'ignored' => 'not a checkout session']);
            }
            $attempt = OnlinePayments::attempt('stripe', (string) ($session['id'] ?? ''));
            if (!$attempt) {
                return Response::json(['ok' => true, 'ignored' => 'unknown session']);
            }
            if (in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)) {
                if (($session['payment_status'] ?? '') !== 'paid') {
                    return Response::json(['ok' => true, 'ignored' => 'not paid yet']);
                }
                $ref = PublicPaymentController::stripePaymentRef($session);
                $res = OnlinePayments::record((int) $attempt['id'], $ref, (int) ($session['amount_total'] ?? -1), (string) ($session['currency'] ?? ''),
                    ['source' => 'webhook', 'event' => $type, 'event_id' => $event['id'] ?? null, 'payment_intent' => $ref, 'amount_total' => $session['amount_total'] ?? null]);
                return Response::json(['ok' => true, 'recorded' => $res['recorded'], 'duplicate' => $res['duplicate']]);
            }
            if ($type === 'checkout.session.expired') {
                OnlinePayments::markAttempt((int) $attempt['id'], 'expired', ['event' => $type, 'event_id' => $event['id'] ?? null]);
            } elseif ($type === 'checkout.session.async_payment_failed') {
                OnlinePayments::markAttempt((int) $attempt['id'], 'failed', ['event' => $type, 'event_id' => $event['id'] ?? null]);
            }
            return Response::json(['ok' => true]);
        });
    }
}
