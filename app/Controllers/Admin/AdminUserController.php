<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Totp;
use App\Core\ValidationException;
use App\Services\AdminTwoFactor;
use App\Services\Audit;

/** Super admin accounts and own profile. */
final class AdminUserController extends AdminController
{
    public function index(Request $request): Response
    {
        return $this->view('admin/admins/index', ['title' => 'Super admins', 'admins' => DB::select('SELECT * FROM super_admins ORDER BY name'), 'me' => Auth::admin()]);
    }

    public function store(Request $request): Response
    {
        $data = $this->validate($request, ['name' => 'required|max:120', 'email' => 'required|email|max:190', 'password' => 'required|password']);
        if (DB::value('SELECT id FROM super_admins WHERE email = ?', [$data['email']])) {
            throw new ValidationException(['email' => 'A super admin with this email already exists.'], $request->all());
        }
        $id = DB::insert('super_admins', ['name' => $data['name'], 'email' => $data['email'], 'password' => password_hash($data['password'], PASSWORD_DEFAULT), 'status' => 'active', 'created_at' => DB::now(), 'updated_at' => DB::now()]);
        Audit::log('admin.created', 'super_admin', $id, 'Added super admin ' . $data['email']);
        return $this->redirect('/admin/admins', 'Super admin added.');
    }

    public function toggle(Request $request, int $id): Response
    {
        $a = DB::first('SELECT * FROM super_admins WHERE id = ?', [$id]) ?? throw new HttpException(404);
        if ((int) $a['id'] === (int) Auth::admin()['id']) {
            return $this->redirect('/admin/admins', 'You cannot disable your own account.', 'error');
        }
        $new = $a['status'] === 'active' ? 'disabled' : 'active';
        if ($new === 'disabled' && (int) DB::value("SELECT COUNT(*) FROM super_admins WHERE status = 'active'") <= 1) {
            return $this->redirect('/admin/admins', 'At least one active super admin is required.', 'error');
        }
        DB::query('UPDATE super_admins SET status = ?, auth_version = auth_version + 1, updated_at = ? WHERE id = ?', [$new, DB::now(), $id]);
        Audit::log('admin.' . ($new === 'active' ? 'enabled' : 'disabled'), 'super_admin', $id, ucfirst($new) . ' super admin ' . $a['email']);
        return $this->redirect('/admin/admins', 'Account ' . ($new === 'active' ? 'enabled' : 'disabled') . '.');
    }

    public function profile(Request $request): Response
    {
        $me = Auth::admin();
        $setupSecret = AdminTwoFactor::enabled($me) ? null : Session::get(self::SETUP);
        return $this->view('admin/admins/profile', [
            'title' => 'My account', 'me' => $me,
            'twoFactor' => AdminTwoFactor::enabled($me),
            'recoveryLeft' => AdminTwoFactor::remainingRecoveryCodes($me),
            'setupSecret' => is_string($setupSecret) ? $setupSecret : null,
            'setupUri' => is_string($setupSecret) ? Totp::uri($setupSecret, $me['email'], platform_name()) : null,
            'recoveryCodes' => Session::getFlash('admin_2fa_codes'),
        ]);
    }

    /** Session key holding the not-yet-confirmed TOTP secret during setup. */
    private const SETUP = 'admin_2fa_setup';

    /** Step 1: generate a secret (kept in the session until a code proves the app was set up). */
    public function twoFactorSetup(Request $request): Response
    {
        if (AdminTwoFactor::enabled(Auth::admin())) {
            return $this->redirect('/admin/profile#two-factor', 'Two-factor authentication is already on.', 'warning');
        }
        Session::put(self::SETUP, Totp::generateSecret());
        return $this->redirect('/admin/profile#two-factor', 'Add the key to your authenticator app, then enter the 6-digit code it shows.', 'info');
    }

    /** Step 2: confirm with a code; store the secret encrypted and show 10 recovery codes once. */
    public function twoFactorEnable(Request $request): Response
    {
        $me = Auth::admin();
        $secret = Session::get(self::SETUP);
        if (AdminTwoFactor::enabled($me) || !is_string($secret)) {
            return $this->redirect('/admin/profile#two-factor', 'Start the setup again.', 'warning');
        }
        $data = $this->validate($request, ['code' => 'required|max:10']);
        if (!RateLimiter::attempt('admin-2fa-setup:' . $me['id'], 10, 900)) {
            return $this->redirect('/admin/profile#two-factor', 'Too many attempts. Try again later.', 'error');
        }
        $step = Totp::verify($secret, (string) $data['code']);
        if ($step === null) {
            return $this->redirect('/admin/profile#two-factor', 'That code is not valid. Check the time on your device and try again.', 'error');
        }
        $codes = AdminTwoFactor::enable((int) $me['id'], $secret, $step);
        Session::forget(self::SETUP);
        Session::flash('admin_2fa_codes', $codes);
        Audit::log('admin.2fa_enabled', 'super_admin', (int) $me['id'], 'Enabled two-factor authentication');
        return $this->redirect('/admin/profile#two-factor', 'Two-factor authentication is on. Save your recovery codes now – they are shown only once.');
    }

    /** Turn off your own 2FA (password + current code). Another admin's 2FA can only be reset via the CLI. */
    public function twoFactorDisable(Request $request): Response
    {
        $me = Auth::admin();
        $data = $this->validate($request, ['current_password' => 'required', 'code' => 'required|max:40']);
        if (!password_verify((string) $data['current_password'], $me['password'])) {
            throw new ValidationException(['current_password' => 'Current password is incorrect.'], []);
        }
        if (!RateLimiter::attempt('admin-2fa-disable:' . $me['id'], 5, 900) || !AdminTwoFactor::verify($me, (string) $data['code'])) {
            return $this->redirect('/admin/profile#two-factor', 'Invalid or already used code.', 'error');
        }
        AdminTwoFactor::disable((int) $me['id']);
        Audit::log('admin.2fa_disabled', 'super_admin', (int) $me['id'], 'Disabled two-factor authentication');
        return $this->redirect('/admin/profile#two-factor', 'Two-factor authentication is off.');
    }

    public function updateProfile(Request $request): Response
    {
        $me = Auth::admin();
        $data = $this->validate($request, ['name' => 'required|max:120', 'email' => 'required|email|max:190', 'current_password' => 'nullable', 'password' => 'nullable|password|confirmed']);
        if (DB::value('SELECT id FROM super_admins WHERE email = ? AND id <> ?', [$data['email'], $me['id']])) {
            throw new ValidationException(['email' => 'Email already in use.'], $request->all());
        }
        $update = ['name' => $data['name'], 'email' => $data['email'], 'updated_at' => DB::now()];
        $emailChanged = $data['email'] !== $me['email'];
        if (!empty($data['password']) || $emailChanged) {
            if (!password_verify((string) ($data['current_password'] ?? ''), $me['password'])) {
                throw new ValidationException(['current_password' => 'Current password is incorrect.'], $request->all());
            }
        }
        DB::update('super_admins', $update, ['id' => $me['id']]);
        if (!empty($data['password'])) {
            DB::query('UPDATE super_admins SET password = ?, auth_version = auth_version + 1 WHERE id = ?', [password_hash($data['password'], PASSWORD_DEFAULT), $me['id']]);
            Session::put('auth_admin_ver', (int) $me['auth_version'] + 1); // keep this session, invalidate others
        }
        Audit::log('admin.profile', 'super_admin', (int) $me['id'], 'Updated own profile' . (!empty($data['password']) ? ' and password' : ''));
        return $this->redirect('/admin/profile', 'Profile updated.');
    }
}
