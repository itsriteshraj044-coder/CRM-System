<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Tenant;
use App\Core\ValidationException;

/**
 * Guards against cross-tenant references: any id submitted by a client (status_id, owner_id,
 * company_id, pipeline_id...) must be validated with these helpers before being stored.
 */
final class TenantGuard
{
    private const TABLES = [
        'users', 'roles', 'teams', 'lead_statuses', 'lead_sources', 'products', 'pipelines', 'pipeline_stages', 'companies',
        'contacts', 'customers', 'leads', 'deals', 'tasks', 'lead_assignment_rules', 'automation_workflows', 'custom_fields', 'meta_forms', 'meta_pages',
    ];

    /** Returns the id when it exists in the current organization, null when empty; throws on a foreign/unknown id. */
    public static function id(string $table, mixed $id, string $field = 'id', string $label = 'Selected record'): ?int
    {
        if ($id === null || $id === '' || $id === '0' || $id === 0) {
            return null;
        }
        if (!in_array($table, self::TABLES, true) || !ctype_digit((string) $id)) {
            throw new ValidationException([$field => "$label is invalid."]);
        }
        $soft = in_array($table, ['users', 'companies', 'contacts', 'customers', 'leads', 'deals'], true) ? ' AND deleted_at IS NULL' : '';
        $exists = DB::value("SELECT id FROM `$table` WHERE id = ? AND organization_id = ?$soft", [(int) $id, Tenant::id()]);
        if (!$exists) {
            throw new ValidationException([$field => "$label is invalid."]);
        }
        return (int) $id;
    }

    /** Owner column used for data-scope (own/team/all) visibility of each owned table. */
    private const OWNER_COLUMNS = ['leads' => 'owner_id', 'contacts' => 'owner_id', 'companies' => 'owner_id', 'customers' => 'owner_id', 'deals' => 'owner_id', 'tasks' => 'assigned_to'];

    /**
     * Like id(), but also requires the record to be inside the current user's data scope, so a user
     * cannot link to (and thereby reveal or modify) a record they are not allowed to see.
     */
    public static function visibleId(string $table, mixed $id, string $field = 'id', string $label = 'Selected record'): ?int
    {
        $id = self::id($table, $id, $field, $label);
        if ($id === null || !isset(self::OWNER_COLUMNS[$table]) || !\App\Core\Auth::user()) {
            return $id;
        }
        $owner = DB::value('SELECT `' . self::OWNER_COLUMNS[$table] . "` FROM `$table` WHERE id = ? AND organization_id = ?", [$id, Tenant::id()]);
        $includeUnassigned = $table === 'leads' && \App\Core\Auth::can('leads.assign');
        if (!\App\Core\Auth::canSeeOwner($owner ? (int) $owner : null, $includeUnassigned)) {
            throw new ValidationException([$field => "$label is invalid."]);
        }
        return $id;
    }

    /** Filter a list of ids to those belonging to the current organization. */
    public static function ids(string $table, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids || !in_array($table, self::TABLES, true)) {
            return [];
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return array_map('intval', DB::column("SELECT id FROM `$table` WHERE organization_id = ? AND id IN ($in)", [Tenant::id(), ...$ids]));
    }
}
