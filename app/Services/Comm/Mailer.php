<?php
declare(strict_types=1);

namespace App\Services\Comm;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\Logger;
use App\Core\Settings;
use App\Core\Tenant;
use App\Core\View;

/**
 * Email sending. Resolution order:
 *  1. organization's own SMTP integration (if active)
 *  2. platform SMTP configured by the super admin
 *  3. PHP mail() when the super admin selected the "mail" driver
 * Every attempt is written to message_logs (email history).
 */
final class Mailer
{
    /** Test hook: when set, messages are captured instead of sent. */
    public static ?array $fakeOutbox = null;

    /** @return array{ok: bool, error: ?string, log_id: int} */
    public static function send(string $to, string $subject, string $html, array $opts = []): array
    {
        $orgId = $opts['organization_id'] ?? (Tenant::has() ? Tenant::id() : null);
        $cfg = self::config($orgId);
        $logId = DB::insert('message_logs', [
            'organization_id' => $orgId, 'channel' => 'email', 'recipient' => mb_substr($to, 0, 190), 'subject' => mb_substr($subject, 0, 255),
            'body' => $html, 'status' => 'queued', 'related_type' => $opts['related_type'] ?? null, 'related_id' => $opts['related_id'] ?? null,
            'user_id' => $opts['user_id'] ?? null, 'created_at' => DB::now(),
        ]);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return self::finish($logId, false, 'Invalid recipient address.');
        }
        $wrapped = ($opts['raw'] ?? false) ? $html : View::partial('emails/layout', ['body' => $html, 'subject' => $subject, 'brand' => $cfg['from_name'] ?? platform_name()]);
        if (self::$fakeOutbox !== null) {
            self::$fakeOutbox[] = compact('to', 'subject', 'html') + ['from' => $cfg['from_email'] ?? null];
            return self::finish($logId, true, null, 'fake');
        }
        if (!$cfg) {
            return self::finish($logId, false, 'Email is not configured. Configure SMTP under Integrations (organization) or Platform Settings (super admin).');
        }
        try {
            if ($cfg['driver'] === 'mail') {
                $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: " . self::clean($cfg['from_name']) . ' <' . $cfg['from_email'] . ">\r\n";
                if (!mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $wrapped, $headers)) {
                    throw new \RuntimeException('PHP mail() returned false.');
                }
                $mid = null;
            } else {
                $client = new SmtpClient($cfg['host'], (int) $cfg['port'], $cfg['encryption'], $cfg['username'], $cfg['password'], 20, !empty($cfg['tenant']));
                $mid = $client->send($cfg['from_email'], $cfg['from_name'], $to, $subject, $wrapped, null, $opts['reply_to'] ?? null);
            }
            return self::finish($logId, true, null, $mid);
        } catch (\Throwable $e) {
            Logger::error('Mail failed: ' . $e->getMessage(), ['to' => $to], 'mail');
            return self::finish($logId, false, $e->getMessage());
        }
    }

    private static function finish(int $logId, bool $ok, ?string $error, ?string $mid = null): array
    {
        DB::update('message_logs', ['status' => $ok ? 'sent' : 'failed', 'error' => $error ? mb_substr($error, 0, 1000) : null, 'provider_message_id' => $mid], ['id' => $logId]);
        return ['ok' => $ok, 'error' => $error, 'log_id' => $logId];
    }

    private static function clean(string $s): string
    {
        return str_replace(["\r", "\n", '<', '>'], '', $s);
    }

    /** Resolve active mail configuration or null. */
    public static function config(?int $orgId): ?array
    {
        if ($orgId) {
            $row = DB::first("SELECT config FROM integrations WHERE organization_id = ? AND provider = 'smtp' AND is_active = 1", [$orgId]);
            if ($row) {
                $c = Crypto::decryptArray($row['config']);
                if (!empty($c['host'])) {
                    return ['tenant' => true] + $c + ['driver' => 'smtp', 'encryption' => 'tls', 'port' => 587, 'username' => '', 'password' => ''];
                }
            }
        }
        $driver = Settings::platform('mail.driver', 'none');
        if ($driver === 'smtp' && Settings::platform('mail.host')) {
            return [
                'driver' => 'smtp',
                'host' => Settings::platform('mail.host'),
                'port' => (int) Settings::platform('mail.port', 587),
                'encryption' => Settings::platform('mail.encryption', 'tls'),
                'username' => (string) Settings::platform('mail.username', ''),
                'password' => (string) Settings::platform('mail.password', ''),
                'from_email' => Settings::platform('mail.from_email'),
                'from_name' => Settings::platform('mail.from_name', platform_name()),
            ];
        }
        if ($driver === 'mail' && Settings::platform('mail.from_email')) {
            return ['driver' => 'mail', 'from_email' => Settings::platform('mail.from_email'), 'from_name' => Settings::platform('mail.from_name', platform_name())];
        }
        return null;
    }
}
