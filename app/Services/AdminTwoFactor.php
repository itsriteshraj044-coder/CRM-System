<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Crypto;
use App\Core\DB;
use App\Core\Totp;

/**
 * Optional TOTP two-factor authentication for super admins.
 *  - secret stored encrypted with APP_KEY (Crypto, AES-256-GCM) in super_admins.totp_secret
 *  - each accepted 30-second step is remembered (totp_last_step): a code can never be replayed
 *  - 10 one-time recovery codes, stored as HMAC hashes (Crypto::hashToken), shown once
 */
final class AdminTwoFactor
{
    public const RECOVERY_CODES = 10;

    public static function enabled(array $admin): bool
    {
        return !empty($admin['totp_enabled_at']) && !empty($admin['totp_secret']);
    }

    /**
     * Turn 2FA on with a secret the admin has just proven (code accepted at $step).
     * @return string[] the plain recovery codes (to show once)
     */
    public static function enable(int $adminId, string $secret, int $step): array
    {
        $codes = Totp::recoveryCodes(self::RECOVERY_CODES);
        DB::query(
            'UPDATE super_admins SET totp_secret = ?, totp_enabled_at = ?, totp_last_step = ?, totp_recovery_codes = ?, updated_at = ? WHERE id = ?',
            [Crypto::encrypt($secret), DB::now(), $step, self::hashCodes($codes), DB::now(), $adminId]
        );
        return $codes;
    }

    public static function disable(int $adminId): void
    {
        DB::query(
            'UPDATE super_admins SET totp_secret = NULL, totp_enabled_at = NULL, totp_last_step = NULL, totp_recovery_codes = NULL, updated_at = ? WHERE id = ?',
            [DB::now(), $adminId]
        );
    }

    /**
     * Verify a 6-digit code or a recovery code for an admin with 2FA enabled.
     * @return string|null "totp" or "recovery" on success, null when the code is wrong or already used
     */
    public static function verify(array $admin, string $input): ?string
    {
        if (!self::enabled($admin)) {
            return null;
        }
        $input = trim($input);
        if (preg_match('/^\d{6}$/', preg_replace('/\s+/', '', $input))) {
            $secret = (string) Crypto::decrypt($admin['totp_secret']);
            $last = $admin['totp_last_step'] !== null ? (int) $admin['totp_last_step'] : null;
            $step = Totp::verify($secret, $input, $last);
            if ($step === null) {
                return null;
            }
            // Conditional update: two concurrent requests with the same code cannot both succeed.
            $won = DB::query(
                'UPDATE super_admins SET totp_last_step = ? WHERE id = ? AND (totp_last_step IS NULL OR totp_last_step < ?)',
                [$step, (int) $admin['id'], $step]
            )->rowCount();
            return $won === 1 ? 'totp' : null;
        }
        $code = Totp::normalizeRecovery($input);
        if (strlen($code) !== 10) {
            return null;
        }
        $hashes = json_decode((string) $admin['totp_recovery_codes'], true) ?: [];
        $hash = Crypto::hashToken($code);
        foreach ($hashes as $i => $h) {
            if (is_string($h) && hash_equals($h, $hash)) {
                unset($hashes[$i]);
                $won = DB::query(
                    'UPDATE super_admins SET totp_recovery_codes = ? WHERE id = ? AND totp_recovery_codes = ?',
                    [json_encode(array_values($hashes)), (int) $admin['id'], (string) $admin['totp_recovery_codes']]
                )->rowCount();
                return $won === 1 ? 'recovery' : null;
            }
        }
        return null;
    }

    public static function remainingRecoveryCodes(array $admin): int
    {
        return count(json_decode((string) ($admin['totp_recovery_codes'] ?? ''), true) ?: []);
    }

    private static function hashCodes(array $codes): string
    {
        return json_encode(array_map(fn ($c) => Crypto::hashToken(Totp::normalizeRecovery($c)), $codes));
    }
}
