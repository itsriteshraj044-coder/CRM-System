<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Tenant;
use App\Core\ValidationException;

/** Per-organization custom fields for lead/contact/company/customer/deal (values stored in the record's `custom` JSON). */
final class CustomFields
{
    public const ENTITIES = ['lead' => 'Leads', 'contact' => 'Contacts', 'company' => 'Companies', 'customer' => 'Customers', 'deal' => 'Deals'];
    public const TYPES = [
        'text' => 'Short text', 'textarea' => 'Long text', 'number' => 'Number', 'currency' => 'Currency', 'email' => 'Email',
        'phone' => 'Phone', 'date' => 'Date', 'select' => 'Dropdown', 'multiselect' => 'Multi-select', 'checkbox' => 'Checkbox', 'url' => 'URL',
    ];

    private static array $cache = [];

    public static function for(string $entity): array
    {
        $key = Tenant::id() . ':' . $entity;
        if (!isset(self::$cache[$key])) {
            self::$cache[$key] = array_map(function ($f) {
                $f['options'] = $f['options'] ? (json_decode((string) $f['options'], true) ?: []) : [];
                return $f;
            }, DB::select('SELECT * FROM custom_fields WHERE organization_id = ? AND entity = ? ORDER BY sort_order, id', [Tenant::id(), $entity]));
        }
        return self::$cache[$key];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    /** Validate & normalise posted custom[...] values. Throws ValidationException. */
    public static function extract(string $entity, array $input, array $existing = []): array
    {
        $values = $existing;
        $errors = [];
        foreach (self::for($entity) as $f) {
            $k = $f['field_key'];
            if (!array_key_exists($k, $input) && $f['type'] !== 'checkbox' && $f['type'] !== 'multiselect') {
                if ($f['is_required'] && empty($existing[$k])) {
                    $errors["custom.$k"] = "{$f['label']} is required.";
                }
                continue;
            }
            $v = $input[$k] ?? null;
            if (is_string($v)) {
                $v = trim($v);
            }
            switch ($f['type']) {
                case 'checkbox':
                    $v = !empty($v) ? 1 : 0;
                    break;
                case 'multiselect':
                    $v = array_values(array_intersect((array) ($v ?? []), $f['options']));
                    break;
                case 'select':
                    if ($v !== '' && $v !== null && !in_array($v, $f['options'], true)) {
                        $errors["custom.$k"] = "{$f['label']} has an invalid option.";
                    }
                    break;
                case 'number':
                case 'currency':
                    if ($v !== '' && $v !== null && !is_numeric($v)) {
                        $errors["custom.$k"] = "{$f['label']} must be a number.";
                    }
                    $v = ($v === '' || $v === null) ? null : $v + 0;
                    break;
                case 'email':
                    if ($v && !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                        $errors["custom.$k"] = "{$f['label']} must be a valid email.";
                    }
                    break;
                case 'url':
                    if ($v && !preg_match('#^https?://#i', (string) $v)) {
                        $errors["custom.$k"] = "{$f['label']} must start with http:// or https://";
                    }
                    break;
                case 'date':
                    if ($v && strtotime((string) $v) === false) {
                        $errors["custom.$k"] = "{$f['label']} must be a date.";
                    }
                    break;
                default:
                    $v = is_scalar($v) ? mb_substr((string) $v, 0, 5000) : null;
            }
            if ($f['is_required'] && ($v === null || $v === '' || $v === [])) {
                $errors["custom.$k"] = "{$f['label']} is required.";
            }
            $values[$k] = $v;
        }
        if ($errors) {
            throw new ValidationException($errors, $input);
        }
        return $values;
    }

    /**
     * Lenient, non-throwing normalisation for values that arrive from untrusted bulk sources
     * (CSV/Excel import, Meta lead forms, public web forms). Unknown keys are dropped and values that
     * do not fit the field type are discarded instead of failing the whole record.
     */
    public static function sanitize(string $entity, array $input): array
    {
        $out = [];
        foreach (self::for($entity) as $f) {
            $k = $f['field_key'];
            if (!array_key_exists($k, $input)) {
                continue;
            }
            $v = $input[$k];
            if (is_string($v)) {
                $v = trim($v);
            }
            switch ($f['type']) {
                case 'checkbox':
                    $v = is_string($v) ? (in_array(strtolower($v), ['1', 'yes', 'y', 'true', 'on'], true) ? 1 : 0) : (!empty($v) ? 1 : 0);
                    break;
                case 'multiselect':
                    $list = is_array($v) ? $v : preg_split('/\s*[,;|]\s*/', (string) $v);
                    $v = [];
                    foreach ((array) $list as $item) {
                        foreach ($f['options'] as $opt) {
                            if (is_scalar($item) && strcasecmp((string) $item, (string) $opt) === 0) {
                                $v[] = $opt;
                            }
                        }
                    }
                    $v = array_values(array_unique($v));
                    break;
                case 'select':
                    $match = null;
                    foreach ($f['options'] as $opt) {
                        if (is_scalar($v) && strcasecmp((string) $v, (string) $opt) === 0) {
                            $match = $opt;
                        }
                    }
                    $v = $match;
                    break;
                case 'number':
                case 'currency':
                    $num = is_scalar($v) ? preg_replace('/[^\d.\-]/', '', (string) $v) : '';
                    $v = is_numeric($num) ? $num + 0 : null;
                    break;
                case 'email':
                    $v = is_string($v) && filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : null;
                    break;
                case 'url':
                    $v = is_string($v) && self::safeUrl($v) ? $v : null;
                    break;
                case 'date':
                    $v = is_string($v) && $v !== '' && strtotime($v) !== false ? gmdate('Y-m-d', strtotime($v)) : null;
                    break;
                default:
                    $v = is_scalar($v) ? mb_substr((string) $v, 0, 5000) : null;
            }
            if ($v !== null && $v !== '' && $v !== []) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    private static function safeUrl(string $url): bool
    {
        return (bool) preg_match('#^https?://[^\s<>"\']+$#i', $url);
    }

    /** HTML for a stored custom value. Every branch escapes — stored data may come from external sources. */
    public static function display(array $field, mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '—';
        }
        $text = is_array($value) ? implode(', ', array_map(fn ($x) => is_scalar($x) ? (string) $x : '', $value)) : (is_scalar($value) ? (string) $value : '');
        return match ($field['type']) {
            'checkbox' => $value ? 'Yes' : 'No',
            'multiselect' => e($text),
            'currency' => is_numeric($value) ? e(money($value)) : e($text),
            'date' => e(fmt_date($text)),
            'url' => self::safeUrl($text)
                ? '<a href="' . e($text) . '" target="_blank" rel="noopener noreferrer">' . e(str_limit($text, 40)) . '</a>'
                : e($text),
            'email' => filter_var($text, FILTER_VALIDATE_EMAIL)
                ? '<a href="mailto:' . e($text) . '">' . e($text) . '</a>'
                : e($text),
            default => nl2br(e($text)),
        };
    }
}
