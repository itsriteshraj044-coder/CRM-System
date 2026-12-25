<?php
declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\Crypto;
use App\Core\Csrf;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\View;

/**
 * Route middleware. Names used in routes:
 *   web            CSRF protection for state-changing requests
 *   auth           organization user session + tenant context + org status checks
 *   guest          only for signed-out users
 *   admin          super admin session
 *   admin.guest    only for signed-out super admins
 *   perm:a.b       RBAC permission (use "perm:a.b|c.d" for any-of)
 *   module:key     feature module must be enabled for the organization
 *   api            API-key (Bearer) authentication for /api/v1
 *   throttle:n,s   rate limit n requests per s seconds per IP+route
 */
final class Middleware
{
    /** Failed API-key authentications allowed per IP per minute. */
    public const API_BAD_KEY_MAX = 30;

    public static function run(string $name, Request $request, \Closure $next): Response
    {
        [$key, $arg] = array_pad(explode(':', $name, 2), 2, null);
        return match ($key) {
            'web' => self::web($request, $next),
            'auth' => self::auth($request, $next),
            'guest' => Auth::check() ? Response::redirect('/dashboard') : $next($request),
            'admin' => self::admin($request, $next),
            'admin.guest' => Auth::admin() ? Response::redirect('/admin') : $next($request),
            'perm' => self::perm((string) $arg, $request, $next),
            'module' => self::module((string) $arg, $request, $next),
            'api' => self::api($request, $next),
            'throttle' => self::throttle((string) $arg, $request, $next),
            default => throw new \LogicException("Unknown middleware $name"),
        };
    }

    private static function web(Request $request, \Closure $next): Response
    {
        if (!in_array($request->method, ['GET', 'HEAD', 'OPTIONS'], true) && !Csrf::verify($request)) {
            throw new HttpException(419, 'Your session has expired. Please refresh and try again.');
        }
        return $next($request);
    }

    private static function auth(Request $request, \Closure $next): Response
    {
        $user = Auth::user();
        if (!$user) {
            if ($request->wantsJson()) {
                throw new HttpException(401, 'Unauthenticated.');
            }
            \App\Core\Session::put('intended', $request->path);
            return Response::redirect('/login');
        }
        Tenant::set((int) $user['organization_id']);
        $org = Tenant::org();
        if (!$org) {
            Auth::logout();
            return Response::redirect('/login');
        }
        if (in_array($org['status'], ['suspended', 'cancelled'], true) && !Auth::impersonating()) {
            $allowed = ['/logout', '/billing', '/account-suspended'];
            if (!in_array($request->path, $allowed, true) && !str_starts_with($request->path, '/billing/invoices/') && $request->path !== '/billing/request') {
                return Response::redirect('/account-suspended');
            }
        }
        View::share('currentUser', $user);
        View::share('currentOrg', $org);
        return $next($request);
    }

    private static function admin(Request $request, \Closure $next): Response
    {
        $admin = Auth::admin();
        if (!$admin) {
            if ($request->wantsJson()) {
                throw new HttpException(401, 'Unauthenticated.');
            }
            return Response::redirect('/admin/login');
        }
        Tenant::set(null);
        View::share('currentAdmin', $admin);
        return $next($request);
    }

    private static function perm(string $perms, Request $request, \Closure $next): Response
    {
        foreach (explode('|', $perms) as $p) {
            if (Auth::can($p)) {
                return $next($request);
            }
        }
        throw new HttpException(403, 'You do not have permission to access this page.');
    }

    private static function module(string $module, Request $request, \Closure $next): Response
    {
        if (!Modules::enabled($module)) {
            throw new HttpException(403, 'This module is not enabled for your organization. Contact your administrator to upgrade your plan.');
        }
        return $next($request);
    }

    private static function api(Request $request, \Closure $next): Response
    {
        $token = $request->bearerToken();
        if (!$token) {
            throw new HttpException(401, 'Missing API key. Send "Authorization: Bearer <key>".');
        }
        // Key guessing: at most API_BAD_KEY_MAX failed authentications per minute per IP (any keys).
        $badKey = 'api-bad-key:' . $request->ip();
        if (RateLimiter::tooMany($badKey, self::API_BAD_KEY_MAX)) {
            throw new HttpException(429, 'Too many invalid API keys from this address. Try again in a minute.', ['Retry-After' => (string) max(1, RateLimiter::availableIn($badKey))]);
        }
        if (!RateLimiter::attempt('api:' . substr(hash('sha256', $token), 0, 16), 120, 60)) {
            throw new HttpException(429, 'Rate limit exceeded (120 requests/minute).', ['Retry-After' => '60']);
        }
        $key = DB::first(
            'SELECT k.*, u.status AS user_status FROM api_keys k JOIN users u ON u.id = k.user_id AND u.deleted_at IS NULL
             WHERE k.key_hash = ? AND k.revoked_at IS NULL AND (k.expires_at IS NULL OR k.expires_at > UTC_TIMESTAMP())',
            [Crypto::hashToken($token)]
        );
        if (!$key || $key['user_status'] !== 'active') {
            RateLimiter::attempt($badKey, self::API_BAD_KEY_MAX, 60);
            throw new HttpException(401, 'Invalid or revoked API key.');
        }
        $user = DB::first('SELECT * FROM users WHERE id = ?', [$key['user_id']]);
        Tenant::set((int) $key['organization_id']);
        $org = Tenant::org();
        if (!$org || !in_array($org['status'], ['active', 'trial'], true)) {
            throw new HttpException(403, 'Organization is not active.');
        }
        if (!Modules::enabled('api')) {
            throw new HttpException(403, 'The REST API module is not enabled for this organization.');
        }
        Auth::setApiUser($user, \App\Models\ApiKey::scopesOf($key));
        DB::update('api_keys', ['last_used_at' => DB::now()], ['id' => $key['id']]);
        return $next($request);
    }

    private static function throttle(string $arg, Request $request, \Closure $next): Response
    {
        [$max, $seconds] = array_map('intval', array_pad(explode(',', $arg), 2, 60));
        $key = 'throttle:' . $request->ip() . ':' . $request->path;
        if (!RateLimiter::attempt($key, $max ?: 60, $seconds ?: 60)) {
            throw new HttpException(429, 'Too many requests. Please slow down.', ['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }
        return $next($request);
    }
}
