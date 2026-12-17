<?php
declare(strict_types=1);

namespace App\Services\Billing;

use App\Core\DB;
use App\Core\HttpException;
use App\Core\Tenant;

/**
 * Enforces plan limits (users, leads, storage, Meta pages, workflows, pipelines).
 * Super admins can override any limit per organization via organization_settings "limits.<key>".
 */
final class PlanLimits
{
    public const LABELS = [
        'users' => 'users', 'leads' => 'leads', 'storage_mb' => 'MB of storage', 'meta_pages' => 'connected Facebook pages',
        'workflows' => 'automation workflows', 'pipelines' => 'pipelines',
    ];

    public static function limit(string $key, ?int $orgId = null): ?int
    {
        $orgId ??= Tenant::id();
        $override = DB::value('SELECT `value` FROM organization_settings WHERE organization_id = ? AND `key` = ?', [$orgId, "limits.$key"]);
        if ($override !== null && $override !== '') {
            return (int) $override < 0 ? null : (int) $override;
        }
        $plan = DB::first('SELECT p.* FROM organizations o JOIN plans p ON p.id = o.plan_id WHERE o.id = ?', [$orgId]);
        if (!$plan) {
            return null; // no plan assigned = unlimited (super admin managed)
        }
        $v = $plan['max_' . $key] ?? null;
        return $v === null ? null : (int) $v;
    }

    public static function usage(string $key, ?int $orgId = null): int
    {
        $orgId ??= Tenant::id();
        return (int) match ($key) {
            'users' => DB::value('SELECT COUNT(*) FROM users WHERE organization_id = ? AND deleted_at IS NULL', [$orgId]),
            'leads' => DB::value('SELECT COUNT(*) FROM leads WHERE organization_id = ? AND deleted_at IS NULL', [$orgId]),
            'storage_mb' => ceil(((int) DB::value('SELECT COALESCE(SUM(size),0) FROM attachments WHERE organization_id = ?', [$orgId])) / 1048576),
            'meta_pages' => DB::value('SELECT COUNT(*) FROM meta_pages WHERE organization_id = ? AND is_selected = 1', [$orgId]),
            'workflows' => DB::value('SELECT COUNT(*) FROM automation_workflows WHERE organization_id = ?', [$orgId]),
            'pipelines' => DB::value('SELECT COUNT(*) FROM pipelines WHERE organization_id = ?', [$orgId]),
            default => 0,
        };
    }

    public static function canAdd(string $key, int $amount = 1, ?int $orgId = null): bool
    {
        $limit = self::limit($key, $orgId);
        return $limit === null || self::usage($key, $orgId) + $amount <= $limit;
    }

    /** Throws 403 with a friendly message when the limit would be exceeded. */
    public static function ensure(string $key, int $amount = 1): void
    {
        if (!self::canAdd($key, $amount)) {
            $limit = self::limit($key);
            throw new HttpException(403, "Your plan allows up to $limit " . (self::LABELS[$key] ?? $key) . '. Please upgrade your plan to add more.');
        }
    }

    public static function summary(?int $orgId = null): array
    {
        $out = [];
        foreach (array_keys(self::LABELS) as $k) {
            $out[$k] = ['used' => self::usage($k, $orgId), 'limit' => self::limit($k, $orgId)];
        }
        return $out;
    }
}
