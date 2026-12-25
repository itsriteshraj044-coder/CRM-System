<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Two completely separate guards:
 *  - "user"  : organization users (users table, always bound to one organization)
 *  - "admin" : platform super admins (super_admins table, no organization)
 * An organization user can never obtain the admin guard: super admins live in a different table.
 */
final class Auth
{
    private static ?array $user = null;
    private static ?array $admin = null;
    private static ?array $role = null;
    private static ?array $permissions = null;
    private static ?array $apiUser = null;
    private static ?array $apiScopes = null;

    // ---------- organization users ----------

    public static function user(): ?array
    {
        if (self::$apiUser) {
            return self::$apiUser;
        }
        if (self::$user === null) {
            $id = Session::get('auth_user_id');
            if (!$id) {
                return null;
            }
            if (self::sessionExpired('auth_user_at')) {
                self::logout();
                self::flashExpired();
                return null;
            }
            $u = DB::first('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL', [$id]);
            if (!$u || $u['status'] !== 'active' || (int) Session::get('auth_user_ver') !== (int) $u['auth_version']) {
                self::logout();
                return null;
            }
            self::$user = $u;
        }
        return self::$user;
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int) $u['id'] : null;
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function login(array $user): void
    {
        Session::regenerate();
        Session::put('auth_user_id', (int) $user['id']);
        Session::put('auth_user_ver', (int) $user['auth_version']);
        Session::put('auth_user_at', time());
        self::$user = null;
        self::$role = null;
        self::$permissions = null;
        DB::update('users', ['last_login_at' => DB::now()], ['id' => $user['id']]);
    }

    /**
     * Authenticate a request as a user without a session (API keys).
     * @param array|null $scopes the key's scopes (null = full access, see ApiKey::SCOPES)
     */
    public static function setApiUser(array $user, ?array $scopes = null): void
    {
        self::$apiUser = $user;
        self::$apiScopes = $scopes;
        self::$role = null;
        self::$permissions = null;
    }

    /** Whether the current API key may use $scope (always true for session users and full-access keys). */
    public static function apiScopeAllows(string $scope): bool
    {
        return !self::$apiUser || \App\Models\ApiKey::allows(self::$apiScopes, $scope);
    }

    public static function logout(): void
    {
        Session::forget('auth_user_id');
        Session::forget('auth_user_ver');
        Session::forget('auth_user_at');
        self::$user = null;
        self::$role = null;
        self::$permissions = null;
    }

    public static function role(): ?array
    {
        $u = self::user();
        if (!$u) {
            return null;
        }
        if (self::$role === null) {
            self::$role = DB::first('SELECT * FROM roles WHERE id = ? AND organization_id = ?', [$u['role_id'], $u['organization_id']]) ?? [];
        }
        return self::$role ?: null;
    }

    public static function isOrgAdmin(): bool
    {
        $u = self::user();
        return $u && ((int) $u['is_owner'] === 1 || (int) (self::role()['is_admin'] ?? 0) === 1);
    }

    /** Permission check, e.g. Auth::can('leads.edit'). Also requires the module to be enabled for the org. */
    public static function can(string $permission): bool
    {
        $u = self::user();
        if (!$u) {
            return false;
        }
        $module = explode('.', $permission)[0];
        if (!Modules::permissionModuleEnabled($module)) {
            return false;
        }
        if (self::isOrgAdmin()) {
            return true;
        }
        if (self::$permissions === null) {
            self::$permissions = array_flip(DB::column(
                'SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?',
                [(int) $u['role_id']]
            ));
        }
        return isset(self::$permissions[$permission]);
    }

    public static function authorize(string $permission): void
    {
        if (!self::can($permission)) {
            throw new HttpException(403, 'You do not have permission to perform this action.');
        }
    }

    /** Data visibility scope for owned records: own | team | all. */
    public static function scope(): string
    {
        if (self::isOrgAdmin()) {
            return 'all';
        }
        return self::role()['data_scope'] ?? 'own';
    }

    /** User ids whose records the current user may see ([] = unrestricted). */
    public static function visibleUserIds(): array
    {
        $u = self::user();
        return match (self::scope()) {
            'all' => [],
            'team' => $u['team_id']
                ? array_map('intval', DB::column('SELECT id FROM users WHERE organization_id = ? AND team_id = ?', [$u['organization_id'], $u['team_id']]))
                : [(int) $u['id']],
            default => [(int) $u['id']],
        };
    }

    /** Restrict a query to records the current user may see. */
    /** @param bool $includeUnassigned also show records without an owner (e.g. managers who can assign leads) */
    public static function applyScope(QueryBuilder $q, string $ownerCol = 'owner_id', bool $includeUnassigned = false): QueryBuilder
    {
        $ids = self::visibleUserIds();
        if ($ids) {
            $col = DB::ident($ownerCol);
            $q->whereRaw($col . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')' . ($includeUnassigned ? " OR $col IS NULL" : ''), $ids);
        }
        return $q;
    }

    public static function canSeeOwner(?int $ownerId, bool $includeUnassigned = false): bool
    {
        $ids = self::visibleUserIds();
        return !$ids || ($ownerId !== null && in_array($ownerId, $ids, true)) || ($ownerId === null && $includeUnassigned);
    }

    // ---------- super admins ----------

    public static function admin(): ?array
    {
        if (self::$admin === null) {
            $id = Session::get('auth_admin_id');
            if (!$id) {
                return null;
            }
            if (self::sessionExpired('auth_admin_at')) {
                self::logoutAdmin();
                self::flashExpired();
                return null;
            }
            $a = DB::first('SELECT * FROM super_admins WHERE id = ?', [$id]);
            if (!$a || $a['status'] !== 'active' || (int) Session::get('auth_admin_ver') !== (int) $a['auth_version']) {
                self::logoutAdmin();
                return null;
            }
            self::$admin = $a;
        }
        return self::$admin;
    }

    public static function loginAdmin(array $admin): void
    {
        Session::regenerate();
        Session::put('auth_admin_id', (int) $admin['id']);
        Session::put('auth_admin_ver', (int) $admin['auth_version']);
        Session::put('auth_admin_at', time());
        self::$admin = null;
        DB::update('super_admins', ['last_login_at' => DB::now()], ['id' => $admin['id']]);
    }

    public static function logoutAdmin(): void
    {
        Session::forget('auth_admin_id');
        Session::forget('auth_admin_ver');
        Session::forget('auth_admin_at');
        self::$admin = null;
    }

    /**
     * Absolute session lifetime (SESSION_ABSOLUTE_HOURS, default 12): a sign-in expires that long after it
     * happened, however active the session is. Sessions created before this rule get their clock started now.
     */
    private static function sessionExpired(string $key): bool
    {
        $hours = (int) Config::get('app.session.absolute_hours', 12);
        $at = Session::get($key);
        if (!$at) {
            Session::put($key, time());
            return false;
        }
        return $hours > 0 && time() - (int) $at > $hours * 3600;
    }

    public const SESSION_EXPIRED_MESSAGE = 'Your session has expired (maximum sign-in time reached). Please sign in again.';

    private static function flashExpired(): void
    {
        Session::flash('_alert', ['type' => 'warning', 'message' => self::SESSION_EXPIRED_MESSAGE]);
    }

    public static function impersonating(): bool
    {
        return (bool) Session::get('impersonator_admin_id');
    }

    /** Reset per-request caches (used between test requests). */
    public static function flush(): void
    {
        self::$user = self::$admin = self::$role = self::$permissions = self::$apiUser = self::$apiScopes = null;
    }
}
