<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Session wrapper. In web mode it binds to $_SESSION with hardened cookie settings;
 * in CLI / tests it uses an in-memory array.
 */
final class Session
{
    private static array $memory = [];
    private static bool $started = false;
    private static bool $web = false;

    public static function start(Request $request): void
    {
        if (self::$started) {
            return;
        }
        if (PHP_SAPI === 'cli') {
            self::$started = true;
            return;
        }
        $cfg = Config::get('app.session');
        $secure = $cfg['secure'] && $request->isSecure();
        session_name($cfg['name']);
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => self::cookiePath(),
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) $cfg['lifetime']);
        $dir = BASE_PATH . '/storage/sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
        session_start();
        self::$web = true;
        self::$started = true;

        // Idle timeout
        $now = time();
        if (isset($_SESSION['_last']) && $now - $_SESSION['_last'] > $cfg['lifetime']) {
            $_SESSION = [];
            session_regenerate_id(true);
        }
        $_SESSION['_last'] = $now;
    }

    private static function cookiePath(): string
    {
        $p = parse_url((string) Config::get('app.url'), PHP_URL_PATH);
        return $p ? rtrim($p, '/') . '/' : '/';
    }

    private static function &store(): array
    {
        if (self::$web) {
            return $_SESSION;
        }
        return self::$memory;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $s = &self::store();
        return $s[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        $s = &self::store();
        $s[$key] = $value;
    }

    public static function forget(string $key): void
    {
        $s = &self::store();
        unset($s[$key]);
    }

    public static function pull(string $key, mixed $default = null): mixed
    {
        $v = self::get($key, $default);
        self::forget($key);
        return $v;
    }

    public static function flash(string $key, mixed $value): void
    {
        $s = &self::store();
        $s['_flash'][$key] = $value;
    }

    /** Read a flash value set on the previous request. */
    public static function getFlash(string $key, mixed $default = null): mixed
    {
        $s = &self::store();
        return $s['_flash_old'][$key] ?? $default;
    }

    /** Called once per request: move this request's flashes to "old". */
    public static function ageFlash(): void
    {
        $s = &self::store();
        $s['_flash_old'] = $s['_flash'] ?? [];
        $s['_flash'] = [];
    }

    public static function regenerate(): void
    {
        if (self::$web) {
            session_regenerate_id(true);
        }
        self::forget('_csrf');
    }

    public static function destroy(): void
    {
        $s = &self::store();
        $s = [];
        if (self::$web) {
            session_regenerate_id(true);
        }
    }

    /** Test helper: reset in-memory session. */
    public static function reset(): void
    {
        self::$memory = [];
    }
}
