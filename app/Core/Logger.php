<?php
declare(strict_types=1);

namespace App\Core;

final class Logger
{
    public static function log(string $level, string $message, array $context = [], string $channel = 'app'): void
    {
        $dir = BASE_PATH . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        // Never write secrets to logs.
        array_walk_recursive($context, function (&$v, $k) {
            if (is_string($k) && preg_match('/token|secret|password|authorization/i', $k)) {
                $v = '[redacted]';
            }
        });
        $line = sprintf("[%s] %s.%s: %s %s\n", gmdate('Y-m-d H:i:s'), $channel, strtoupper($level), $message, $context ? json_encode($context, JSON_UNESCAPED_SLASHES) : '');
        @file_put_contents($dir . '/' . $channel . '-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
    }

    public static function error(string $message, array $context = [], string $channel = 'app'): void
    {
        self::log('error', $message, $context, $channel);
    }

    public static function info(string $message, array $context = [], string $channel = 'app'): void
    {
        self::log('info', $message, $context, $channel);
    }

    public static function exception(\Throwable $e, string $channel = 'app'): void
    {
        self::error(get_class($e) . ': ' . $e->getMessage(), ['file' => $e->getFile() . ':' . $e->getLine()], $channel);
    }
}
