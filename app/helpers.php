<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Config;
use App\Core\Csrf;
use App\Core\Session;
use App\Core\Tenant;

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function config(string $key, mixed $default = null): mixed
{
    return Config::get($key, $default);
}

/** True when $ref is this application's own URL (exact base or below it — not "https://crm.example.com.evil.net"). */
function is_own_url(string $ref): bool
{
    $base = rtrim((string) Config::get('app.url'), '/');
    return $ref === $base || str_starts_with($ref, $base . '/') || str_starts_with($ref, $base . '?');
}

/** A client-supplied "return to" value, accepted only as a local path ("/tasks?x=1"); anything else yields $fallback. */
function local_path(?string $to, string $fallback = '/'): string
{
    $to = (string) $to;
    return $to !== '' && $to[0] === '/' && !str_starts_with($to, '//') && !str_contains($to, chr(92)) && !preg_match('/[\x00-\x1f]/', $to) ? $to : $fallback;
}

function url(string $path = '/', array $query = []): string
{
    $base = Config::get('app.url');
    $u = $base . '/' . ltrim($path, '/');
    if ($path === '/' || $path === '') {
        $u = $base . '/';
    }
    return $u . ($query ? '?' . http_build_query($query) : '');
}

function asset(string $path): string
{
    $file = BASE_PATH . '/public/assets/' . ltrim($path, '/');
    $v = is_file($file) ? substr((string) filemtime($file), -6) : '1';
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

function route(string $name, array $params = []): string
{
    return $GLOBALS['router']->url($name, $params);
}

function has_route(string $name): bool
{
    return isset($GLOBALS['router']) && $GLOBALS['router']->has($name);
}

function csrf_field(): string
{
    return Csrf::field();
}

function csrf_token(): string
{
    return Csrf::token();
}

function method_field(string $method): string
{
    return '<input type="hidden" name="_method" value="' . e(strtoupper($method)) . '">';
}

function old(string $key, mixed $default = ''): mixed
{
    $old = Session::getFlash('_old', []);
    return $old[$key] ?? $default;
}

function errors(): array
{
    return Session::getFlash('_errors', []);
}

function error_for(string $field): string
{
    $err = errors()[$field] ?? null;
    return $err ? '<div class="field-error">' . e($err) . '</div>' : '';
}

function flash(string $type, string $message): void
{
    Session::flash('_alert', ['type' => $type, 'message' => $message]);
}

function can(string $permission): bool
{
    return Auth::can($permission);
}

function user(): ?array
{
    return Auth::user();
}

function icon(string $name, string $class = ''): string
{
    return '<i data-lucide="' . e($name) . '" class="icon ' . e($class) . '"></i>';
}

function now_utc(): string
{
    return gmdate('Y-m-d H:i:s');
}

/** Organization timezone for display. */
function org_tz(): string
{
    if (Tenant::has()) {
        $u = Auth::user();
        $prefs = $u && $u['preferences'] ? (json_decode((string) $u['preferences'], true) ?: []) : [];
        return $prefs['timezone'] ?? (Tenant::org()['timezone'] ?? 'UTC');
    }
    return 'UTC';
}

/** Convert a UTC DB datetime to the viewer's timezone and format it. */
function fmt_date(?string $utc, string $format = 'M d, Y'): string
{
    if (!$utc) {
        return '—';
    }
    try {
        $d = new DateTime($utc, new DateTimeZone('UTC'));
        $d->setTimezone(new DateTimeZone(org_tz()));
        return $d->format($format);
    } catch (Throwable) {
        return '—';
    }
}

function fmt_datetime(?string $utc): string
{
    return fmt_date($utc, 'M d, Y g:i A');
}

/** Convert a datetime-local value entered in the viewer's timezone to UTC for storage. */
function to_utc(?string $local): ?string
{
    if (!$local) {
        return null;
    }
    try {
        $d = new DateTime($local, new DateTimeZone(org_tz()));
        $d->setTimezone(new DateTimeZone('UTC'));
        return $d->format('Y-m-d H:i:s');
    } catch (Throwable) {
        return null;
    }
}

/** UTC -> value for <input type="datetime-local"> in viewer timezone. */
function to_local_input(?string $utc): string
{
    return $utc ? fmt_date($utc, 'Y-m-d\TH:i') : '';
}

function time_ago(?string $utc): string
{
    if (!$utc) {
        return '—';
    }
    $diff = time() - strtotime($utc . ' UTC');
    $future = $diff < 0;
    $diff = abs($diff);
    $out = match (true) {
        $diff < 60 => 'just now',
        $diff < 3600 => floor($diff / 60) . 'm',
        $diff < 86400 => floor($diff / 3600) . 'h',
        $diff < 604800 => floor($diff / 86400) . 'd',
        default => fmt_date($utc),
    };
    if ($out === 'just now' || $diff >= 604800) {
        return $out;
    }
    return $future ? "in $out" : "$out ago";
}

function money(mixed $amount, ?string $currency = null): string
{
    $currency ??= Tenant::has() ? (Tenant::org()['currency'] ?? 'USD') : 'USD';
    $symbols = ['USD' => '$', 'EUR' => '€', 'GBP' => '£', 'INR' => '₹', 'AED' => 'AED ', 'AUD' => 'A$', 'CAD' => 'C$', 'SGD' => 'S$', 'JPY' => '¥', 'SAR' => 'SAR ', 'ZAR' => 'R', 'NGN' => '₦', 'BRL' => 'R$'];
    $sym = $symbols[$currency] ?? $currency . ' ';
    return $sym . number_format((float) $amount, (float) $amount == floor((float) $amount) ? 0 : 2);
}

function slugify(string $text): string
{
    $text = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text) ?: $text), '-'));
    return $text !== '' ? $text : 'item';
}

function initials(?string $name): string
{
    $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
    $i = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $i .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $i ?: '?';
}

function str_limit(?string $s, int $len = 60): string
{
    $s = (string) $s;
    return mb_strlen($s) > $len ? mb_substr($s, 0, $len - 1) . '…' : $s;
}

function badge(string $text, string $color = '#64748b'): string
{
    return '<span class="badge" style="--badge:' . e($color) . '">' . e($text) . '</span>';
}

function json_attr(mixed $data): string
{
    return e(json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG));
}

function platform_name(): string
{
    return (string) App\Core\Settings::platform('branding.name', Config::get('app.name'));
}

function selected(mixed $a, mixed $b): string
{
    return (string) $a === (string) $b ? 'selected' : '';
}

function checked(mixed $v): string
{
    return $v ? 'checked' : '';
}

/** Build a query string preserving current filters. */
function qs(array $merge = []): string
{
    $q = array_merge(isset($GLOBALS['request']) ? $GLOBALS['request']->query : [], $merge);
    $q = array_filter($q, fn ($v) => $v !== null && $v !== '');
    return $q ? '?' . http_build_query($q) : '';
}
