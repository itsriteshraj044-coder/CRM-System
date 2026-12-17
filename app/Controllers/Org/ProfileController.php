<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\Audit;

/** The signed-in user's own profile, preferences, password and calendar feed. */
final class ProfileController extends Controller
{
    private function prefs(): array
    {
        $u = Auth::user();
        return $u['preferences'] ? (json_decode((string) $u['preferences'], true) ?: []) : [];
    }

    private function savePrefs(array $prefs): void
    {
        DB::update('users', ['preferences' => $prefs, 'updated_at' => DB::now()], ['id' => Auth::id(), 'organization_id' => Tenant::id()]);
    }

    public function show(Request $request): Response
    {
        $u = Auth::user();
        if (!$u['calendar_token']) {
            DB::update('users', ['calendar_token' => Crypto::randomToken(24)], ['id' => $u['id'], 'organization_id' => Tenant::id()]);
            Auth::flush();
            $u = Auth::user();
        }
        return $this->view('org/profile/show', [
            'title' => 'My profile', 'u' => $u, 'prefs' => $this->prefs(), 'role' => Auth::role(),
            'icsUrl' => url('/calendar/feed/' . $u['calendar_token'] . '.ics'),
        ]);
    }

    public function update(Request $request): Response
    {
        $d = $this->validate($request, ['name' => 'required|max:120', 'phone' => 'nullable|phone', 'job_title' => 'nullable|max:120', 'timezone' => 'nullable|max:64', 'theme' => 'nullable|in:light,dark,system', 'email_notifications' => 'boolean']);
        if (!empty($d['timezone']) && !in_array($d['timezone'], \DateTimeZone::listIdentifiers(), true)) {
            throw new ValidationException(['timezone' => 'Choose a valid timezone.'], $request->all());
        }
        $prefs = $this->prefs();
        $prefs['timezone'] = $d['timezone'] ?: null;
        if (!$prefs['timezone']) {
            unset($prefs['timezone']);
        }
        $prefs['theme'] = $d['theme'] ?? 'system';
        $prefs['email_notifications'] = (bool) $d['email_notifications'];
        DB::update('users', [
            'name' => $d['name'], 'phone' => $d['phone'] ?? null, 'job_title' => $d['job_title'] ?? null, 'preferences' => $prefs, 'updated_at' => DB::now(),
        ], ['id' => Auth::id(), 'organization_id' => Tenant::id()]);
        Audit::log('profile.updated', 'user', Auth::id(), 'Updated own profile');
        return $this->redirect('/profile', 'Profile saved.');
    }

    public function password(Request $request): Response
    {
        $d = Validator::validate($request->all(), ['current_password' => 'required', 'password' => 'required|password|confirmed']);
        $u = Auth::user();
        if (!password_verify($d['current_password'], $u['password'])) {
            throw new ValidationException(['current_password' => 'Your current password is incorrect.']);
        }
        DB::query('UPDATE users SET password = ?, auth_version = auth_version + 1, updated_at = ? WHERE id = ? AND organization_id = ?', [password_hash($d['password'], PASSWORD_DEFAULT), DB::now(), $u['id'], Tenant::id()]);
        // Other sessions are invalidated by the version bump; keep this one signed in.
        Auth::login(DB::first('SELECT * FROM users WHERE id = ?', [$u['id']]));
        Audit::log('profile.password_changed', 'user', (int) $u['id'], 'Changed own password');
        return $this->redirect('/profile', 'Password changed. Other devices have been signed out.');
    }

    public function theme(Request $request): Response
    {
        $theme = (string) ($request->input('theme') ?? '');
        if (!in_array($theme, ['light', 'dark', 'system'], true)) {
            return $this->json(['message' => 'Invalid theme.'], 422);
        }
        $prefs = $this->prefs();
        $prefs['theme'] = $theme;
        $this->savePrefs($prefs);
        return $this->json(['ok' => true, 'theme' => $theme]);
    }

    public function rotateCalendarToken(Request $request): Response
    {
        DB::update('users', ['calendar_token' => Crypto::randomToken(24), 'updated_at' => DB::now()], ['id' => Auth::id(), 'organization_id' => Tenant::id()]);
        Audit::log('profile.calendar_token_rotated', 'user', Auth::id(), 'Regenerated calendar feed URL');
        return $this->redirect('/profile', 'New calendar feed URL generated. Update it in your calendar app.');
    }
}
