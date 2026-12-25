<?php
declare(strict_types=1);

namespace App\Controllers\Webhook;

use App\Controllers\Controller;
use App\Core\Logger;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Services\Inbox;
use App\Services\Meta\WebhookProcessor;

/**
 * Public WhatsApp Cloud API webhook: https://<your-domain>/webhooks/whatsapp (object "whatsapp_business_account",
 * field "messages"). One endpoint for the whole platform: the organization is resolved from metadata.phone_number_id.
 *  GET  – subscription verification. The verify token is platform-wide: platform setting "inbox.whatsapp_verify_token"
 *         when set, otherwise the Meta webhook verify token shown under Super admin → Meta.
 *  POST – authenticated with X-Hub-Signature-256 (HMAC-SHA256 of the raw body with the Meta App Secret); fails closed.
 */
final class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        // PHP converts dots in query keys to underscores: hub.mode → hub_mode
        $q = $request->query;
        $mode = (string) ($q['hub_mode'] ?? $q['hub.mode'] ?? '');
        $token = (string) ($q['hub_verify_token'] ?? $q['hub.verify_token'] ?? '');
        $challenge = (string) ($q['hub_challenge'] ?? $q['hub.challenge'] ?? '');
        $expected = (string) (Settings::platform('inbox.whatsapp_verify_token') ?: Settings::platform('meta.webhook_verify_token', ''));
        if ($mode === 'subscribe' && $expected !== '' && $token !== '' && hash_equals($expected, $token)) {
            Settings::setPlatform('inbox.whatsapp_verified_at', gmdate('Y-m-d H:i:s'));
            return Response::text(preg_replace('/[^A-Za-z0-9_-]/', '', $challenge));
        }
        return Response::text('Verification failed', 403);
    }

    public function receive(Request $request): Response
    {
        if (!RateLimiter::attempt('whatsapp-webhook:' . $request->ip(), 3000, 60)) {
            return Response::text('Too many requests', 429);
        }
        $raw = $request->body();
        if (strlen($raw) > 1048576) {
            return Response::text('Payload too large', 413);
        }
        // Same check as the Meta lead webhook: hash_equals over the raw body, false when no App Secret is configured.
        if (!WebhookProcessor::verifySignature($raw, $request->header('X-Hub-Signature-256'))) {
            return Response::text('Invalid signature', 403);
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            return Response::text('EVENT_RECEIVED'); // signed but malformed: nothing to retry
        }
        try {
            // A handful of indexed queries per message: done inline so a database failure yields a 500 and Meta retries.
            Inbox::receiveWhatsApp($payload);
        } catch (\Throwable $e) {
            Logger::exception($e, 'meta');
            return Response::text('Temporary error', 500);
        }
        Settings::setPlatform('inbox.whatsapp_last_webhook_at', gmdate('Y-m-d H:i:s'));
        return Response::text('EVENT_RECEIVED');
    }
}
