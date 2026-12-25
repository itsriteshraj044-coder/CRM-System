<?php
declare(strict_types=1);

namespace App\Core;

/** Reference data: permission catalogue, default plans and built-in industry templates. */
final class Seeder
{
    public static function syncPermissions(): void
    {
        $labels = Config::get('modules.action_labels');
        foreach (Config::get('modules.permissions') as $module => [$label, $actions]) {
            foreach ($actions as $action) {
                DB::upsert('permissions', [
                    'module' => $module, 'action' => $action, 'key' => "$module.$action",
                    'label' => ($labels[$action] ?? ucfirst($action)) . ' ' . $label,
                ], ['module', 'action', 'label']);
            }
        }
    }

    public static function seedPlans(): void
    {
        if ((int) DB::value('SELECT COUNT(*) FROM plans') > 0) {
            return;
        }
        $all = array_keys(Config::get('modules.features'));
        $plans = [
            ['Starter', 'starter', 'For small teams getting organised.', 19, 190, 14, 3, 2000, 1024, 1, 3, 1,
                ['leads', 'contacts', 'companies', 'tasks', 'reports', 'meta_leads', 'email', 'import_export']],
            ['Growth', 'growth', 'For growing sales & marketing teams.', 49, 490, 14, 10, 20000, 5120, 5, 15, 3,
                ['leads', 'contacts', 'companies', 'customers', 'deals', 'tasks', 'products', 'reports', 'automation', 'meta_leads', 'email', 'whatsapp', 'sms', 'import_export', 'sales_docs', 'helpdesk', 'targets', 'campaigns', 'inbox', 'documents', 'projects', 'online_payments', 'portal']],
            ['Business', 'business', 'Advanced automation, API and unlimited pipelines.', 99, 990, 14, 30, 100000, 20480, 20, 50, null, $all],
            ['Enterprise', 'enterprise', 'Unlimited everything with priority support.', 249, 2490, 30, null, null, 102400, null, null, null, $all],
        ];
        foreach ($plans as $i => [$name, $slug, $desc, $m, $y, $trial, $users, $leads, $storage, $pages, $wf, $pipes, $mods]) {
            DB::insert('plans', [
                'name' => $name, 'slug' => $slug, 'description' => $desc, 'price_monthly' => $m, 'price_yearly' => $y,
                'currency' => 'USD', 'trial_days' => $trial, 'max_users' => $users, 'max_leads' => $leads, 'max_storage_mb' => $storage,
                'max_meta_pages' => $pages, 'max_workflows' => $wf, 'max_pipelines' => $pipes, 'modules' => $mods,
                'features' => [], 'is_active' => 1, 'is_public' => 1, 'sort_order' => $i, 'created_at' => DB::now(), 'updated_at' => DB::now(),
            ]);
        }
    }

    public static function seedTemplates(): void
    {
        foreach (Config::get('industries') as $slug => $tpl) {
            if (DB::value('SELECT id FROM industry_templates WHERE slug = ?', [$slug])) {
                continue;
            }
            $config = $tpl;
            unset($config['name'], $config['icon'], $config['description']);
            DB::insert('industry_templates', [
                'name' => $tpl['name'], 'slug' => $slug, 'description' => $tpl['description'], 'icon' => $tpl['icon'],
                'config' => $config, 'is_active' => 1, 'is_system' => 1, 'created_at' => DB::now(), 'updated_at' => DB::now(),
            ]);
        }
    }

    public static function seedPlatformDefaults(): void
    {
        $defaults = [
            'branding.name' => Config::get('app.name'),
            'branding.primary_color' => '#4f46e5',
            'meta.graph_version' => 'v24.0',
            'registration.enabled' => '0',
            'billing.grace_days' => '7',
            'billing.tax_percent' => '0',
        ];
        foreach ($defaults as $k => $v) {
            if (DB::value('SELECT COUNT(*) FROM platform_settings WHERE `key` = ?', [$k]) == 0) {
                Settings::setPlatform($k, $v);
            }
        }
        if (!Settings::platform('meta.webhook_verify_token')) {
            Settings::setPlatform('meta.webhook_verify_token', Crypto::randomToken(24), true);
        }
    }

    public static function all(): void
    {
        self::syncPermissions();
        self::seedPlans();
        self::seedTemplates();
        self::seedPlatformDefaults();
    }
}
