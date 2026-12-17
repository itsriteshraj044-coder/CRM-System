<?php
declare(strict_types=1);

namespace App\Core;

/** Callbacks executed after the response has been flushed to the client. */
final class Deferred
{
    private static array $callbacks = [];

    public static function add(callable $fn): void
    {
        self::$callbacks[] = $fn;
    }

    public static function run(): void
    {
        ignore_user_abort(true);
        @set_time_limit(120);
        while ($fn = array_shift(self::$callbacks)) {
            try {
                $fn();
            } catch (\Throwable $e) {
                Logger::exception($e);
            }
        }
    }
}
