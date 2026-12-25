<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\DB;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\OnlinePayments;
use App\Services\SalesDocs;

/**
 * "Pay now" on an invoice's public share page (/q/{token}/pay/...). No login: the long random share token identifies
 * the invoice and everything runs inside its organization (Tenant::run). Browser POSTs are CSRF-protected by the
 * "web" group. The amount is always the server-side balance; the client never sends an amount.
 */
final class PublicPaymentController extends Controller
{
    /** Same rules as the share page: unknown / deleted / void documents and unavailable organizations answer 404. */
    private function resolve(string $token): array
    {
        $doc = strlen($token) >= 32
            ? DB::first('SELECT * FROM sales_documents WHERE public_token = ? AND deleted_at IS NULL', [$token])
            : null;
        if (!$doc || !hash_equals((string) $doc['public_token'], $token) || $doc['status'] === 'void') {
            throw new HttpException(404, 'This document link is invalid or no longer available.');
        }
        $org = DB::first('SELECT id, status FROM organizations WHERE id = ? AND deleted_at IS NULL', [$doc['organization_id']]);
        if (!$org || in_array($org['status'], ['suspended', 'cancelled'], true) || !Modules::enabled('sales_docs', (int) $org['id'])) {
            throw new HttpException(404, 'This document link is invalid or no longer available.');
        }
        return $doc;
    }

    private function backPath(array $doc): string
    {
        return '/q/' . $doc['public_token'];
    }

    /** Start a Razorpay checkout: creates the Order server-side and returns what checkout.js needs. */
    public function razorpayOrder(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        return Tenant::run((int) $doc['organization_id'], function () use ($doc) {
            if (!isset(OnlinePayments::available($doc)['razorpay'])) {
                return Response::json(['ok' => false, 'message' => 'Online payment is not available for this invoice.'], 422);
            }
            try {
                $order = OnlinePayments::createRazorpayOrder($doc);
            } catch (\RuntimeException $e) {
                return Response::json(['ok' => false, 'message' => $e->getMessage()], 502);
            }
            $org = Tenant::org();
            $billTo = SalesDocs::billTo($doc);
            return Response::json([
                'ok' => true, 'key_id' => $order['key_id'], 'order_id' => $order['order_id'], 'amount' => $order['amount'],
                'currency' => $order['currency'], 'name' => (string) ($org['custom_crm_name'] ?: $org['name']),
                'description' => 'Invoice ' . $doc['number'],
                'prefill' => ['name' => $billTo['name'], 'email' => $billTo['email']],
            ]);
        });
    }

    /** Razorpay Checkout success handler: verify the signature with the key secret, then record the payment. */
    public function razorpayVerify(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        $orderId = $request->str('razorpay_order_id');
        $paymentId = $request->str('razorpay_payment_id');
        $signature = $request->str('razorpay_signature');
        return Tenant::run((int) $doc['organization_id'], function () use ($doc, $orderId, $paymentId, $signature) {
            $back = $this->backPath($doc);
            $gw = OnlinePayments::gateway('razorpay');
            $attempt = $orderId !== '' ? OnlinePayments::attempt('razorpay', $orderId, (int) $doc['id']) : null;
            if (!$gw || !$attempt || !preg_match('/^pay_[A-Za-z0-9]+$/', $paymentId)
                || !OnlinePayments::verifyRazorpayCheckout($orderId, $paymentId, $signature, (string) ($gw['config']['key_secret'] ?? ''))) {
                Logger::info('Razorpay checkout signature rejected', ['document_id' => $doc['id']]);
                return $this->redirect($back, 'We could not verify this payment. If money was taken, it will be confirmed automatically or we will contact you.', 'error');
            }
            $res = OnlinePayments::record((int) $attempt['id'], $paymentId,
                OnlinePayments::minor((float) $attempt['amount'], (string) $attempt['currency']), (string) $attempt['currency'],
                ['source' => 'checkout', 'razorpay_payment_id' => $paymentId]);
            if (!$res['recorded'] && !$res['duplicate']) {
                return $this->redirect($back, 'Your payment was received and is being reviewed. We will contact you shortly.', 'info');
            }
            return $this->redirect($back, 'Thank you! Your payment of ' . money($attempt['amount'], $attempt['currency']) . ' was received.');
        });
    }

    /** Start a Stripe Checkout Session and send the client to Stripe. */
    public function stripeCheckout(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        return Tenant::run((int) $doc['organization_id'], function () use ($doc) {
            $back = $this->backPath($doc);
            if (!isset(OnlinePayments::available($doc)['stripe'])) {
                return $this->redirect($back, 'Online payment is not available for this invoice.', 'error');
            }
            try {
                $session = OnlinePayments::createStripeSession($doc);
            } catch (\RuntimeException $e) {
                return $this->redirect($back, $e->getMessage(), 'error');
            }
            return Response::redirect($session['url'], 303);
        });
    }

    /**
     * Client is back from Stripe Checkout: look the session up at Stripe (never trust the query string) and record the
     * payment if it is paid. The webhook does the same, so whichever arrives first records it; the other is a no-op.
     */
    public function stripeReturn(Request $request, int|string $token): Response
    {
        $doc = $this->resolve((string) $token);
        $sessionId = $request->str('session_id');
        return Tenant::run((int) $doc['organization_id'], function () use ($doc, $sessionId) {
            $back = $this->backPath($doc);
            $attempt = preg_match('/^cs_[A-Za-z0-9_]+$/', $sessionId) ? OnlinePayments::attempt('stripe', $sessionId, (int) $doc['id']) : null;
            if (!$attempt) {
                return $this->redirect($back);
            }
            if ($attempt['status'] === 'paid') {
                return $this->redirect($back, 'Thank you! Your payment was received.');
            }
            $session = OnlinePayments::fetchStripeSession($sessionId);
            if (!$session || ($session['id'] ?? '') !== $sessionId || ($session['payment_status'] ?? '') !== 'paid') {
                return $this->redirect($back, 'Your payment is being processed. This page will show it as paid once it is confirmed.', 'info');
            }
            $res = OnlinePayments::record((int) $attempt['id'], self::stripePaymentRef($session), (int) ($session['amount_total'] ?? -1), (string) ($session['currency'] ?? ''),
                ['source' => 'return', 'session' => $sessionId, 'payment_intent' => self::stripePaymentRef($session)]);
            if (!$res['recorded'] && !$res['duplicate']) {
                return $this->redirect($back, 'Your payment was received and is being reviewed. We will contact you shortly.', 'info');
            }
            return $this->redirect($back, 'Thank you! Your payment of ' . money($attempt['amount'], $attempt['currency']) . ' was received.');
        });
    }

    /** The payment intent id of a session (a string, or an expanded object), falling back to the session id. */
    public static function stripePaymentRef(array $session): string
    {
        $pi = $session['payment_intent'] ?? null;
        if (is_array($pi)) {
            $pi = $pi['id'] ?? null;
        }
        return is_string($pi) && $pi !== '' ? $pi : (string) ($session['id'] ?? '');
    }
}
