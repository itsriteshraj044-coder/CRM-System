<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\Audit;
use App\Services\Automation\Automation;
use App\Services\CustomFields;
use App\Services\DashboardWidgets;

/** Industry templates: reusable CRM configurations assignable to organizations. */
final class TemplateController extends AdminController
{
    public function index(Request $request): Response
    {
        $templates = DB::select('SELECT t.*, (SELECT COUNT(*) FROM organizations o WHERE o.industry_template_id = t.id AND o.deleted_at IS NULL) AS orgs_count FROM industry_templates t ORDER BY t.is_system DESC, t.name');
        foreach ($templates as &$t) {
            $t['config'] = json_decode((string) $t['config'], true) ?: [];
        }
        return $this->view('admin/templates/index', ['title' => 'Industry templates', 'templates' => $templates]);
    }

    public function create(Request $request): Response
    {
        $blank = ['statuses' => [['New', '#3b82f6', ['default' => true]], ['Contacted', '#06b6d4'], ['Qualified', '#8b5cf6'], ['Converted', '#10b981', ['won' => true]], ['Lost', '#ef4444', ['lost' => true]]],
            'sources' => ['Website', 'Referral'], 'pipelines' => [['name' => 'Sales Pipeline', 'stages' => [['Qualification', 10], ['Proposal', 50], ['Won', 100, 'won'], ['Lost', 0, 'lost']]]],
            'custom_fields' => ['lead' => []], 'products' => [], 'widgets' => DashboardWidgets::DEFAULT, 'workflows' => [], 'reports' => []];
        return $this->view('admin/templates/form', ['title' => 'New template', 'tpl' => ['name' => '', 'slug' => '', 'description' => '', 'icon' => 'layout-template', 'is_active' => 1], 'json' => json_encode($blank, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    public function edit(Request $request, int $id): Response
    {
        $tpl = $this->find($id);
        $json = json_encode(json_decode((string) $tpl['config'], true) ?: [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $this->view('admin/templates/form', ['title' => 'Edit template', 'tpl' => $tpl, 'json' => $json]);
    }

    private function find(int $id): array
    {
        return DB::first('SELECT * FROM industry_templates WHERE id = ?', [$id]) ?? throw new HttpException(404, 'Template not found.');
    }

    /** Validate the structure of a template configuration. Returns [config, errors]. */
    public static function validateConfig(mixed $cfg): array
    {
        $errors = [];
        if (!is_array($cfg)) {
            return [[], ['config' => 'Configuration must be a JSON object.']];
        }
        $allowed = ['statuses', 'sources', 'pipelines', 'custom_fields', 'products', 'widgets', 'workflows', 'reports'];
        foreach (array_keys($cfg) as $k) {
            if (!in_array($k, $allowed, true)) {
                $errors[] = "Unknown key \"$k\". Allowed: " . implode(', ', $allowed) . '.';
            }
        }
        foreach ((array) ($cfg['statuses'] ?? []) as $i => $s) {
            if (!is_array($s) || !is_string($s[0] ?? null) || !preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($s[1] ?? ''))) {
                $errors[] = "statuses[$i] must be [\"Name\", \"#hex\", {\"default\"|\"won\"|\"lost\": true}].";
            }
        }
        foreach ((array) ($cfg['sources'] ?? []) as $i => $s) {
            if (!is_string($s) || trim($s) === '') {
                $errors[] = "sources[$i] must be a non-empty string.";
            }
        }
        foreach ((array) ($cfg['pipelines'] ?? []) as $i => $p) {
            if (!is_array($p) || empty($p['name']) || !is_array($p['stages'] ?? null) || !$p['stages']) {
                $errors[] = "pipelines[$i] needs a name and a non-empty stages list.";
                continue;
            }
            foreach ($p['stages'] as $j => $st) {
                if (!is_array($st) || !is_string($st[0] ?? null) || !is_numeric($st[1] ?? null) || $st[1] < 0 || $st[1] > 100 || (isset($st[2]) && !in_array($st[2], ['won', 'lost'], true))) {
                    $errors[] = "pipelines[$i].stages[$j] must be [\"Name\", probability 0-100, optional \"won\"/\"lost\"].";
                }
            }
        }
        foreach ((array) ($cfg['custom_fields'] ?? []) as $entity => $fields) {
            if (!array_key_exists($entity, CustomFields::ENTITIES)) {
                $errors[] = "custom_fields.$entity: entity must be one of " . implode(', ', array_keys(CustomFields::ENTITIES)) . '.';
                continue;
            }
            foreach ((array) $fields as $j => $f) {
                if (!is_array($f) || !is_string($f[0] ?? null) || !preg_match('/^[a-z][a-z0-9_]{0,79}$/', (string) ($f[1] ?? '')) || !array_key_exists($f[2] ?? '', CustomFields::TYPES)) {
                    $errors[] = "custom_fields.$entity[$j] must be [\"Label\", \"field_key\", \"type\", [options]] with a valid type.";
                } elseif (in_array($f[2], ['select', 'multiselect'], true) && (!is_array($f[3] ?? null) || !$f[3])) {
                    $errors[] = "custom_fields.$entity[$j] ({$f[2]}) needs an options list.";
                }
            }
        }
        foreach ((array) ($cfg['products'] ?? []) as $i => $p) {
            if (!is_array($p) || !is_string($p[0] ?? null)) {
                $errors[] = "products[$i] must be [\"Name\", \"Category\"].";
            }
        }
        foreach ((array) ($cfg['widgets'] ?? []) as $w) {
            if (!isset(DashboardWidgets::WIDGETS[$w])) {
                $errors[] = "Unknown widget \"$w\".";
            }
        }
        foreach ((array) ($cfg['workflows'] ?? []) as $i => $w) {
            if (!is_array($w) || empty($w['name']) || !isset(Automation::TRIGGERS[$w['trigger'] ?? ''])) {
                $errors[] = "workflows[$i] needs a name and a valid trigger.";
                continue;
            }
            foreach ((array) ($w['actions'] ?? []) as $a) {
                if (!isset(Automation::ACTIONS[$a['type'] ?? ''])) {
                    $errors[] = "workflows[$i] has an unknown action type \"" . ($a['type'] ?? '') . '".';
                }
            }
        }
        return [$cfg, $errors ? ['config' => implode(' ', array_slice($errors, 0, 6))] : []];
    }

    private function data(Request $request, ?int $id = null): array
    {
        $data = $this->validate($request, ['name' => 'required|max:120', 'slug' => 'required|slug|max:120', 'description' => 'nullable|max:500', 'icon' => 'nullable|regex:/^[a-z0-9-]{1,60}$/', 'is_active' => 'boolean']);
        if (DB::value('SELECT id FROM industry_templates WHERE slug = ? AND id <> ?', [$data['slug'], $id ?? 0])) {
            throw new ValidationException(['slug' => 'Slug already used.'], $request->all());
        }
        $raw = (string) $request->input('config', '');
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new ValidationException(['config' => 'Invalid JSON: ' . json_last_error_msg()], $request->all());
        }
        [$cfg, $errors] = self::validateConfig($decoded);
        if ($errors) {
            throw new ValidationException($errors, $request->all());
        }
        $data['config'] = $cfg;
        $data['icon'] = $data['icon'] ?: 'layout-template';
        $data['updated_at'] = DB::now();
        return $data;
    }

    public function store(Request $request): Response
    {
        $data = $this->data($request);
        $data += ['is_system' => 0, 'created_at' => DB::now()];
        $id = DB::insert('industry_templates', $data);
        Audit::log('template.created', 'industry_template', $id, 'Created template ' . $data['name']);
        return $this->redirect('/admin/templates', 'Template created.');
    }

    public function update(Request $request, int $id): Response
    {
        $this->find($id);
        $data = $this->data($request, $id);
        DB::update('industry_templates', $data, ['id' => $id]);
        Audit::log('template.updated', 'industry_template', $id, 'Updated template ' . $data['name']);
        return $this->redirect('/admin/templates', 'Template saved. Apply it to organizations from their Customize tab.');
    }

    public function duplicate(Request $request, int $id): Response
    {
        $tpl = $this->find($id);
        $slug = $tpl['slug'] . '-copy';
        $i = 2;
        while (DB::value('SELECT id FROM industry_templates WHERE slug = ?', [$slug])) {
            $slug = $tpl['slug'] . '-copy-' . $i++;
        }
        $new = DB::insert('industry_templates', [
            'name' => $tpl['name'] . ' (copy)', 'slug' => $slug, 'description' => $tpl['description'], 'icon' => $tpl['icon'],
            'config' => $tpl['config'], 'is_active' => 1, 'is_system' => 0, 'created_at' => DB::now(), 'updated_at' => DB::now(),
        ]);
        Audit::log('template.cloned', 'industry_template', $new, 'Cloned template ' . $tpl['name']);
        return $this->redirect('/admin/templates/' . $new . '/edit', 'Template duplicated — customise it below.');
    }

    public function destroy(Request $request, int $id): Response
    {
        $tpl = $this->find($id);
        if ($tpl['is_system']) {
            return $this->redirect('/admin/templates', 'Built-in templates cannot be deleted (you can deactivate them).', 'error');
        }
        if (DB::value('SELECT COUNT(*) FROM organizations WHERE industry_template_id = ? AND deleted_at IS NULL', [$id])) {
            return $this->redirect('/admin/templates', 'This template is assigned to organizations and cannot be deleted.', 'error');
        }
        DB::delete('industry_templates', ['id' => $id]);
        Audit::log('template.deleted', 'industry_template', $id, 'Deleted template ' . $tpl['name']);
        return $this->redirect('/admin/templates', 'Template deleted.');
    }
}
