<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Core\DB;
use App\Core\Settings;

/** Removes customer-portal sign-in links that expired more than a day ago (runs at most hourly). */
final class PortalTokenCleanup
{
    public static function run(): array
    {
        $last = (int) Settings::platform('portal.cleanup_at', 0);
        if (time() - $last < 3600) {
            return ['skipped' => true];
        }
        Settings::setPlatform('portal.cleanup_at', (string) time());
        $n = DB::query('DELETE FROM portal_login_tokens WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)])->rowCount();
        return ['deleted' => $n];
    }
}
