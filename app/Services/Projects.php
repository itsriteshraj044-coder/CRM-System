<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\QueryBuilder;
use App\Core\Tenant;
use App\Models\Project;

/**
 * Projects module helpers: catalogues, per-org codes (PRJ-001), record visibility and project statistics.
 *
 * Visibility: a project is visible when its owner OR any of its members is in Auth::visibleUserIds()
 * (org admins / "all" scope see every project). Invisible or foreign projects are reported as 404.
 */
final class Projects
{
    /** status => [label, colour] */
    public const STATUSES = [
        'planning' => ['Planning', '#8b5cf6'],
        'active' => ['Active', '#2f80d1'],
        'on_hold' => ['On hold', '#d98a0b'],
        'completed' => ['Completed', '#10b981'],
        'cancelled' => ['Cancelled', '#8f948c'],
    ];

    /** task status => [label, colour] (board columns, in order) */
    public const TASK_STATUSES = [
        'todo' => ['To do', '#8f948c'],
        'in_progress' => ['In progress', '#2f80d1'],
        'review' => ['Review', '#d98a0b'],
        'done' => ['Done', '#10b981'],
    ];

    public const PRIORITIES = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'urgent' => 'Urgent'];

    public const MAX_MINUTES = 1440; // one time entry is at most a day

    /**
     * Next project code of the current organization (PRJ-001, PRJ-002 ...). Soft-deleted projects keep their code.
     * The range lock taken by SELECT ... FOR UPDATE on the unique (organization_id, code) index serializes
     * concurrent creators, so call it inside the transaction that inserts the project.
     */
    public static function nextCode(): string
    {
        $max = (int) DB::value(
            "SELECT COALESCE(MAX(CAST(SUBSTRING(code, 5) AS UNSIGNED)), 0) FROM projects WHERE organization_id = ? AND code LIKE 'PRJ-%' FOR UPDATE",
            [Tenant::id()]
        );
        return 'PRJ-' . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
    }

    /** Restrict a projects query (aliased) to the projects the current user may see. */
    public static function applyScope(QueryBuilder $q, string $alias = 'p'): QueryBuilder
    {
        $ids = Auth::visibleUserIds();
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $q->whereRaw(
                "$alias.owner_id IN ($in) OR EXISTS (SELECT 1 FROM project_members pm WHERE pm.project_id = $alias.id AND pm.user_id IN ($in))",
                [...$ids, ...$ids]
            );
        }
        return $q;
    }

    public static function canSee(array $project): bool
    {
        $ids = Auth::visibleUserIds();
        if (!$ids) {
            return true;
        }
        if ($project['owner_id'] !== null && in_array((int) $project['owner_id'], $ids, true)) {
            return true;
        }
        $in = implode(',', array_fill(0, count($ids), '?'));
        return (bool) DB::value("SELECT 1 FROM project_members WHERE project_id = ? AND user_id IN ($in) LIMIT 1", [(int) $project['id'], ...$ids]);
    }

    /** The project when it exists in this organization and is visible to the user, else 404. */
    public static function findVisible(int $id): array
    {
        $p = Project::find($id);
        if (!$p || !self::canSee($p)) {
            throw new HttpException(404, 'Project not found.');
        }
        return $p;
    }

    public static function isMember(int $projectId, ?int $userId): bool
    {
        return $userId !== null && (bool) DB::value('SELECT 1 FROM project_members WHERE project_id = ? AND user_id = ? AND organization_id = ?', [$projectId, $userId, Tenant::id()]);
    }

    /** Members of a project with their names: [user_id => row]. */
    public static function members(int $projectId): array
    {
        $out = [];
        foreach (DB::select(
            'SELECT pm.user_id, pm.role, pm.created_at, u.name, u.email, u.status FROM project_members pm JOIN users u ON u.id = pm.user_id
             WHERE pm.organization_id = ? AND pm.project_id = ? AND u.deleted_at IS NULL ORDER BY u.name',
            [Tenant::id(), $projectId]
        ) as $m) {
            $out[(int) $m['user_id']] = $m;
        }
        return $out;
    }

    /** Add (or keep) a member. */
    public static function addMember(int $projectId, int $userId, ?string $role = null): bool
    {
        return DB::query(
            'INSERT IGNORE INTO project_members (organization_id, project_id, user_id, role, created_at) VALUES (?, ?, ?, ?, ?)',
            [Tenant::id(), $projectId, $userId, $role, DB::now()]
        )->rowCount() > 0;
    }

    /** Active users of the organization: [id => name]. */
    public static function activeUsers(): array
    {
        $out = [];
        foreach (DB::select("SELECT id, name FROM users WHERE organization_id = ? AND status = 'active' AND deleted_at IS NULL ORDER BY name", [Tenant::id()]) as $u) {
            $out[(int) $u['id']] = $u['name'];
        }
        return $out;
    }

    /** Task, hour and progress figures of one project. */
    public static function stats(int $projectId): array
    {
        $org = Tenant::id();
        $t = DB::first(
            "SELECT COUNT(*) AS total, COALESCE(SUM(status = 'done'), 0) AS done, COALESCE(SUM(estimate_hours), 0) AS estimate,
                    COALESCE(SUM(status <> 'done' AND due_date IS NOT NULL AND due_date < ?), 0) AS overdue
             FROM project_tasks WHERE organization_id = ? AND project_id = ?",
            [self::today(), $org, $projectId]
        );
        $minutes = (int) DB::value('SELECT COALESCE(SUM(minutes), 0) FROM project_time_logs WHERE organization_id = ? AND project_id = ?', [$org, $projectId]);
        $total = (int) $t['total'];
        $done = (int) $t['done'];
        return [
            'total' => $total, 'done' => $done, 'overdue' => (int) $t['overdue'],
            'progress' => self::progress($done, $total),
            'estimate_hours' => round((float) $t['estimate'], 2),
            'minutes' => $minutes, 'hours' => round($minutes / 60, 2),
        ];
    }

    public static function progress(int $done, int $total): int
    {
        return $total > 0 ? (int) floor($done * 100 / $total) : 0;
    }

    /** Today in the viewer's timezone (Y-m-d), for due / overdue comparisons on DATE columns. */
    public static function today(): string
    {
        try {
            return (new \DateTime('now', new \DateTimeZone(org_tz())))->format('Y-m-d');
        } catch (\Throwable) {
            return gmdate('Y-m-d');
        }
    }

    public static function isOverdue(?string $dueDate, string $status): bool
    {
        return $dueDate && !in_array($status, ['completed', 'cancelled', 'done'], true) && $dueDate < self::today();
    }

    /** "1h 30m" for a number of minutes. */
    public static function duration(int $minutes): string
    {
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        return $h ? ($h . 'h' . ($m ? ' ' . $m . 'm' : '')) : $m . 'm';
    }

    public static function hours(float $hours): string
    {
        return rtrim(rtrim(number_format($hours, 2, '.', ''), '0'), '.') . 'h';
    }

    /** Audit entry attached to the project (so the project's Activity tab shows the whole history). */
    public static function audit(string $action, array $project, string $description, array $changes = []): void
    {
        Audit::log('project.' . $action, 'project', (int) $project['id'], $project['code'] . ' · ' . $description, $changes);
    }
}
