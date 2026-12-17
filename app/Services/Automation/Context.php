<?php
declare(strict_types=1);

namespace App\Services\Automation;

use App\Core\DB;
use App\Core\Tenant;
use App\Services\Conditions;

/** Loads workflow subjects (lead/deal/task/contact), resolves condition fields and merge tags. */
final class Context
{
    public static function load(string $type, int $id): ?array
    {
        $org = Tenant::id();
        return match ($type) {
            'lead' => DB::first(
                'SELECT l.*, s.name AS status_name, src.name AS source_name, u.name AS owner_name, u.email AS owner_email, p.name AS product_name
                 FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id LEFT JOIN lead_sources src ON src.id = l.source_id
                 LEFT JOIN users u ON u.id = l.owner_id LEFT JOIN products p ON p.id = l.product_id
                 WHERE l.id = ? AND l.organization_id = ? AND l.deleted_at IS NULL',
                [$id, $org]
            ),
            'deal' => DB::first(
                'SELECT d.*, st.name AS stage_name, pl.name AS pipeline_name, u.name AS owner_name, u.email AS owner_email,
                        c.email AS email, c.phone AS phone, CONCAT_WS(" ", c.first_name, c.last_name) AS contact_name
                 FROM deals d JOIN pipeline_stages st ON st.id = d.stage_id JOIN pipelines pl ON pl.id = d.pipeline_id
                 LEFT JOIN users u ON u.id = d.owner_id LEFT JOIN contacts c ON c.id = d.contact_id
                 WHERE d.id = ? AND d.organization_id = ? AND d.deleted_at IS NULL',
                [$id, $org]
            ),
            'task' => DB::first(
                'SELECT t.*, t.assigned_to AS owner_id, u.name AS owner_name, u.email AS owner_email FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to
                 WHERE t.id = ? AND t.organization_id = ?',
                [$id, $org]
            ),
            'contact' => DB::first(
                'SELECT c.*, CONCAT_WS(" ", c.first_name, c.last_name) AS full_name, u.name AS owner_name, u.email AS owner_email
                 FROM contacts c LEFT JOIN users u ON u.id = c.owner_id WHERE c.id = ? AND c.organization_id = ? AND c.deleted_at IS NULL',
                [$id, $org]
            ),
            default => null,
        };
    }

    public static function fieldValue(string $type, array $subject, string $field): mixed
    {
        if ($type === 'lead') {
            return Conditions::leadValue($subject, $field);
        }
        return match ($field) {
            'stage' => $subject['stage_id'] ?? null,
            'pipeline' => $subject['pipeline_id'] ?? null,
            'owner' => $subject['owner_id'] ?? null,
            default => $subject[$field] ?? null,
        };
    }

    /** Replace {{lead.full_name}} style tags. Values are escaped when $html is true. */
    public static function render(string $template, string $type, array $subject, bool $html = false): string
    {
        $org = Tenant::org();
        $custom = is_array($subject['custom'] ?? null) ? $subject['custom'] : (json_decode((string) ($subject['custom'] ?? ''), true) ?: []);
        $vars = [
            'org.name' => $org['custom_crm_name'] ?: $org['name'],
            'org.phone' => $org['phone'] ?? '',
            'org.email' => $org['email'] ?? '',
        ];
        $since = $subject['assigned_at'] ?? $subject['created_at'] ?? null;
        $base = [
            'id' => $subject['id'] ?? '', 'full_name' => $subject['full_name'] ?? $subject['contact_name'] ?? '', 'first_name' => $subject['first_name'] ?? '',
            'email' => $subject['email'] ?? '', 'phone' => $subject['phone'] ?? '', 'status' => $subject['status_name'] ?? '',
            'source' => $subject['source_name'] ?? '', 'owner_name' => $subject['owner_name'] ?? 'Unassigned', 'company_name' => $subject['company_name'] ?? '',
            'city' => $subject['city'] ?? '', 'product' => $subject['product_name'] ?? '', 'meta_campaign_name' => $subject['meta_campaign_name'] ?? '',
            'meta_form_id' => $subject['meta_form_id'] ?? '', 'platform' => ['fb' => 'Facebook', 'ig' => 'Instagram'][$subject['meta_platform'] ?? ''] ?? '',
            'title' => $subject['title'] ?? '', 'value' => isset($subject['value']) ? money($subject['value']) : '', 'stage' => $subject['stage_name'] ?? '',
            'pipeline' => $subject['pipeline_name'] ?? '', 'due_at' => isset($subject['due_at']) ? fmt_datetime($subject['due_at']) : '',
            'age' => $since ? trim(str_replace(' ago', '', time_ago($since))) : '',
            'url' => url('/' . ($type === 'task' ? 'tasks' : $type . 's') . '/' . ($subject['id'] ?? '')),
        ];
        foreach ($base as $k => $v) {
            $vars["$type.$k"] = (string) $v;
        }
        foreach ($custom as $k => $v) {
            $vars["$type.custom.$k"] = is_array($v) ? implode(', ', $v) : (string) $v;
        }
        return preg_replace_callback('/\{\{\s*([a-z_.]+)\s*\}\}/i', function ($m) use ($vars, $html) {
            $v = $vars[strtolower($m[1])] ?? '';
            return $html ? e($v) : $v;
        }, $template);
    }

    public const MERGE_TAGS = [
        '{{lead.full_name}}', '{{lead.first_name}}', '{{lead.email}}', '{{lead.phone}}', '{{lead.status}}', '{{lead.source}}', '{{lead.owner_name}}',
        '{{lead.company_name}}', '{{lead.city}}', '{{lead.product}}', '{{lead.meta_campaign_name}}', '{{lead.platform}}', '{{lead.age}}', '{{lead.url}}',
        '{{lead.custom.<field_key>}}', '{{deal.title}}', '{{deal.value}}', '{{deal.stage}}', '{{task.title}}', '{{task.due_at}}', '{{org.name}}', '{{org.phone}}',
    ];
}
