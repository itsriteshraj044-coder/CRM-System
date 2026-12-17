<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Rule-based validation: ['email' => 'required|email|max:190', 'status' => 'in:a,b'].
 * Returns cleaned data containing only validated keys.
 */
final class Validator
{
    public static function validate(array $input, array $rules, array $labels = []): array
    {
        $errors = [];
        $clean = [];
        foreach ($rules as $field => $ruleSet) {
            $rulesArr = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $value = $input[$field] ?? null;
            if (is_string($value)) {
                $value = trim($value);
            }
            $label = $labels[$field] ?? ucfirst(str_replace(['_id', '_'], ['', ' '], $field));
            $nullable = in_array('nullable', $rulesArr, true);
            $empty = $value === null || $value === '' || $value === [];

            if (in_array('required', $rulesArr, true) && $empty) {
                $errors[$field] = "$label is required.";
                continue;
            }
            if ($empty) {
                if (in_array('boolean', $rulesArr, true)) {
                    $clean[$field] = 0;
                } elseif (array_key_exists($field, $input) || $nullable) {
                    $clean[$field] = in_array('array', $rulesArr, true) ? [] : null;
                }
                continue;
            }
            foreach ($rulesArr as $rule) {
                [$name, $param] = array_pad(explode(':', $rule, 2), 2, null);
                $err = self::check($name, $param, $value, $label, $input, $field);
                if ($err) {
                    $errors[$field] = $err;
                    break;
                }
            }
            if (!isset($errors[$field])) {
                $clean[$field] = match (true) {
                    in_array('integer', $rulesArr, true) => (int) $value,
                    in_array('numeric', $rulesArr, true) => (float) $value,
                    in_array('boolean', $rulesArr, true) => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 1 : 0,
                    in_array('email', $rulesArr, true) => strtolower((string) $value),
                    default => $value,
                };
            }
        }
        if ($errors) {
            throw new ValidationException($errors, $input);
        }
        return $clean;
    }

    private static function check(string $name, ?string $param, mixed $value, string $label, array $input, string $field): ?string
    {
        $str = is_scalar($value) ? (string) $value : '';
        return match ($name) {
            'required', 'nullable', 'sometimes', 'trim' => null,
            'string' => is_scalar($value) ? null : "$label must be text.",
            'array' => is_array($value) ? null : "$label must be a list.",
            'email' => filter_var($str, FILTER_VALIDATE_EMAIL) ? null : "$label must be a valid email address.",
            'url' => filter_var($str, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $str) ? null : "$label must be a valid URL (http/https).",
            'integer' => filter_var($str, FILTER_VALIDATE_INT) !== false ? null : "$label must be a whole number.",
            'numeric' => is_numeric($str) ? null : "$label must be a number.",
            'boolean' => null,
            'date' => strtotime($str) !== false ? null : "$label must be a valid date.",
            'min' => (is_numeric($value) && !is_string($value) ? $value < (float) $param : mb_strlen($str) < (int) $param)
                ? "$label must be at least $param" . (is_numeric($value) && !is_string($value) ? '.' : ' characters.') : null,
            'max' => mb_strlen($str) > (int) $param ? "$label may not exceed $param characters." : null,
            'minval' => (float) $str < (float) $param ? "$label must be at least $param." : null,
            'maxval' => (float) $str > (float) $param ? "$label may not be greater than $param." : null,
            'in' => in_array($str, explode(',', (string) $param), true) ? null : "$label has an invalid value.",
            'phone' => preg_match('/^\+?[0-9 ()\-.]{5,25}$/', $str) ? null : "$label must be a valid phone number.",
            'slug' => preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $str) ? null : "$label may only contain lowercase letters, numbers and dashes.",
            'color' => preg_match('/^#[0-9a-fA-F]{6}$/', $str) ? null : "$label must be a hex colour like #4f46e5.",
            'confirmed' => ($input[$param ?: $field . '_confirmation'] ?? null) === $value ? null : "$label confirmation does not match.",
            'password' => (mb_strlen($str) >= 8 && preg_match('/[A-Za-z]/', $str) && preg_match('/\d/', $str)) ? null : "$label must be at least 8 characters and contain letters and numbers.",
            'regex' => preg_match((string) $param, $str) ? null : "$label format is invalid.",
            default => throw new \InvalidArgumentException("Unknown validation rule $name"),
        };
    }
}
