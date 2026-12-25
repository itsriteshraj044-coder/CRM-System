<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Auth\LoginController;
use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Models\User;
use App\Services\Activity;
use App\Services\Audit;
use App\Services\Billing\PlanLimits;
use App\Services\TenantGuard;

/** Employees of the organization. */
final class UserController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('users.view');
        $q = User::query('u')
            ->select('u.*', 'r.name AS role_name', 't.name AS team_name')
            ->join('LEFT JOIN roles r ON r.id = u.role_id LEFT JOIN teams t ON t.id = u.team_id')
            ->search(['u.name', 'u.email', 'u.phone', 'u.job_title'], $request->str('q'));
        if ($request->int('role_id')) {
            $q->where('u.role_id', $request->int('role_id'));
        }
        if ($request->int('team_id')) {
            $q->where('u.team_id', $request->int('team_id'));
        }
        if (in_array($request->str('status'), ['active', 'inactive'], true)) {
            $q->where('u.status', $request->str('status'));
        }
        $p = $q->orderBy('u.name')->paginate($request->int('page', 1), 25);
        return $this->view('org/users/index', [
            'title' => 'Employees', 'p' => $p, 'roles' => $this->roles(), 'teams' => $this->teams(),
            'limit' => ['used' => PlanLimits::usage('users'), 'limit' => PlanLimits::limit('users')],
        ]);
    }

    public function create(Request $request): Response
    {
        Auth::authorize('users.create');
        return $this->view('org/users/form', ['title' => 'Add employee', 'u' => null, 'roles' => $this->roles(true), 'teams' => $this->teams()]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('users.create');
        PlanLimits::ensure('users');
        $data = $this->validated($request, null);
        $invite = $request->str('password_mode', 'set') === 'invite';
        if (!$invite) {
            Validator::validate($request->all(), ['password' => 'required|password|confirmed']);
        }
        if (DB::value('SELECT id FROM users WHERE email = ?', [$data['email']])) {
            throw new ValidationException(['email' => 'This email address is already in use.'], $request->all());
        }
        $password = $invite ? Crypto::randomToken(24) : $request->str('password');
        $id = User::create($data + [
            'password' => password_hash($password, PASSWORD_DEFAULT), 'calendar_token' => Crypto::randomToken(24), 'is_owner' => 0,
        ]);
        if ($invite) {
            LoginController::issueReset('user', $data['email'], $data['name'], '/reset-password', Tenant::id());
        }
        Audit::log('user.created', 'user', $id, 'Added employee ' . $data['email']);
        return $this->redirect('/users/' . $id, $invite ? 'Employee added and an invitation email was sent.' : 'Employee added.');
    }

    public function show(Request $request, int $id): Response
    {
        Auth::authorize('users.view');
        $u = User::findOrFail($id);
        $org = Tenant::id();
        $stats = [
            'leads' => (int) DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND owner_id = ? AND deleted_at IS NULL', [$org, $id]),
            'converted' => (int) DB::value('SELECT COUNT(*) FROM leads l JOIN lead_statuses s ON s.id = l.status_id AND s.is_won = 1 WHERE l.organization_id = ? AND l.owner_id = ? AND l.deleted_at IS NULL', [$org, $id]),
            'open_tasks' => (int) DB::value("SELECT COUNT(*) FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status IN ('pending','in_progress')", [$org, $id]),
            'deals_open' => (int) DB::value("SELECT COUNT(*) FROM deals WHERE organization_id = ? AND owner_id = ? AND status = 'open' AND deleted_at IS NULL", [$org, $id]),
        ];
        $activities = DB::select('SELECT * FROM activities WHERE organization_id = ? AND user_id = ? ORDER BY created_at DESC, id DESC LIMIT 20', [$org, $id]);
        return $this->view('org/users/show', [
            'title' => $u['name'], 'u' => $u, 'stats' => $stats, 'activities' => $activities,
            'role' => DB::first('SELECT * FROM roles WHERE id = ? AND organization_id = ?', [$u['role_id'], $org]),
            'team' => $u['team_id'] ? DB::first('SELECT * FROM teams WHERE id = ? AND organization_id = ?', [$u['team_id'], $org]) : null,
            'others' => DB::select("SELECT id, name FROM users WHERE organization_id = ? AND id <> ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [$org, $id]),
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize('users.edit');
        $u = User::findOrFail($id);
        return $this->view('org/users/form', ['title' => 'Edit ' . $u['name'], 'u' => $u, 'roles' => $this->roles(true, (int) $u['role_id']), 'teams' => $this->teams()]);
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('users.edit');
        $u = User::findOrFail($id);
        $data = $this->validated($request, $u);
        $this->guardPrivileged($request, $u, $data);
        if (DB::value('SELECT id FROM users WHERE email = ? AND id <> ?', [$data['email'], $id])) {
            throw new ValidationException(['email' => 'This email address is already in use.'], $request->all());
        }
        $bump = false;
        if ((int) $u['is_owner'] === 1) {
            // The organization owner always keeps the admin role and stays active.
            $data['role_id'] = $u['role_id'];
            $data['status'] = 'active';
        }
        if ($id === Auth::id()) {
            $data['status'] = 'active';
            if (!Auth::isOrgAdmin()) {
                $data['role_id'] = $u['role_id'];
                // Moving yourself into another team would widen a team-scoped role's visibility.
                $data['team_id'] = $u['team_id'] === null ? null : (int) $u['team_id'];
            }
        }
        if ($data['status'] === 'inactive' && $u['status'] === 'active') {
            $bump = true;
        }
        if ($request->str('password') !== '') {
            Validator::validate($request->all(), ['password' => 'required|password|confirmed']);
            $data['password'] = password_hash($request->str('password'), PASSWORD_DEFAULT);
            $bump = true;
        }
        User::update($id, $data);
        if ($bump) {
            DB::query('UPDATE users SET auth_version = auth_version + 1 WHERE id = ? AND organization_id = ?', [$id, Tenant::id()]);
        }
        Audit::log('user.updated', 'user', $id, 'Updated employee ' . $data['email'], Audit::diff($u, array_diff_key($data, ['password' => 1])));
        return $this->redirect('/users/' . $id, 'Employee updated.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('users.delete');
        $u = User::findOrFail($id);
        if ($id === Auth::id()) {
            throw new HttpException(422, 'You cannot delete your own account.');
        }
        if ((int) $u['is_owner'] === 1) {
            throw new HttpException(422, 'The organization owner cannot be deleted.');
        }
        if (self::isAdminUser($u) && !Auth::isOrgAdmin()) {
            throw new HttpException(403, 'Only organization admins can remove an admin.');
        }
        if (!self::roleWithinMine((int) $u['role_id'])) {
            throw new HttpException(403, 'You cannot remove an employee whose role has more access than yours.');
        }
        $to = TenantGuard::id('users', $request->input('reassign_to'), 'reassign_to', 'Reassignment user');
        if ($to === $id) {
            $to = null;
        }
        DB::transaction(function () use ($id, $to, $u) {
            $org = Tenant::id();
            $leads = DB::query('UPDATE leads l LEFT JOIN lead_statuses s ON s.id = l.status_id SET l.owner_id = ?, l.updated_at = ? WHERE l.organization_id = ? AND l.owner_id = ? AND l.deleted_at IS NULL AND COALESCE(s.is_won,0) = 0 AND COALESCE(s.is_lost,0) = 0', [$to, DB::now(), $org, $id])->rowCount();
            DB::query("UPDATE deals SET owner_id = ?, updated_at = ? WHERE organization_id = ? AND owner_id = ? AND status = 'open'", [$to, DB::now(), $org, $id]);
            DB::query("UPDATE tasks SET assigned_to = ?, updated_at = ? WHERE organization_id = ? AND assigned_to = ? AND status IN ('pending','in_progress')", [$to, DB::now(), $org, $id]);
            DB::query('UPDATE users SET deleted_at = ?, status = ?, auth_version = auth_version + 1, email = ?, calendar_token = NULL WHERE id = ? AND organization_id = ?', [DB::now(), 'inactive', 'deleted-' . $id . '-' . $u['email'], $id, $org]);
            DB::query('UPDATE api_keys SET revoked_at = ? WHERE organization_id = ? AND user_id = ? AND revoked_at IS NULL', [DB::now(), $org, $id]);
            Audit::log('user.deleted', 'user', $id, 'Deleted employee ' . $u['email'] . " ($leads open leads reassigned)");
        });
        return $this->redirect('/users', 'Employee removed' . ($to ? ' and their open work reassigned.' : '. Their open work is now unassigned.'));
    }

    private function validated(Request $request, ?array $existing): array
    {
        $data = $this->validate($request, [
            'name' => 'required|max:120', 'email' => 'required|email|max:190', 'phone' => 'nullable|phone', 'job_title' => 'nullable|max:120',
            'role_id' => 'required|integer', 'team_id' => 'nullable|integer', 'status' => 'nullable|in:active,inactive',
        ]);
        $data['role_id'] = TenantGuard::id('roles', $data['role_id'], 'role_id', 'Role');
        $data['team_id'] = TenantGuard::id('teams', $data['team_id'] ?? null, 'team_id', 'Team');
        $data['status'] = $data['status'] ?? 'active';
        $isAdminRole = (int) DB::value('SELECT is_admin FROM roles WHERE id = ? AND organization_id = ?', [$data['role_id'], Tenant::id()]);
        $changingRole = !$existing || (int) $existing['role_id'] !== $data['role_id'];
        if ($isAdminRole && $changingRole && !Auth::isOrgAdmin()) {
            throw new ValidationException(['role_id' => 'Only organization admins can grant the admin role.'], $request->all());
        }
        if ($changingRole && !$isAdminRole && !self::roleWithinMine($data['role_id'])) {
            throw new ValidationException(['role_id' => 'You can only assign roles whose permissions and data scope do not exceed your own.'], $request->all());
        }
        if ($existing && $changingRole && !Auth::isOrgAdmin()) {
            $wasAdmin = (int) DB::value('SELECT is_admin FROM roles WHERE id = ? AND organization_id = ?', [$existing['role_id'], Tenant::id()]);
            if ($wasAdmin) {
                throw new ValidationException(['role_id' => 'Only organization admins can change an admin\'s role.'], $request->all());
            }
        }
        return $data;
    }

    private static function isAdminUser(array $u): bool
    {
        return (int) $u['is_owner'] === 1
            || (int) DB::value('SELECT is_admin FROM roles WHERE id = ? AND organization_id = ?', [$u['role_id'], Tenant::id()]) === 1;
    }

    /**
     * Account-takeover protection: credentials (email / password) and status of an admin may only be changed
     * by an organization admin, and the owner's credentials only by the owner. Users may always edit themselves.
     */
    private function guardPrivileged(Request $request, array $u, array $data): void
    {
        $id = (int) $u['id'];
        if ($id === Auth::id()) {
            return;
        }
        $changesCredentials = $request->str('password') !== '' || strcasecmp((string) $data['email'], (string) $u['email']) !== 0;
        if ((int) $u['is_owner'] === 1 && $changesCredentials) {
            throw new HttpException(403, 'Only the organization owner can change the owner\'s email or password.');
        }
        if (self::isAdminUser($u) && !Auth::isOrgAdmin() && ($changesCredentials || $data['status'] !== $u['status'])) {
            throw new HttpException(403, 'Only organization admins can change an admin\'s email, password or status.');
        }
        if (!self::roleWithinMine((int) $u['role_id']) && ($changesCredentials || $data['status'] !== $u['status'])) {
            throw new HttpException(403, 'You cannot change the email, password or status of an employee whose role has more access than yours.');
        }
    }

    /**
     * RBAC ceiling for non-admins: a role is "within" the current user's when it is not an admin role, every
     * permission it grants is also granted to the current user's role, and its data scope is not wider.
     */
    private static function roleWithinMine(int $roleId): bool
    {
        if (Auth::isOrgAdmin()) {
            return true;
        }
        $role = DB::first('SELECT id, is_admin, data_scope FROM roles WHERE id = ? AND organization_id = ?', [$roleId, Tenant::id()]);
        $mine = Auth::role();
        if (!$role || !$mine || (int) $role['is_admin'] === 1) {
            return false;
        }
        $rank = ['own' => 0, 'team' => 1, 'all' => 2];
        if (($rank[$role['data_scope']] ?? 2) > ($rank[$mine['data_scope']] ?? 0)) {
            return false;
        }
        $extra = (int) DB::value(
            'SELECT COUNT(*) FROM role_permissions WHERE role_id = ?
               AND permission_id NOT IN (SELECT permission_id FROM role_permissions WHERE role_id = ?)',
            [$roleId, (int) $mine['id']]
        );
        return $extra === 0;
    }

    private function roles(bool $assignable = false, ?int $keep = null): array
    {
        $rows = DB::select('SELECT id, name, is_admin FROM roles WHERE organization_id = ? ORDER BY is_admin DESC, name', [Tenant::id()]);
        return $assignable && !Auth::isOrgAdmin() ? array_values(array_filter($rows, fn ($r) => (int) $r['id'] === $keep || (!$r['is_admin'] && self::roleWithinMine((int) $r['id'])))) : $rows;
    }

    private function teams(): array
    {
        return DB::select('SELECT id, name FROM teams WHERE organization_id = ? ORDER BY name', [Tenant::id()]);
    }
}
