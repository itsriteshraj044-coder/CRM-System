<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Holds the organization (tenant) of the current request / job.
 * Tenant-scoped models refuse to run when no tenant is set, so a missing
 * context fails closed instead of leaking data across organizations.
 */
final class Tenant
{
    private static ?int $id = null;
    private static ?array $org = null;

    public static function set(?int $organizationId): void
    {
        self::$id = $organizationId;
        self::$org = null;
    }

    public static function id(): int
    {
        if (self::$id === null) {
            throw new \RuntimeException('Tenant context is not set.');
        }
        return self::$id;
    }

    public static function has(): bool
    {
        return self::$id !== null;
    }

    public static function org(): array
    {
        if (self::$org === null) {
            self::$org = DB::first('SELECT * FROM organizations WHERE id = ? AND deleted_at IS NULL', [self::id()]) ?? [];
        }
        return self::$org;
    }

    public static function refresh(): void
    {
        self::$org = null;
    }

    /** Run a callback inside another tenant's context (used by webhooks/cron), restoring afterwards. */
    public static function run(int $organizationId, callable $fn): mixed
    {
        $prevId = self::$id;
        $prevOrg = self::$org;
        self::set($organizationId);
        try {
            return $fn();
        } finally {
            self::$id = $prevId;
            self::$org = $prevOrg;
        }
    }
}
