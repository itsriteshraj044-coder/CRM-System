<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Tenant;
use App\Services\Templates\TemplateApplier;

/** Creates a fully working organization CRM: org row, roles, admin user, subscription and industry setup. */
final class OrgProvisioner
{
    /**
     * @param array $data name, slug, email, phone, country, timezone, currency, plan_id, industry_template_id,
     *                    billing_cycle, admin_name, admin_email, admin_password
     * @return array{organization_id:int, admin_user_id:int}
     */
    public static function create(array $data): array
    {
        return DB::transaction(function () use ($data) {
            $now = DB::now();
            $plan = !empty($data['plan_id']) ? DB::first('SELECT * FROM plans WHERE id = ?', [(int) $data['plan_id']]) : null;
            $trialDays = $plan ? (int) $plan['trial_days'] : 0;
            $trialEnds = $trialDays > 0 ? gmdate('Y-m-d H:i:s', strtotime("+$trialDays days")) : null;

            $orgId = DB::insert('organizations', [
                'name' => $data['name'],
                'slug' => self::uniqueSlug($data['slug'] ?? $data['name']),
                'industry_template_id' => $data['industry_template_id'] ?? null,
                'plan_id' => $plan['id'] ?? null,
                'status' => $trialEnds ? 'trial' : 'active',
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'country' => $data['country'] ?? null,
                'timezone' => $data['timezone'] ?? 'UTC',
                'currency' => $data['currency'] ?? 'USD',
                'trial_ends_at' => $trialEnds,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $roleIds = self::createDefaultRoles($orgId);

            $adminId = DB::insert('users', [
                'organization_id' => $orgId,
                'role_id' => $roleIds['org-admin'],
                'name' => $data['admin_name'],
                'email' => strtolower($data['admin_email']),
                'password' => password_hash($data['admin_password'], PASSWORD_DEFAULT),
                'status' => 'active',
                'is_owner' => 1,
                'calendar_token' => Crypto::randomToken(24),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::update('organizations', ['owner_user_id' => $adminId], ['id' => $orgId]);

            if ($plan) {
                $cycle = ($data['billing_cycle'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
                DB::insert('subscriptions', [
                    'organization_id' => $orgId, 'plan_id' => $plan['id'], 'billing_cycle' => $cycle,
                    'status' => $trialEnds ? 'trialing' : 'active',
                    'amount' => $cycle === 'yearly' ? $plan['price_yearly'] : $plan['price_monthly'], 'currency' => $plan['currency'],
                    'trial_ends_at' => $trialEnds, 'current_period_start' => $now,
                    'current_period_end' => $trialEnds ?? gmdate('Y-m-d H:i:s', strtotime($cycle === 'yearly' ? '+1 year' : '+1 month')),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $config = null;
            if (!empty($data['industry_template_id'])) {
                $tpl = DB::first('SELECT config FROM industry_templates WHERE id = ?', [(int) $data['industry_template_id']]);
                $config = $tpl ? json_decode((string) $tpl['config'], true) : null;
            }
            TemplateApplier::apply($orgId, $config ?: TemplateApplier::genericConfig(), !empty($data['industry_template_id']) ? (int) $data['industry_template_id'] : null);

            return ['organization_id' => $orgId, 'admin_user_id' => $adminId];
        });
    }

    /** @return array<string,int> slug => role id */
    public static function createDefaultRoles(int $orgId): array
    {
        $now = DB::now();
        $perms = [];
        foreach (DB::select('SELECT id, `key` FROM permissions') as $p) {
            $perms[$p['key']] = (int) $p['id'];
        }
        $ids = [];
        foreach (Config::get('modules.default_roles') as $slug => [$name, $scope, $isAdmin, $grants]) {
            $existing = DB::value('SELECT id FROM roles WHERE organization_id = ? AND slug = ?', [$orgId, $slug]);
            if ($existing) {
                $ids[$slug] = (int) $existing;
                continue;
            }
            $rid = DB::insert('roles', [
                'organization_id' => $orgId, 'name' => $name, 'slug' => $slug, 'data_scope' => $scope,
                'is_admin' => $isAdmin ? 1 : 0, 'is_system' => 1, 'created_at' => $now, 'updated_at' => $now,
                'description' => $isAdmin ? 'Full access to this organization (never platform access).' : null,
            ]);
            $ids[$slug] = $rid;
            foreach (self::expandGrants($grants, $perms) as $pid) {
                DB::insert('role_permissions', ['role_id' => $rid, 'permission_id' => $pid]);
            }
        }
        return $ids;
    }

    /** Expand ['leads.*', 'tasks.view', '*'] into permission ids. */
    public static function expandGrants(array $grants, array $perms): array
    {
        $out = [];
        foreach ($grants as $g) {
            foreach ($perms as $key => $id) {
                if ($g === '*' || $g === $key || (str_ends_with($g, '.*') && str_starts_with($key, substr($g, 0, -1)))) {
                    $out[$id] = $id;
                }
            }
        }
        return array_values($out);
    }

    public static function uniqueSlug(string $base): string
    {
        $slug = slugify($base);
        $candidate = $slug;
        $i = 2;
        while (DB::value('SELECT id FROM organizations WHERE slug = ?', [$candidate])) {
            $candidate = $slug . '-' . $i++;
        }
        return $candidate;
    }
}
