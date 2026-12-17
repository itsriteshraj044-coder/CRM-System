<?php
declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Services\Audit;
use App\Services\Comm\Mailer;

/** Organization user authentication: login (optionally branded per org), logout, password reset. */
final class LoginController extends Controller
{
    protected string $layout = 'layouts/auth';

    public function showLogin(Request $request, ?string $slug = null): Response
    {
        $brand = null;
        if ($slug) {
            $org = DB::first('SELECT name, logo_path, primary_color, custom_crm_name FROM organizations WHERE slug = ? AND deleted_at IS NULL', [$slug]);
            if ($org) {
                $brand = ['name' => $org['custom_crm_name'] ?: $org['name'], 'logo' => $org['logo_path'], 'color' => $org['primary_color']];
            }
        }
        return $this->view('auth/login', ['title' => 'Sign in', 'brand' => $brand ?? ['name' => platform_name(), 'logo' => \App\Core\Settings::platform('branding.logo'), 'color' => null]]);
    }

    public function login(Request $request): Response
    {
        $data = Validator::validate($request->all(), ['email' => 'required|email|max:190', 'password' => 'required|max:200']);
        $key = 'login:' . $data['email'] . '|' . $request->ip();
        if (RateLimiter::tooMany($key, 5)) {
            $mins = (int) ceil(RateLimiter::availableIn($key) / 60);
            return $this->back($request, "Too many failed attempts. Try again in $mins minute(s).", 'error', '/login');
        }
        $user = DB::first('SELECT * FROM users WHERE email = ? AND deleted_at IS NULL', [$data['email']]);
        if (!$user || !password_verify($data['password'], $user['password'])) {
            RateLimiter::attempt($key, 5, 900);
            Session::flash('_old', ['email' => $data['email']]);
            return $this->back($request, 'These credentials do not match our records.', 'error', '/login');
        }
        if ($user['status'] !== 'active') {
            return $this->back($request, 'Your account has been deactivated. Contact your administrator.', 'error', '/login');
        }
        $org = DB::first('SELECT status, deleted_at FROM organizations WHERE id = ?', [$user['organization_id']]);
        if (!$org || $org['deleted_at']) {
            return $this->back($request, 'This organization no longer exists.', 'error', '/login');
        }
        RateLimiter::clear($key);
        if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
            DB::update('users', ['password' => password_hash($data['password'], PASSWORD_DEFAULT)], ['id' => $user['id']]);
        }
        Auth::login($user);
        \App\Core\Tenant::set((int) $user['organization_id']);
        Audit::log('auth.login', 'user', (int) $user['id'], 'Signed in');
        $intended = Session::pull('intended', '/dashboard');
        return Response::redirect(is_string($intended) && str_starts_with($intended, '/') && !str_starts_with($intended, '//') ? $intended : '/dashboard');
    }

    public function logout(Request $request): Response
    {
        if (Auth::check()) {
            \App\Core\Tenant::set((int) Auth::user()['organization_id']);
            Audit::log('auth.logout', 'user', Auth::id(), 'Signed out');
        }
        Auth::logout();
        Session::forget('impersonator_admin_id');
        Session::regenerate();
        return Response::redirect('/login');
    }

    public function showForgot(Request $request): Response
    {
        return $this->view('auth/forgot', ['title' => 'Reset password', 'action' => '/forgot-password']);
    }

    public function sendReset(Request $request): Response
    {
        $data = Validator::validate($request->all(), ['email' => 'required|email']);
        if (!RateLimiter::attempt('reset:' . $request->ip(), 5, 900)) {
            return $this->back($request, 'Too many reset requests. Please wait 15 minutes.', 'error');
        }
        $user = DB::first('SELECT id, name, email, organization_id FROM users WHERE email = ? AND deleted_at IS NULL AND status = ?', [$data['email'], 'active']);
        if ($user) {
            self::issueReset('user', $user['email'], $user['name'], '/reset-password', (int) $user['organization_id']);
        }
        // Same message either way to prevent account enumeration.
        return $this->back($request, 'If that email exists, a password reset link has been sent.', 'success', '/login');
    }

    public static function issueReset(string $guard, string $email, string $name, string $path, ?int $orgId = null): void
    {
        $token = Crypto::randomToken(32);
        DB::delete('password_resets', ['guard' => $guard, 'email' => $email]);
        DB::insert('password_resets', [
            'guard' => $guard, 'email' => $email, 'token_hash' => hash('sha256', $token),
            'expires_at' => gmdate('Y-m-d H:i:s', time() + 3600), 'created_at' => DB::now(),
        ]);
        $link = url($path, ['token' => $token, 'email' => $email]);
        Mailer::send($email, 'Reset your password', '<p>Hi ' . e($name) . ',</p><p>We received a request to reset your password. This link expires in 60 minutes.</p>'
            . '<p><a href="' . e($link) . '" style="display:inline-block;padding:10px 18px;background:#4f46e5;color:#fff;border-radius:8px;text-decoration:none">Reset password</a></p>'
            . '<p style="color:#64748b">If you did not request this, you can ignore this email.</p>', ['organization_id' => $orgId]);
    }

    public function showReset(Request $request): Response
    {
        return $this->view('auth/reset', ['title' => 'Choose a new password', 'token' => $request->str('token'), 'email' => $request->str('email'), 'action' => '/reset-password']);
    }

    public function reset(Request $request): Response
    {
        $data = Validator::validate($request->all(), ['email' => 'required|email', 'token' => 'required', 'password' => 'required|password|confirmed']);
        if (!self::consumeReset('user', $data['email'], $data['token'])) {
            return $this->back($request, 'This reset link is invalid or has expired.', 'error', '/forgot-password');
        }
        DB::query('UPDATE users SET password = ?, auth_version = auth_version + 1, updated_at = ? WHERE email = ?', [password_hash($data['password'], PASSWORD_DEFAULT), DB::now(), $data['email']]);
        return $this->redirect('/login', 'Password updated. You can now sign in.');
    }

    public static function consumeReset(string $guard, string $email, string $token): bool
    {
        $row = DB::first('SELECT * FROM password_resets WHERE guard = ? AND email = ? ORDER BY id DESC LIMIT 1', [$guard, $email]);
        if (!$row || !hash_equals($row['token_hash'], hash('sha256', $token)) || strtotime($row['expires_at'] . ' UTC') < time()) {
            return false;
        }
        DB::delete('password_resets', ['guard' => $guard, 'email' => $email]);
        return true;
    }
}
