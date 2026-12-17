<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Session;
use App\Core\Tenant;

/** Append-only audit trail for security-relevant and data-changing actions. */
final class Audit
{
    public static function log(string $action, ?string $entityType = null, ?int $entityId = null, string $description = '', array $changes = [], ?int $orgId = null): void
    {
        $req = $GLOBALS['request'] ?? null;
        $actorType = 'system';
        $actorId = null;
        $actorName = 'System';
        if ($admin = Auth::admin()) {
            $actorType = 'super_admin';
            $actorId = (int) $admin['id'];
            $actorName = $admin['name'];
        }
        if ($user = Auth::user()) {
            $actorType = str_starts_with($req?->path ?? '', '/api/') ? 'api' : 'user';
            $actorId = (int) $user['id'];
            $actorName = $user['name'] . (Session::get('impersonator_admin_id') ? ' (impersonated by super admin)' : '');
        }
        try {
            DB::insert('audit_logs', [
                'organization_id' => $orgId ?? (Tenant::has() ? Tenant::id() : null),
                'actor_type' => $actorType,
                'actor_id' => $actorId,
                'actor_name' => mb_substr($actorName, 0, 190),
                'action' => $action,
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'description' => mb_substr($description, 0, 500),
                'changes' => $changes ?: null,
                'ip' => $req?->ip(),
                'user_agent' => $req?->userAgent(),
                'created_at' => DB::now(),
            ]);
        } catch (\Throwable $e) {
            \App\Core\Logger::exception($e);
        }
    }

    /** Compute a field diff between two rows (only changed keys). */
    public static function diff(array $before, array $after): array
    {
        $out = [];
        foreach ($after as $k => $v) {
            if (in_array($k, ['updated_at', 'password'], true)) {
                continue;
            }
            $old = $before[$k] ?? null;
            if (is_array($v) || is_array($old)) {
                if (json_encode($v) !== json_encode($old)) {
                    $out[$k] = ['from' => $old, 'to' => $v];
                }
            } elseif ((string) $old !== (string) $v) {
                $out[$k] = ['from' => $old, 'to' => $v];
            }
        }
        return $out;
    }
}
