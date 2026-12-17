<?php
declare(strict_types=1);

namespace App\Services\Templates;

use App\Core\DB;
use App\Core\Settings;
use App\Core\Tenant;

/**
 * Applies an industry template configuration to an organization (additive / idempotent):
 * statuses, sources, pipelines, custom fields, products, dashboard widgets, reports, workflows.
 */
final class TemplateApplier
{
    /** Sources the integrations rely on – always present and flagged as system. */
    public const SYSTEM_SOURCES = [
        'facebook-ads' => ['Facebook Ads', '#1877f2'], 'instagram-ads' => ['Instagram Ads', '#e1306c'],
        'manual-entry' => ['Manual Entry', '#64748b'], 'csv-import' => ['CSV Import', '#0ea5e9'],
        'api' => ['API', '#14b8a6'], 'website' => ['Website', '#6366f1'],
    ];

    public static function apply(int $orgId, array $config, ?int $templateId = null): array
    {
        return Tenant::run($orgId, function () use ($orgId, $config, $templateId) {
            return DB::transaction(function () use ($orgId, $config, $templateId) {
                $now = DB::now();
                $summary = ['statuses' => 0, 'sources' => 0, 'pipelines' => 0, 'fields' => 0, 'products' => 0, 'workflows' => 0];

                // Lead statuses
                $hasDefault = (bool) DB::value('SELECT COUNT(*) FROM lead_statuses WHERE organization_id = ? AND is_default = 1', [$orgId]);
                $sort = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) FROM lead_statuses WHERE organization_id = ?', [$orgId]);
                foreach ($config['statuses'] ?? [] as $s) {
                    [$name, $color] = $s;
                    $flags = $s[2] ?? [];
                    $slug = slugify($name);
                    if (DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? AND slug = ?', [$orgId, $slug])) {
                        continue;
                    }
                    $isDefault = !empty($flags['default']) && !$hasDefault;
                    $hasDefault = $hasDefault || $isDefault;
                    DB::insert('lead_statuses', [
                        'organization_id' => $orgId, 'name' => $name, 'slug' => $slug, 'color' => $color, 'sort_order' => ++$sort,
                        'is_default' => $isDefault ? 1 : 0, 'is_won' => !empty($flags['won']) ? 1 : 0, 'is_lost' => !empty($flags['lost']) ? 1 : 0,
                        'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $summary['statuses']++;
                }

                // Lead sources (system sources always ensured)
                $sort = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) FROM lead_sources WHERE organization_id = ?', [$orgId]);
                $palette = ['#1877f2', '#e1306c', '#6366f1', '#10b981', '#f59e0b', '#0ea5e9', '#8b5cf6', '#ef4444', '#14b8a6', '#64748b', '#ec4899', '#84cc16'];
                $sources = [];
                foreach (self::SYSTEM_SOURCES as $slug => [$name, $color]) {
                    $sources[$slug] = [$name, $color, 1];
                }
                foreach ($config['sources'] ?? [] as $i => $name) {
                    $slug = slugify($name);
                    $sources[$slug] ??= [$name, $palette[$i % count($palette)], 0];
                }
                foreach ($sources as $slug => [$name, $color, $system]) {
                    if (DB::value('SELECT id FROM lead_sources WHERE organization_id = ? AND slug = ?', [$orgId, $slug])) {
                        continue;
                    }
                    DB::insert('lead_sources', [
                        'organization_id' => $orgId, 'name' => $name, 'slug' => $slug, 'color' => $color, 'is_system' => $system,
                        'sort_order' => ++$sort, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $summary['sources']++;
                }

                // Pipelines & stages
                $hasDefaultPipeline = (bool) DB::value('SELECT COUNT(*) FROM pipelines WHERE organization_id = ? AND is_default = 1', [$orgId]);
                foreach ($config['pipelines'] ?? [['name' => 'Sales Pipeline', 'stages' => [['Qualification', 10], ['Needs Analysis', 30], ['Proposal', 60], ['Negotiation', 80], ['Won', 100, 'won'], ['Lost', 0, 'lost']]]] as $pi => $p) {
                    if (DB::value('SELECT id FROM pipelines WHERE organization_id = ? AND name = ?', [$orgId, $p['name']])) {
                        continue;
                    }
                    $pid = DB::insert('pipelines', [
                        'organization_id' => $orgId, 'name' => $p['name'], 'is_default' => !$hasDefaultPipeline ? 1 : 0,
                        'sort_order' => $pi, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $hasDefaultPipeline = true;
                    $colors = ['#3b82f6', '#06b6d4', '#8b5cf6', '#a855f7', '#ec4899', '#f59e0b', '#10b981', '#ef4444'];
                    foreach ($p['stages'] as $si => $st) {
                        $flag = $st[2] ?? null;
                        DB::insert('pipeline_stages', [
                            'organization_id' => $orgId, 'pipeline_id' => $pid, 'name' => $st[0], 'probability' => (int) $st[1],
                            'color' => $flag === 'won' ? '#10b981' : ($flag === 'lost' ? '#ef4444' : $colors[$si % 6]),
                            'sort_order' => $si, 'is_won' => $flag === 'won' ? 1 : 0, 'is_lost' => $flag === 'lost' ? 1 : 0,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                    }
                    $summary['pipelines']++;
                }

                // Custom fields
                foreach ($config['custom_fields'] ?? [] as $entity => $fields) {
                    foreach ($fields as $i => $f) {
                        [$label, $key, $type] = $f;
                        if (DB::value('SELECT id FROM custom_fields WHERE organization_id = ? AND entity = ? AND field_key = ?', [$orgId, $entity, $key])) {
                            continue;
                        }
                        DB::insert('custom_fields', [
                            'organization_id' => $orgId, 'entity' => $entity, 'label' => $label, 'field_key' => $key, 'type' => $type,
                            'options' => isset($f[3]) ? $f[3] : null, 'is_required' => 0, 'show_in_list' => $i < 2 ? 1 : 0, 'sort_order' => $i,
                            'created_at' => $now, 'updated_at' => $now,
                        ]);
                        $summary['fields']++;
                    }
                }

                // Products / services
                foreach ($config['products'] ?? [] as $prod) {
                    [$name, $category] = $prod + [1 => null];
                    if (DB::value('SELECT id FROM products WHERE organization_id = ? AND name = ?', [$orgId, $name])) {
                        continue;
                    }
                    DB::insert('products', ['organization_id' => $orgId, 'name' => $name, 'category' => $category, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now]);
                    $summary['products']++;
                }

                if (!empty($config['widgets'])) {
                    Settings::setOrg('dashboard.widgets', array_values($config['widgets']), $orgId);
                }
                if (!empty($config['reports'])) {
                    Settings::setOrg('reports.enabled', array_values($config['reports']), $orgId);
                }

                // Starter workflows (created inactive-safe: they only use in-app notifications by default)
                foreach ($config['workflows'] ?? [] as $wf) {
                    if (DB::value('SELECT id FROM automation_workflows WHERE organization_id = ? AND name = ?', [$orgId, $wf['name']])) {
                        continue;
                    }
                    DB::insert('automation_workflows', [
                        'organization_id' => $orgId, 'name' => $wf['name'], 'description' => $wf['description'] ?? 'Installed from industry template',
                        'trigger_event' => $wf['trigger'], 'trigger_config' => $wf['trigger_config'] ?? [],
                        'conditions' => self::resolveRefs($orgId, $wf['conditions'] ?? []), 'actions' => self::resolveRefs($orgId, $wf['actions'] ?? []),
                        'is_active' => 1, 'created_at' => $now, 'updated_at' => $now,
                    ]);
                    $summary['workflows']++;
                }

                if ($templateId) {
                    DB::update('organizations', ['industry_template_id' => $templateId, 'updated_at' => $now], ['id' => $orgId]);
                }
                return $summary;
            });
        });
    }

    /** Replace "status:<slug>" / "status:won" / "status:lost" references with ids. */
    private static function resolveRefs(int $orgId, array $items): array
    {
        array_walk_recursive($items, function (&$v) use ($orgId) {
            if (is_string($v) && str_starts_with($v, 'status:')) {
                $slug = substr($v, 7);
                $id = match ($slug) {
                    'won' => DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? AND is_won = 1 ORDER BY sort_order LIMIT 1', [$orgId]),
                    'lost' => DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? AND is_lost = 1 ORDER BY sort_order LIMIT 1', [$orgId]),
                    default => DB::value('SELECT id FROM lead_statuses WHERE organization_id = ? AND slug = ?', [$orgId, $slug]),
                };
                $v = $id ? (string) $id : $v;
            }
        });
        return $items;
    }

    /** Default configuration used when an organization is created without a template. */
    public static function genericConfig(): array
    {
        $re = require BASE_PATH . '/config/industries.php';
        $cfg = $re['b2b-sales'];
        $cfg['custom_fields'] = [];
        $cfg['pipelines'] = [['name' => 'Sales Pipeline', 'stages' => [['Qualification', 10], ['Needs Analysis', 30], ['Proposal', 60], ['Negotiation', 80], ['Won', 100, 'won'], ['Lost', 0, 'lost']]]];
        return $cfg;
    }
}
