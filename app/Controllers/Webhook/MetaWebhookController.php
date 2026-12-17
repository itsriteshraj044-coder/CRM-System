<?php
declare(strict_types=1);

namespace App\Controllers\Webhook;

use App\Controllers\Controller;
use App\Core\Deferred;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\Services\Meta\WebhookProcessor;

/**
 * Public Meta webhook endpoint: https://<your-domain>/webhooks/meta
 *  GET  – subscription verification (hub.mode / hub.verify_token / hub.challenge)
 *  POST – leadgen notifications, authenticated with X-Hub-Signature-256 (HMAC-SHA256 of the raw body using the App Secret)
 */
final class MetaWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        // PHP converts dots in query keys to underscores: hub.mode → hub_mode
        $q = $request->query;
        $mode = (string) ($q['hub_mode'] ?? $q['hub.mode'] ?? '');
        $token = (string) ($q['hub_verify_token'] ?? $q['hub.verify_token'] ?? '');
        $challenge = (string) ($q['hub_challenge'] ?? $q['hub.challenge'] ?? '');
        $expected = (string) Settings::platform('meta.webhook_verify_token', '');
        if ($mode === 'subscribe' && $expected !== '' && hash_equals($expected, $token)) {
            Settings::setPlatform('meta.webhook_verified_at', gmdate('Y-m-d H:i:s'));
            return Response::text(preg_replace('/[^A-Za-z0-9_-]/', '', $challenge));
        }
        return Response::text('Verification failed', 403);
    }

    public function receive(Request $request): Response
    {
        if (!RateLimiter::attempt('meta-webhook:' . $request->ip(), 3000, 60)) {
            return Response::text('Too many requests', 429);
        }
        $raw = $request->body();
        if (strlen($raw) > 1048576) {
            return Response::text('Payload too large', 413);
        }
        $valid = WebhookProcessor::verifySignature($raw, $request->header('X-Hub-Signature-256'));
        $ids = WebhookProcessor::store($raw, $valid);
        if (!$valid) {
            return Response::text('Invalid signature', 403);
        }
        Settings::setPlatform('meta.last_webhook_at', gmdate('Y-m-d H:i:s'));
        // Respond to Meta immediately; fetch + create leads after the response is flushed.
        foreach ($ids as $id) {
            Deferred::add(fn () => WebhookProcessor::process($id));
        }
        return Response::text('EVENT_RECEIVED');
    }
}
