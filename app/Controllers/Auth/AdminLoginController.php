<?php
declare(strict_types=1);

namespace App\Controllers\Auth;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Validator;
use App\Services\AdminTwoFactor;
use App\Services\Audit;

/** Super admin authentication (separate guard, separate table, separate URL). */
final class AdminLoginController extends Controller
{
    protected string $layout = 'layouts/auth';

    public function showLogin(Request $request): Response
    {
        return $this->view('auth/login', ['title' => 'Super Admin', 'action' => '/admin/login', 'isAdmin' => true, 'sideTitle' => 'Platform control centre', 'sideText' => 'Manage organizations, plans, industry templates, integrations and platform health.']);
    }

    public function login(Request $request): Response
    {
        $data = Validator::validate($request->all(), ['email' => 'required|email', 'password' => 'required|max:200']);
        $key = 'admin-login:' . $request->ip();
        $acct = LoginController::accountKey('admin', $data['email']);
        if (RateLimiter::tooMany($key, 5) || RateLimiter::tooMany($acct, 10)) {
            return $this->back($request, 'Too many failed attempts. Try again later.', 'error', '/admin/login');
        }
        $admin = DB::first('SELECT * FROM super_admins WHERE email = ?', [$data['email']]);
        $valid = password_verify($data['password'], $admin['password'] ?? LoginController::DUMMY_HASH);
        if (!$admin || !$valid || $admin['status'] !== 'active') {
            RateLimiter::attempt($key, 5, 1800);
            RateLimiter::attempt($acct, 10, 1800);
            Session::flash('_old', ['email' => $data['email']]);
            return $this->back($request, 'Invalid credentials.', 'error', '/admin/login');
        }
        RateLimiter::clear($key);
        RateLimiter::clear($acct);
        if (AdminTwoFactor::enabled($admin)) {
            // Password is right; the session is not signed in until the second factor is verified.
            Session::regenerate();
            Session::put(self::PENDING, ['id' => (int) $admin['id'], 'ver' => (int) $admin['auth_version'], 'at' => time()]);
            return Response::redirect('/admin/login/2fa');
        }
        Auth::loginAdmin($admin);
        Audit::log('admin.login', 'super_admin', (int) $admin['id'], 'Super admin signed in');
        return Response::redirect('/admin');
    }

    /** Session key of a sign-in waiting for its second factor (valid PENDING_TTL seconds). */
    public const PENDING = 'admin_2fa_pending';
    public const PENDING_TTL = 300;
    /** Wrong second-factor codes allowed per admin (and per IP) per 15 minutes. */
    public const TWO_FACTOR_MAX_FAILS = 5;

    private function pendingAdmin(): ?array
    {
        $p = Session::get(self::PENDING);
        if (!is_array($p) || time() - (int) ($p['at'] ?? 0) > self::PENDING_TTL) {
            Session::forget(self::PENDING);
            return null;
        }
        $admin = DB::first('SELECT * FROM super_admins WHERE id = ?', [(int) $p['id']]);
        if (!$admin || $admin['status'] !== 'active' || (int) $admin['auth_version'] !== (int) $p['ver'] || !AdminTwoFactor::enabled($admin)) {
            Session::forget(self::PENDING);
            return null;
        }
        return $admin;
    }

    public function showTwoFactor(Request $request): Response
    {
        if (!$this->pendingAdmin()) {
            return $this->redirect('/admin/login', 'Please sign in again.', 'warning');
        }
        return $this->view('auth/two_factor', ['title' => 'Two-factor authentication', 'action' => '/admin/login/2fa']);
    }

    public function verifyTwoFactor(Request $request): Response
    {
        $admin = $this->pendingAdmin();
        if (!$admin) {
            return $this->redirect('/admin/login', 'Your sign-in expired. Please enter your password again.', 'warning');
        }
        $data = Validator::validate($request->all(), ['code' => 'required|max:40']);
        $keys = ['admin-2fa:' . $admin['id'], 'admin-2fa-ip:' . $request->ip()];
        foreach ($keys as $k) {
            if (RateLimiter::tooMany($k, self::TWO_FACTOR_MAX_FAILS)) {
                Session::forget(self::PENDING);
                return $this->redirect('/admin/login', 'Too many invalid codes. Try again later.', 'error');
            }
        }
        $method = AdminTwoFactor::verify($admin, (string) $data['code']);
        if (!$method) {
            foreach ($keys as $k) {
                RateLimiter::attempt($k, self::TWO_FACTOR_MAX_FAILS, 900);
            }
            Audit::log('admin.2fa_failed', 'super_admin', (int) $admin['id'], 'Invalid two-factor code');
            return $this->redirect('/admin/login/2fa', 'Invalid or already used code.', 'error');
        }
        foreach ($keys as $k) {
            RateLimiter::clear($k);
        }
        Session::forget(self::PENDING);
        Auth::loginAdmin($admin);
        $left = $method === 'recovery' ? AdminTwoFactor::remainingRecoveryCodes(DB::first('SELECT totp_recovery_codes FROM super_admins WHERE id = ?', [$admin['id']]) ?? []) : null;
        Audit::log('admin.login', 'super_admin', (int) $admin['id'], 'Super admin signed in (2FA' . ($method === 'recovery' ? ', recovery code' : '') . ')');
        if ($left !== null) {
            return $this->redirect('/admin/profile', "Signed in with a recovery code. $left recovery code(s) left.", 'warning');
        }
        return Response::redirect('/admin');
    }

    public function logout(Request $request): Response
    {
        Audit::log('admin.logout', 'super_admin', (int) (Auth::admin()['id'] ?? 0), 'Super admin signed out');
        Auth::logoutAdmin();
        Session::regenerate();
        return Response::redirect('/admin/login');
    }

    public function showForgot(Request $request): Response
    {
        return $this->view('auth/forgot', ['title' => 'Reset password', 'action' => '/admin/forgot-password']);
    }

    public function sendReset(Request $request): Response
    {
        $data = Validator::validate($request->all(), ['email' => 'required|email']);
        if (!RateLimiter::attempt('admin-reset:' . $request->ip(), 3, 900)) {
            return $this->back($request, 'Too many reset requests. Please wait.', 'error');
        }
        $admin = DB::first('SELECT name, email FROM super_admins WHERE email = ? AND status = ?', [$data['email'], 'active']);
        if ($admin) {
            LoginController::issueReset('admin', $admin['email'], $admin['name'], '/admin/reset-password');
        }
        return $this->redirect('/admin/login', 'If that email exists, a password reset link has been sent.');
    }

    public function showReset(Request $request): Response
    {
        return $this->view('auth/reset', ['title' => 'New password', 'token' => $request->str('token'), 'email' => $request->str('email'), 'action' => '/admin/reset-password']);
    }

    public function reset(Request $request): Response
    {
        $data = Validator::validate($request->all(), ['email' => 'required|email', 'token' => 'required', 'password' => 'required|password|confirmed']);
        if (!LoginController::consumeReset('admin', $data['email'], $data['token'])) {
            return $this->redirect('/admin/forgot-password', 'This reset link is invalid or has expired.', 'error');
        }
        DB::query('UPDATE super_admins SET password = ?, auth_version = auth_version + 1, updated_at = ? WHERE email = ?', [password_hash($data['password'], PASSWORD_DEFAULT), DB::now(), $data['email']]);
        return $this->redirect('/admin/login', 'Password updated.');
    }
}
