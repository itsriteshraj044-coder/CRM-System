<?php
declare(strict_types=1);

namespace App\Services;

/**
 * Evaluates rule conditions ([{field, operator, value}], all must match) against a record.
 * Shared by lead-assignment rules and automation workflows.
 */
final class Conditions
{
    public const OPERATORS = [
        'equals' => 'is', 'not_equals' => 'is not', 'contains' => 'contains', 'not_contains' => 'does not contain',
        'in' => 'is one of (comma separated)', 'starts_with' => 'starts with', 'gt' => 'greater than', 'lt' => 'less than',
        'is_empty' => 'is empty', 'not_empty' => 'is not empty',
    ];

    /** Lead fields available for conditions: key => label */
    public const LEAD_FIELDS = [
        'source' => 'Lead source', 'status' => 'Lead status', 'platform' => 'Meta platform (fb / ig)', 'campaign_id' => 'Meta campaign ID',
        'campaign_name' => 'Meta campaign name', 'adset_name' => 'Meta ad set name', 'ad_name' => 'Meta ad name', 'form_id' => 'Meta form ID',
        'page_id' => 'Facebook page ID', 'city' => 'City', 'state' => 'State / region', 'country' => 'Country', 'postal_code' => 'Postal code',
        'product' => 'Product / service', 'priority' => 'Priority', 'score' => 'Lead score', 'value' => 'Lead value', 'email' => 'Email',
        'phone' => 'Phone', 'company_name' => 'Company', 'owner' => 'Owner (user id)', 'team' => 'Team (id)',
    ];

    /** Map condition field key → lead column. Custom fields use "custom.<key>". */
    public static function leadValue(array $lead, string $field): mixed
    {
        if (str_starts_with($field, 'custom.')) {
            $custom = is_array($lead['custom'] ?? null) ? $lead['custom'] : (json_decode((string) ($lead['custom'] ?? ''), true) ?: []);
            return $custom[substr($field, 7)] ?? null;
        }
        return match ($field) {
            'source' => $lead['source_id'] ?? null,
            'status' => $lead['status_id'] ?? null,
            'platform' => $lead['meta_platform'] ?? null,
            'campaign_id' => $lead['meta_campaign_id'] ?? null,
            'campaign_name' => $lead['meta_campaign_name'] ?? null,
            'adset_name' => $lead['meta_adset_name'] ?? null,
            'ad_name' => $lead['meta_ad_name'] ?? null,
            'form_id' => $lead['meta_form_id'] ?? null,
            'page_id' => $lead['meta_page_id'] ?? null,
            'product' => $lead['product_id'] ?? null,
            'owner' => $lead['owner_id'] ?? null,
            'team' => $lead['team_id'] ?? null,
            default => $lead[$field] ?? null,
        };
    }

    public static function matchAll(array $conditions, callable $resolver): bool
    {
        foreach ($conditions as $c) {
            if (empty($c['field']) || empty($c['operator'])) {
                continue;
            }
            if (!self::match($resolver($c['field']), (string) $c['operator'], $c['value'] ?? '')) {
                return false;
            }
        }
        return true;
    }

    public static function match(mixed $actual, string $op, mixed $expected): bool
    {
        $a = is_array($actual) ? implode(',', $actual) : mb_strtolower(trim((string) $actual));
        $e = is_array($expected) ? '' : mb_strtolower(trim((string) $expected));
        return match ($op) {
            'equals' => $a === $e,
            'not_equals' => $a !== $e,
            'contains' => $e !== '' && str_contains($a, $e),
            'not_contains' => $e === '' || !str_contains($a, $e),
            'starts_with' => $e !== '' && str_starts_with($a, $e),
            'in' => in_array($a, array_map(fn ($x) => mb_strtolower(trim($x)), is_array($expected) ? $expected : explode(',', (string) $expected)), true),
            'gt' => is_numeric($a) && is_numeric($e) && (float) $a > (float) $e,
            'lt' => is_numeric($a) && is_numeric($e) && (float) $a < (float) $e,
            'is_empty' => $a === '',
            'not_empty' => $a !== '',
            default => false,
        };
    }
}
