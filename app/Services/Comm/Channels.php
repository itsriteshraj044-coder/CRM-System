<?php
declare(strict_types=1);

namespace App\Services\Comm;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\Http;
use App\Core\Settings;
use App\Core\Tenant;

/**
 * Outbound WhatsApp (Meta WhatsApp Business Cloud API) and SMS (Twilio or any HTTP gateway).
 * Credentials are per organization (integrations table, encrypted). Nothing is sent unless the
 * organization configured and activated the integration. Every attempt is logged in message_logs.
 */
final class Channels
{
    public static function integration(string $provider): ?array
    {
        $row = DB::first('SELECT * FROM integrations WHERE organization_id = ? AND provider = ?', [Tenant::id(), $provider]);
        if (!$row) {
            return null;
        }
        $row['config'] = Crypto::decryptArray($row['config']);
        return $row;
    }

    public static function isActive(string $provider): bool
    {
        $i = self::integration($provider);
        return $i && (int) $i['is_active'] === 1;
    }

    /**
     * Send WhatsApp. $message: ['text' => '...'] for session messages, or
     * ['template' => 'name', 'language' => 'en_US', 'params' => ['a','b']] for approved templates.
     * @return array{ok:bool, error:?string, log_id:int}
     */
    public static function whatsapp(string $to, array $message, array $ctx = []): array
    {
        $to = preg_replace('/\D+/', '', $to);
        $logId = self::log('whatsapp', $to, $message['text'] ?? ('Template: ' . ($message['template'] ?? '')), $ctx);
        $int = self::integration('whatsapp');
        if (!$int || !$int['is_active']) {
            return self::finish($logId, false, 'WhatsApp is not connected. Configure it under Integrations → WhatsApp Business.');
        }
        $c = $int['config'];
        if (empty($c['phone_number_id']) || empty($c['access_token'])) {
            return self::finish($logId, false, 'WhatsApp phone number ID / access token missing.');
        }
        if (strlen($to) < 8) {
            return self::finish($logId, false, 'Recipient phone number must include the country code.');
        }
        $payload = ['messaging_product' => 'whatsapp', 'to' => $to];
        if (!empty($message['template'])) {
            $tpl = ['name' => $message['template'], 'language' => ['code' => $message['language'] ?? 'en_US']];
            if (!empty($message['params'])) {
                $tpl['components'] = [['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => (string) $p], $message['params'])]];
            }
            $payload += ['type' => 'template', 'template' => $tpl];
        } else {
            $payload += ['type' => 'text', 'text' => ['preview_url' => false, 'body' => mb_substr((string) ($message['text'] ?? ''), 0, 4096)]];
        }
        $version = Settings::platform('meta.graph_version', 'v24.0');
        $res = Http::post("https://graph.facebook.com/$version/{$c['phone_number_id']}/messages", [
            'json' => $payload, 'headers' => ['Authorization: Bearer ' . $c['access_token']],
        ]);
        if ($res['status'] >= 200 && $res['status'] < 300 && !empty($res['json']['messages'][0]['id'])) {
            return self::finish($logId, true, null, $res['json']['messages'][0]['id']);
        }
        return self::finish($logId, false, $res['json']['error']['message'] ?? ($res['error'] ?: 'WhatsApp API HTTP ' . $res['status']));
    }

    /** @return array{ok:bool, error:?string, log_id:int} */
    public static function sms(string $to, string $text, array $ctx = []): array
    {
        $logId = self::log('sms', $to, $text, $ctx);
        $int = self::integration('sms');
        if (!$int || !$int['is_active']) {
            return self::finish($logId, false, 'SMS is not connected. Configure it under Integrations → SMS Gateway.');
        }
        $c = $int['config'];
        $driver = $c['driver'] ?? 'http';
        if ($driver === 'twilio') {
            if (empty($c['account_sid']) || empty($c['auth_token']) || empty($c['from'])) {
                return self::finish($logId, false, 'Twilio Account SID, Auth Token and From number are required.');
            }
            $res = Http::post('https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($c['account_sid']) . '/Messages.json', [
                'form' => ['To' => self::e164($to), 'From' => $c['from'], 'Body' => $text], 'basic' => [$c['account_sid'], $c['auth_token']],
            ]);
            if ($res['status'] >= 200 && $res['status'] < 300) {
                return self::finish($logId, true, null, $res['json']['sid'] ?? null);
            }
            return self::finish($logId, false, $res['json']['message'] ?? ($res['error'] ?: 'Twilio HTTP ' . $res['status']));
        }
        // Generic HTTP gateway: URL + method + params with {to} {message} {sender} placeholders
        if (empty($c['url'])) {
            return self::finish($logId, false, 'SMS gateway URL is not configured.');
        }
        $vars = ['{to}' => $to, '{message}' => $text, '{sender}' => (string) ($c['sender'] ?? ''), '{api_key}' => (string) ($c['api_key'] ?? '')];
        // Body params are encoded by http_build_query/json; the URL needs percent-encoding and headers must not break lines.
        $replace = fn (string $s) => strtr($s, $vars);
        $replaceUrl = fn (string $s) => strtr($s, array_map('rawurlencode', $vars));
        $replaceHeader = fn (string $s) => strtr($s, array_map(fn ($v) => str_replace(["", "
"], ' ', $v), $vars));
        $params = [];
        foreach (preg_split('/\r?\n/', (string) ($c['params'] ?? '')) as $line) {
            if (str_contains($line, '=')) {
                [$k, $v] = explode('=', $line, 2);
                $params[trim($k)] = $replace(trim($v));
            }
        }
        $headers = [];
        foreach (preg_split('/\r?\n/', (string) ($c['headers'] ?? '')) as $line) {
            if (str_contains($line, ':')) {
                $headers[] = $replaceHeader(trim($line));
            }
        }
        $method = strtoupper($c['method'] ?? 'POST');
        $url = $replaceUrl($c['url']);
        try {
            $res = $method === 'GET'
                ? Http::get($url, $params, ['headers' => $headers, 'public_only' => true])
                : Http::post($url, (($c['format'] ?? 'form') === 'json' ? ['json' => $params] : ['form' => $params]) + ['headers' => $headers, 'public_only' => true]);
        } catch (\RuntimeException $e) {
            return self::finish($logId, false, 'Gateway URL rejected: ' . $e->getMessage());
        }
        $ok = $res['status'] >= 200 && $res['status'] < 300 && (empty($c['success_contains']) || str_contains($res['body'], (string) $c['success_contains']));
        return self::finish($logId, $ok, $ok ? null : ('Gateway HTTP ' . $res['status'] . ': ' . mb_substr($res['error'] ?: $res['body'], 0, 300)));
    }

    /** Twilio expects E.164 (+countrycode...). Strip formatting; numbers that already carry a country code get a '+'. */
    public static function e164(string $to): string
    {
        $n = \App\Services\LeadService::normalizePhone($to) ?? $to;
        if (!str_starts_with($n, '+') && strlen($n) >= 11) {
            $n = '+' . ltrim($n, '0');
        }
        return $n;
    }

    private static function log(string $channel, string $to, string $body, array $ctx): int
    {
        return DB::insert('message_logs', [
            'organization_id' => Tenant::id(), 'channel' => $channel, 'recipient' => mb_substr($to, 0, 190), 'body' => $body,
            'status' => 'queued', 'related_type' => $ctx['related_type'] ?? null, 'related_id' => $ctx['related_id'] ?? null,
            'user_id' => $ctx['user_id'] ?? \App\Core\Auth::id(), 'created_at' => DB::now(),
        ]);
    }

    private static function finish(int $logId, bool $ok, ?string $error, ?string $mid = null): array
    {
        DB::update('message_logs', ['status' => $ok ? 'sent' : 'failed', 'error' => $error ? mb_substr($error, 0, 1000) : null, 'provider_message_id' => $mid], ['id' => $logId]);
        return ['ok' => $ok, 'error' => $error, 'log_id' => $logId];
    }
}
