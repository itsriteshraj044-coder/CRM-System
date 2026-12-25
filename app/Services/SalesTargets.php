<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Tenant;
use App\Core\ValidationException;

/**
 * Monthly sales targets per employee and live achievement. Month boundaries are taken in the viewer's
 * timezone (org_tz(), same as ReportController) and converted to UTC for the queries.
 *
 * Achievement per metric (all for the employee as owner / actor, inside the month):
 *  - revenue          SUM(deals.value) of deals with status 'won' and won_at in the month (owner_id)
 *  - deals_won        COUNT of those same deals
 *  - leads_converted  leads whose converted_at is in the month (owner_id)
 *  - activities       activities of an engagement type (call, email, WhatsApp, SMS, meeting, note) by user_id
 */
final class SalesTargets
{
    /** metric => [label, icon, is money] */
    public const METRICS = [
        'revenue' => ['Revenue', 'trending-up', true],
        'deals_won' => ['Deals won', 'trophy', false],
        'leads_converted' => ['Leads converted', 'badge-check', false],
        'activities' => ['Activities', 'activity', false],
    ];

    /** status => [label, colour] */
    public const STATUSES = [
        'achieved' => ['Achieved', '#1f9d6b'],
        'on_track' => ['On track', '#2f80d1'],
        'at_risk' => ['At risk', '#d98a0b'],
        'missed' => ['Missed', '#e2483d'],
        'none' => ['No target', '#8f948c'],
    ];

    public const ACTIVITY_TYPES = ['call', 'email', 'whatsapp', 'sms', 'meeting', 'note'];

    public const MAX_VALUE = 99999999999999.99;

    /**
     * Resolve a 'YYYY-MM' month (default: the current month in the viewer's timezone).
     * $strict throws a ValidationException for a malformed month instead of falling back.
     */
    public static function period(?string $month = null, bool $strict = false): array
    {
        $tz = new \DateTimeZone(org_tz());
        $now = new \DateTimeImmutable('now', $tz);
        $month = trim((string) $month);
        if (!preg_match('/^(\d{4})-(0[1-9]|1[0-2])$/', $month, $m) || (int) $m[1] < 2000 || (int) $m[1] > 2100) {
            if ($strict) {
                throw new ValidationException(['month' => 'Month is invalid.']);
            }
            $month = $now->format('Y-m');
        }
        $start = new \DateTimeImmutable($month . '-01 00:00:00', $tz);
        $next = $start->modify('first day of next month');
        $end = $next->modify('-1 second');
        $utc = new \DateTimeZone('UTC');
        $total = max(1, $next->getTimestamp() - $start->getTimestamp());
        $elapsed = ($now->getTimestamp() - $start->getTimestamp()) / $total;
        $state = $elapsed >= 1 ? 'past' : ($elapsed <= 0 ? 'future' : 'current');
        return [
            'month' => $month,
            'date' => $start->format('Y-m-d'),
            'label' => $start->format('F Y'),
            'short' => $start->format('M Y'),
            'from' => $start->setTimezone($utc)->format('Y-m-d H:i:s'),
            'to' => $end->setTimezone($utc)->format('Y-m-d H:i:s'),
            'elapsed' => max(0.0, min(1.0, $elapsed)),
            'state' => $state,
            'days' => (int) $start->format('t'),
            'prev' => $start->modify('first day of previous month')->format('Y-m'),
            'next' => $next->format('Y-m'),
            'current' => $now->format('Y-m'),
        ];
    }

    /** Months offered in the month picker: 12 back to 3 ahead of the current month, plus the selected one. */
    public static function monthOptions(array $period): array
    {
        $tz = new \DateTimeZone(org_tz());
        $base = new \DateTimeImmutable($period['current'] . '-01', $tz);
        $out = [];
        for ($i = 3; $i >= -12; $i--) {
            $d = $base->modify(($i >= 0 ? '+' : '') . $i . ' months');
            $out[$d->format('Y-m')] = $d->format('F Y');
        }
        if (!isset($out[$period['month']])) {
            $out[$period['month']] = $period['label'];
            krsort($out);
        }
        return $out;
    }

    public static function canManage(): bool
    {
        return Auth::can('targets.manage');
    }

    /**
     * Employees whose targets the current user may see: null = everyone (targets.manage, org admins and
     * all-scope roles), otherwise the ids from Auth::visibleUserIds() (own, or own team).
     */
    public static function visibleUserIds(): ?array
    {
        if (self::canManage() || Auth::isOrgAdmin()) {
            return null;
        }
        $ids = Auth::visibleUserIds();
        return $ids ?: null;
    }

    /** "AND col IN (?,?)" fragment + params, empty when unrestricted. */
    private static function in(string $col, ?array $ids): array
    {
        if ($ids === null) {
            return ['', []];
        }
        if (!$ids) {
            return [' AND 1 = 0', []];
        }
        return [" AND $col IN (" . implode(',', array_fill(0, count($ids), '?')) . ')', array_values(array_map('intval', $ids))];
    }

    /** Active employees (plus inactive ones that have a target this month), with their team. */
    public static function employees(array $period, ?array $ids): array
    {
        [$in, $p] = self::in('u.id', $ids);
        return DB::select(
            "SELECT u.id, u.name, u.job_title, u.team_id, u.status, t.name AS team_name
             FROM users u LEFT JOIN teams t ON t.id = u.team_id AND t.organization_id = u.organization_id
             WHERE u.organization_id = ? AND u.deleted_at IS NULL
               AND (u.status = 'active' OR EXISTS (SELECT 1 FROM sales_targets st WHERE st.organization_id = u.organization_id AND st.user_id = u.id AND st.period_month = ?))$in
             ORDER BY u.name",
            [Tenant::id(), $period['date'], ...$p]
        );
    }

