<?php
declare(strict_types=1);

namespace App\Core;

final class Csrf
{
    public static function token(): string
    {
        $t = Session::get('_csrf');
        if (!$t) {
            $t = bin2hex(random_bytes(32));
            Session::put('_csrf', $t);
        }
        return $t;
    }

    public static function verify(Request $request): bool
    {
        $sent = $request->post['_token'] ?? $request->header('X-CSRF-Token') ?? '';
        $token = Session::get('_csrf');
        return is_string($sent) && $token && hash_equals($token, $sent);
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_token" value="' . self::token() . '">';
    }
}
