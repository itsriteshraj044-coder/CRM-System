<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\DB;
use App\Core\Seeder;

/**
 * Used by migrations that ship new feature modules to EXISTING installs: switch the features on for every plan that
 * already sells deals, and give the built-in roles of every organization the new permissions their defaults include.
 */
final class ModuleRollout
{
    /** @param string[] $features feature module keys  @param string[] $permModules permission module keys */
    public static function apply(array $features, array $permModules): void
    {
        Seeder::syncPermissions();
        foreach (DB::select('SELECT id, modules FROM plans') as $plan) {
            $mods = json_decode((string) $plan['modules'], true) ?: [];
            if (!in_array('deals', $mods, true)) {
                continue;
            }
            $merged = array_values(array_unique(array_merge($mods, $features)));
            if ($merged !== $mods) {
                DB::update('plans', ['modules' => $merged, 'updated_at' => DB::now()], ['id' => $plan['id']]);
            }
        }
        $perms = DB::select('SELECT id, `key`, module FROM permissions');
        foreach (Config::get('modules.default_roles') as $slug => [$name, $scope, $isAdmin, $grants]) {
            if ($isAdmin) {
                continue;
            }
            $ids = [];
            foreach ($grants as $grant) {
                [$module, $action] = explode('.', $grant, 2);
                if (!in_array($module, $permModules, true)) {
                    continue;
                }
                foreach ($perms as $p) {
                    if ($p['module'] === $module && ($action === '*' || $p['key'] === $grant)) {
                        $ids[] = (int) $p['id'];
                    }
                }
            }
            foreach ($ids ? DB::select('SELECT id FROM roles WHERE slug = ?', [$slug]) : [] as $role) {
                foreach ($ids as $pid) {
                    DB::query('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)', [(int) $role['id'], $pid]);
                }
            }
        }
    }
}
