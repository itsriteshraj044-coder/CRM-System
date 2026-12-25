<?php
declare(strict_types=1);

namespace App\Controllers\Webhook;

use App\Controllers\Controller;
use App\Core\Logger;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\Comm\Channels;
use App\Services\Inbox;

/**
 * Inbound SMS from Twilio into the Unified Inbox: POST /webhooks/sms/twilio/{key} (no session, no CSRF).
 * {key} is the organization's unguessable SMS webhook key (shown to admins on the Inbox page); it selects the
 * organization whose Twilio Auth Token (SMS integration) verifies X-Twilio-Signature. Fails closed without a token.
 * Replies with empty TwiML so Twilio sends nothing back (opt-out keywords are recorded, never auto-answered here).
 */
final class SmsWebhookController extends Controller
{
    private const EMPTY_TWIML = '<?xml version="1.0" encoding="UTF-8"?><Response/>';

    public function twilio(Request $request, int|string $key): Response
    {
        if (!RateLimiter::attempt('sms-webhook:' . $request->ip(), 600, 60)) {
            return Response::text('Too many requests', 429);
        }
        if (strlen($request->body()) > 65536) {
            return Response::text('Payload too large', 413);
        }
        $orgId = Inbox::orgForSmsKey((string) $key);
        if (!$orgId) {
            return Response::text('Not found', 404);
        }
        try {
            return Tenant::run($orgId, function () use ($request, $orgId) {
                $int = Channels::integration('sms');
                $cfg = $int['config'] ?? [];
                $token = (string) ($cfg['auth_token'] ?? '');
                if ($token === '') {
                    return Response::text('SMS integration has no Twilio Auth Token', 403);
                }
                $params = $request->post;
                $expected = Inbox::twilioSignature($request->fullUrl(), $params, $token);
                $given = (string) $request->header('X-Twilio-Signature');
                if ($given === '' || !hash_equals($expected, $given)) {
                    Logger::info('Twilio SMS webhook signature rejected', ['organization_id' => $orgId]);
                    return Response::text('Invalid signature', 403);
                }
                if (!empty($cfg['account_sid']) && isset($params['AccountSid']) && !hash_equals((string) $cfg['account_sid'], (string) $params['AccountSid'])) {
                    return Response::text('Account mismatch', 403);
                }
                if (Inbox::orgAcceptsSms($orgId)) {
                    $body = is_scalar($params['Body'] ?? null) ? (string) $params['Body'] : '';
                    $media = (int) ($params['NumMedia'] ?? 0);
                    if ($media > 0) {
                        $body = trim($body . ' [' . $media . ' attachment' . ($media === 1 ? '' : 's') . ']');
                    }
                    Inbox::receiveSms((string) ($params['From'] ?? ''), $body, (string) ($params['MessageSid'] ?? $params['SmsSid'] ?? ''));
                }
                return new Response(self::EMPTY_TWIML, 200, ['Content-Type' => 'text/xml; charset=UTF-8']);
            });
        } catch (\Throwable $e) {
            Logger::exception($e);
            return Response::text('Temporary error', 500); // Twilio retries / logs the failure
        }
    }
}
