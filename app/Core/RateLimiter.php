<?php
declare(strict_types=1);

namespace App\Core;

/** Fixed-window rate limiter stored in the rate_limits table (works on shared hosting, no Redis). */
final class RateLimiter
{
    /** Returns true when the action is allowed (and records the hit). */
    public static function attempt(string $key, int $maxAttempts, int $decaySeconds): bool
    {
        $key = substr(hash('sha256', $key), 0, 64);
        $now = time();
        $row = DB::first('SELECT hits, reset_at FROM rate_limits WHERE `key` = ?', [$key]);
        if (!$row || (int) $row['reset_at'] <= $now) {
            DB::upsert('rate_limits', ['key' => $key, 'hits' => 1, 'reset_at' => $now + $decaySeconds], ['hits', 'reset_at']);
            return true;
        }
        if ((int) $row['hits'] >= $maxAttempts) {
            return false;
        }
        DB::query('UPDATE rate_limits SET hits = hits + 1 WHERE `key` = ?', [$key]);
        return true;
    }

    public static function tooMany(string $key, int $maxAttempts): bool
    {
        $row = DB::first('SELECT hits, reset_at FROM rate_limits WHERE `key` = ?', [substr(hash('sha256', $key), 0, 64)]);
        return $row && (int) $row['reset_at'] > time() && (int) $row['hits'] >= $maxAttempts;
    }

    public static function clear(string $key): void
    {
        DB::delete('rate_limits', ['key' => substr(hash('sha256', $key), 0, 64)]);
    }

    public static function availableIn(string $key): int
    {
        $row = DB::first('SELECT reset_at FROM rate_limits WHERE `key` = ?', [substr(hash('sha256', $key), 0, 64)]);
        return $row ? max(0, (int) $row['reset_at'] - time()) : 0;
    }
}
