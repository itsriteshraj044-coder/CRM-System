<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Config;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Models\Role;
use App\Services\Audit;

/** Custom roles with a module × action permission matrix and data visibility scope. */
final class RoleController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('roles.view');
        $roles = DB::select(
            'SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id AND u.deleted_at IS NULL) users,
                    (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) perms
             FROM roles r WHERE r.organization_id = ? ORDER BY r.is_admin DESC, r.is_system DESC, r.name',
            [Tenant::id()]
        );
        return $this->view('org/roles/index', ['title' => 'Roles & permissions', 'roles' => $roles]);
    }

    public function create(Request $request): Response
    {
        Auth::authorize('roles.manage');
        return $this->view('org/roles/form', ['title' => 'New role', 'role' => null, 'granted' => [], 'matrix' => $this->matrix()]);
    }

    public function store(Request $request): Response
    {
        Auth::authorize('roles.manage');
        $data = $this->data($request);
        $slug = slugify($data['name']);
        $base = $slug;
        $i = 2;
        while (DB::value('SELECT id FROM roles WHERE organization_id = ? AND slug = ?', [Tenant::id(), $slug])) {
            $slug = $base . '-' . $i++;
        }
        $id = Role::create(['name' => $data['name'], 'slug' => $slug, 'description' => $data['description'], 'data_scope' => $data['data_scope'], 'is_admin' => 0, 'is_system' => 0]);
        $this->syncPermissions($id, $request);
        Audit::log('role.created', 'role', $id, 'Created role ' . $data['name']);
        return $this->redirect('/roles', 'Role created.');
    }

    public function edit(Request $request, int $id): Response
    {
        Auth::authorize('roles.manage');
        $role = Role::findOrFail($id);
        if ($role['is_admin']) {
            return $this->redirect('/roles', 'The Organization Admin role always has full access and cannot be edited.', 'info');
        }
        $granted = DB::column('SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', [$id]);
        return $this->view('org/roles/form', ['title' => 'Edit role', 'role' => $role, 'granted' => $granted, 'matrix' => $this->matrix()]);
    }

    public function update(Request $request, int $id): Response
    {
        Auth::authorize('roles.manage');
        $role = Role::findOrFail($id);
        if ($role['is_admin']) {
            throw new HttpException(403, 'The Organization Admin role is locked.');
        }
        if (!Auth::isOrgAdmin() && (int) (Auth::user()['role_id'] ?? 0) === $id) {
            throw new HttpException(403, 'You cannot change the permissions of your own role. Ask an organization admin.');
        }
        $data = $this->data($request);
        Role::update($id, ['name' => $data['name'], 'description' => $data['description'], 'data_scope' => $data['data_scope']]);
        $this->syncPermissions($id, $request);
        DB::query('UPDATE users SET updated_at = ? WHERE organization_id = ? AND role_id = ?', [DB::now(), Tenant::id(), $id]);
        Audit::log('role.updated', 'role', $id, 'Updated role ' . $data['name']);
        return $this->redirect('/roles', 'Role updated. Changes apply on the next page load.');
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('roles.manage');
        $role = Role::findOrFail($id);
        if ($role['is_system'] || $role['is_admin']) {
            throw new HttpException(422, 'Built-in roles cannot be deleted.');
        }
        if ((int) DB::value('SELECT COUNT(*) FROM users WHERE role_id = ? AND organization_id = ? AND deleted_at IS NULL', [$id, Tenant::id()]) > 0) {
            return $this->redirect('/roles', 'Move the employees using this role to another role first.', 'error');
        }
        Role::delete($id);
        Audit::log('role.deleted', 'role', $id, 'Deleted role ' . $role['name']);
        return $this->redirect('/roles', 'Role deleted.');
    }

    private function data(Request $request): array
    {
        $d = $this->validate($request, ['name' => 'required|max:120', 'description' => 'nullable|max:255', 'data_scope' => 'required|in:own,team,all']);
        $d['description'] ??= null;
        // Non-admins cannot create a role that sees more than they do (own < team < all).
        $rank = ['own' => 0, 'team' => 1, 'all' => 2];
        if (!Auth::isOrgAdmin() && $rank[$d['data_scope']] > $rank[Auth::scope()]) {
            $d['data_scope'] = Auth::scope();
        }
        return $d;
    }

    /** module => [label, actions[]] for modules enabled in this organization. */
    private function matrix(): array
    {
        $out = [];
        foreach (Config::get('modules.permissions') as $module => [$label, $actions]) {
            if (Modules::permissionModuleEnabled($module)) {
                $out[$module] = [$label, $actions];
            }
        }
        return $out;
    }

    private function syncPermissions(int $roleId, Request $request): void
    {
        $allowed = [];
        foreach ($this->matrix() as $module => [, $actions]) {
            foreach ($actions as $a) {
                $allowed["$module.$a"] = true;
            }
        }
        $keys = array_values(array_filter((array) $request->input('permissions', []), fn ($k) => is_string($k) && isset($allowed[$k])));
        $current = DB::column('SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?', [$roleId]);
        if (!Auth::isOrgAdmin()) {
            // Privilege-escalation guard: a non-admin can only grant or revoke permissions they hold themselves;
            // grants outside their own permission set are left exactly as they were.
            $keys = array_values(array_filter($keys, fn ($k) => Auth::can($k)));
            $keys = [...$keys, ...array_filter($current, fn ($k) => !Auth::can($k) && isset($allowed[$k]))];
        }
        // keep grants for modules currently disabled (so re-enabling a module restores them)
        $hiddenKeep = array_filter($current, fn ($k) => !isset($allowed[$k]));
        $all = array_unique([...$keys, ...$hiddenKeep]);
        DB::transaction(function () use ($roleId, $all) {
            DB::delete('role_permissions', ['role_id' => $roleId]);
            if ($all) {
                $in = implode(',', array_fill(0, count($all), '?'));
                foreach (DB::column("SELECT id FROM permissions WHERE `key` IN ($in)", array_values($all)) as $pid) {
                    DB::insert('role_permissions', ['role_id' => $roleId, 'permission_id' => (int) $pid]);
                }
            }
        });
    }
}
