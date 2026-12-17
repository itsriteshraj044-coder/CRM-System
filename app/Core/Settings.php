<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Key/value settings at two levels:
 *  - platform (platform_settings)       : Settings::platform('meta.app_id')
 *  - organization (organization_settings): Settings::org('branding.primary_color')
 * Secret keys are stored encrypted (is_encrypted = 1).
 */
final class Settings
{
    private static ?array $platform = null;
    private static array $org = [];

    public static function platform(string $key, mixed $default = null): mixed
    {
        if (self::$platform === null) {
            self::$platform = [];
            try {
                foreach (DB::select('SELECT `key`, `value`, is_encrypted FROM platform_settings') as $r) {
                    self::$platform[$r['key']] = $r;
                }
            } catch (\PDOException) {
                // not installed yet
            }
        }
        if (!isset(self::$platform[$key])) {
            return $default;
        }
        $r = self::$platform[$key];
        $v = $r['is_encrypted'] ? Crypto::decrypt($r['value']) : $r['value'];
        return $v === null || $v === '' ? $default : self::decode($v);
    }

    public static function setPlatform(string $key, mixed $value, bool $encrypt = false): void
    {
        $stored = is_array($value) ? json_encode($value) : (string) $value;
        if ($encrypt && $stored !== '') {
            $stored = Crypto::encrypt($stored);
        }
        DB::upsert('platform_settings', ['key' => $key, 'value' => $stored, 'is_encrypted' => $encrypt ? 1 : 0, 'updated_at' => DB::now()], ['value', 'is_encrypted', 'updated_at']);
        self::$platform = null;
    }

    public static function org(string $key, mixed $default = null, ?int $orgId = null): mixed
    {
        $orgId ??= Tenant::id();
        if (!isset(self::$org[$orgId])) {
            self::$org[$orgId] = [];
            foreach (DB::select('SELECT `key`, `value`, is_encrypted FROM organization_settings WHERE organization_id = ?', [$orgId]) as $r) {
                self::$org[$orgId][$r['key']] = $r;
            }
        }
        if (!isset(self::$org[$orgId][$key])) {
            return $default;
        }
        $r = self::$org[$orgId][$key];
        $v = $r['is_encrypted'] ? Crypto::decrypt($r['value']) : $r['value'];
        return $v === null || $v === '' ? $default : self::decode($v);
    }

    public static function setOrg(string $key, mixed $value, ?int $orgId = null, bool $encrypt = false): void
    {
        $orgId ??= Tenant::id();
        $stored = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : (string) $value;
        if ($encrypt && $stored !== '') {
            $stored = Crypto::encrypt($stored);
        }
        DB::upsert('organization_settings', [
            'organization_id' => $orgId, 'key' => $key, 'value' => $stored, 'is_encrypted' => $encrypt ? 1 : 0, 'updated_at' => DB::now(),
        ], ['value', 'is_encrypted', 'updated_at']);
        unset(self::$org[$orgId]);
    }

    private static function decode(string $v): mixed
    {
        if ($v !== '' && ($v[0] === '[' || $v[0] === '{')) {
            $d = json_decode($v, true);
            if (is_array($d)) {
                return $d;
            }
        }
        return $v;
    }

    public static function flush(): void
    {
        self::$platform = null;
        self::$org = [];
    }
}
