<?php
declare(strict_types=1);

use App\Core\Config;
use App\Core\DB;
use App\Core\Seeder;

/**
 * Existing installs: switch on the new feature modules (Quotes & Invoices, Helpdesk, Sales Targets) for every
 * plan that already sells deals, and give the built-in roles of existing organizations the new permissions their
 * defaults now include. Organization admins already have everything.
 */
return static function (): void {
    Seeder::syncPermissions();
    $new = ['sales_docs', 'helpdesk', 'targets'];
    foreach (DB::select('SELECT id, modules FROM plans') as $plan) {
        $mods = json_decode((string) $plan['modules'], true) ?: [];
        if (!in_array('deals', $mods, true)) {
            continue;
        }
        $merged = array_values(array_unique(array_merge($mods, $new)));
        if ($merged !== $mods) {
            DB::update('plans', ['modules' => $merged, 'updated_at' => DB::now()], ['id' => $plan['id']]);
        }
    }
    $newModules = ['quotes', 'invoices', 'tickets', 'targets'];
    $permIds = [];
    foreach (DB::select('SELECT id, `key`, module FROM permissions') as $p) {
        $permIds[$p['key']] = ['id' => (int) $p['id'], 'module' => $p['module']];
    }
    foreach (Config::get('modules.default_roles') as $slug => [$name, $scope, $isAdmin, $perms]) {
        if ($isAdmin) {
            continue;
        }
        $grant = [];
        foreach ($perms as $perm) {
            [$module, $action] = explode('.', $perm, 2);
            if (!in_array($module, $newModules, true)) {
                continue;
            }
            foreach ($permIds as $key => $p) {
                if ($p['module'] === $module && ($action === '*' || $key === $perm)) {
                    $grant[] = $p['id'];
                }
            }
        }
        if (!$grant) {
            continue;
        }
        foreach (DB::select('SELECT id FROM roles WHERE slug = ?', [$slug]) as $role) {
            foreach ($grant as $pid) {
                DB::query('INSERT IGNORE INTO role_permissions (role_id, permission_id) VALUES (?, ?)', [(int) $role['id'], $pid]);
            }
        }
    }
};