    /** @return array<int, array<string, array{id:int, value:float}>> */
    public static function targets(array $period, ?array $ids): array
    {
        [$in, $p] = self::in('user_id', $ids);
        $out = [];
        foreach (DB::select("SELECT id, user_id, metric, target_value FROM sales_targets WHERE organization_id = ? AND period_month = ?$in", [Tenant::id(), $period['date'], ...$p]) as $r) {
            $out[(int) $r['user_id']][$r['metric']] = ['id' => (int) $r['id'], 'value' => (float) $r['target_value']];
        }
        return $out;
    }

    /** @return array<int, array<string, float>> achieved value per user and metric */
    public static function achieved(array $period, ?array $ids): array
    {
        $org = Tenant::id();
        $range = [$period['from'], $period['to']];
        $out = [];
        [$in, $p] = self::in('owner_id', $ids);
        foreach (DB::select("SELECT owner_id, COUNT(*) c, COALESCE(SUM(value), 0) v FROM deals
            WHERE organization_id = ? AND deleted_at IS NULL AND status = 'won' AND owner_id IS NOT NULL AND won_at BETWEEN ? AND ?$in GROUP BY owner_id", [$org, ...$range, ...$p]) as $r) {
            $out[(int) $r['owner_id']]['revenue'] = (float) $r['v'];
            $out[(int) $r['owner_id']]['deals_won'] = (float) $r['c'];
        }
        foreach (DB::select("SELECT owner_id, COUNT(*) c FROM leads
            WHERE organization_id = ? AND deleted_at IS NULL AND owner_id IS NOT NULL AND converted_at BETWEEN ? AND ?$in GROUP BY owner_id", [$org, ...$range, ...$p]) as $r) {
            $out[(int) $r['owner_id']]['leads_converted'] = (float) $r['c'];
        }
        [$in, $p] = self::in('user_id', $ids);
        $types = implode(',', array_fill(0, count(self::ACTIVITY_TYPES), '?'));
        foreach (DB::select("SELECT user_id, COUNT(*) c FROM activities
            WHERE organization_id = ? AND user_id IS NOT NULL AND type IN ($types) AND created_at BETWEEN ? AND ?$in GROUP BY user_id", [$org, ...self::ACTIVITY_TYPES, ...$range, ...$p]) as $r) {
            $out[(int) $r['user_id']]['activities'] = (float) $r['c'];
        }
        return $out;
    }

    /** Percentage of target reached and status, judged against the elapsed share of the month. */
    public static function progress(?float $target, float $achieved, array $period): array
    {
        if ($target === null || $target <= 0) {
            return ['pct' => null, 'status' => 'none'];
        }
        $pct = round(100 * $achieved / $target, 1);
        $status = match (true) {
            $pct >= 100 => 'achieved',
            $period['state'] === 'future' => 'on_track',
            $period['state'] === 'past' => 'missed',
            $pct >= 90 * $period['elapsed'] => 'on_track',
            default => 'at_risk',
        };
        return ['pct' => $pct, 'status' => $status];
    }

    /**
     * Everything the targets page shows for a month: per-employee rows, team totals and a leaderboard.
     * $ids null = all employees of the organization.
     */
    public static function board(array $period, ?array $ids): array
    {
        $employees = self::employees($period, $ids);
        $ids = array_map(fn ($e) => (int) $e['id'], $employees);
        $targets = $ids ? self::targets($period, $ids) : [];
        $achieved = $ids ? self::achieved($period, $ids) : [];
        $totals = [];
        foreach (array_keys(self::METRICS) as $m) {
            $totals[$m] = ['target' => 0.0, 'achieved' => 0.0, 'with_target' => 0];
        }
        $rows = [];
        foreach ($employees as $e) {
            $uid = (int) $e['id'];
            $metrics = [];
            $scores = [];
            foreach (array_keys(self::METRICS) as $m) {
                $t = $targets[$uid][$m] ?? null;
                $a = $achieved[$uid][$m] ?? 0.0;
                $prog = self::progress($t['value'] ?? null, $a, $period);
                $metrics[$m] = ['target_id' => $t['id'] ?? null, 'target' => $t['value'] ?? null, 'achieved' => $a] + $prog;
                $totals[$m]['achieved'] += $a;
                if ($t !== null) {
                    $totals[$m]['target'] += $t['value'];
                    $totals[$m]['with_target']++;
                }
                if ($prog['pct'] !== null) {
                    $scores[] = min(200.0, $prog['pct']);
                }
            }
            $rows[] = $e + ['metrics' => $metrics, 'score' => $scores ? round(array_sum($scores) / count($scores), 1) : null];
        }
        foreach ($totals as $m => $t) {
            $totals[$m] += self::progress($t['target'] > 0 ? $t['target'] : null, $t['achieved'], $period);
        }
        $leaderboard = array_values(array_filter($rows, fn ($r) => $r['score'] !== null));
        usort($leaderboard, fn ($a, $b) => [$b['score'], $b['metrics']['revenue']['achieved']] <=> [$a['score'], $a['metrics']['revenue']['achieved']]);
        return ['rows' => $rows, 'totals' => $totals, 'leaderboard' => $leaderboard, 'top' => $leaderboard[0] ?? null];
    }

    /** Format a metric value for display. */
    public static function format(string $metric, ?float $value): string
    {
        if ($value === null) {
            return '—';
        }
        return (self::METRICS[$metric][2] ?? false) ? money($value) : number_format($value, $value == floor($value) ? 0 : 2);
    }
}
