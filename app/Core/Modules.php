<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Feature-module resolution: a module is enabled for an organization when
 *  - it is a core module, OR
 *  - the organization's plan includes it AND there is no org-level override disabling it, OR
 *  - a super-admin org-level override explicitly enables it.
 */
final class Modules
{
    private static array $cache = [];

    public static function all(): array
    {
        return Config::get('modules.features');
    }

    public static function enabledFor(int $orgId): array
    {
        if (isset(self::$cache[$orgId])) {
            return self::$cache[$orgId];
        }
        $features = self::all();
        $plan = DB::first('SELECT p.modules FROM organizations o LEFT JOIN plans p ON p.id = o.plan_id WHERE o.id = ?', [$orgId]);
        $planModules = $plan && $plan['modules'] ? (json_decode($plan['modules'], true) ?: []) : array_keys($features);
        $overrides = [];
        foreach (DB::select('SELECT module, is_enabled FROM organization_modules WHERE organization_id = ?', [$orgId]) as $r) {
            $overrides[$r['module']] = (bool) $r['is_enabled'];
        }
        $enabled = [];
        foreach ($features as $key => [$label, $desc, $core]) {
            $on = $core || ($overrides[$key] ?? in_array($key, $planModules, true));
            if ($on) {
                $enabled[] = $key;
            }
        }
        return self::$cache[$orgId] = $enabled;
    }

    public static function enabled(string $module, ?int $orgId = null): bool
    {
        $orgId ??= Tenant::has() ? Tenant::id() : null;
        if ($orgId === null) {
            return false;
        }
        return in_array($module, self::enabledFor($orgId), true);
    }

    public static function permissionModuleEnabled(string $permModule): bool
    {
        $feature = Config::get('modules.permission_feature.' . $permModule);
        return $feature === null || self::enabled($feature);
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
