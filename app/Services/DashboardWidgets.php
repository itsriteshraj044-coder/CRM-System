<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\DB;
use App\Core\Modules;
use App\Core\Tenant;

/**
 * Dashboard widget catalogue and data providers. All queries are tenant-scoped and honour the
 * current user's data visibility (own / team / all) through Auth::visibleUserIds().
 */
final class DashboardWidgets
{
    /** key => [label, default width class, required feature module|null] */
    public const WIDGETS = [
        'kpi_total_leads'    => ['Total leads', 'w-3', 'leads'],
        'kpi_new_today'      => ['New leads today', 'w-3', 'leads'],
        'kpi_conversion'     => ['Conversion rate', 'w-3', 'leads'],
        'kpi_pipeline_value' => ['Open pipeline value', 'w-3', 'deals'],
        'kpi_tasks_due'      => ['My tasks due today', 'w-3', 'tasks'],
        'leads_trend'        => ['Leads over time', 'w-8', 'leads'],
        'leads_by_source'    => ['Leads by source', 'w-4', 'leads'],
        'leads_by_status'    => ['Leads by status', 'w-6', 'leads'],
        'meta_platform_split' => ['Facebook vs Instagram', 'w-6', 'leads'],
        'pipeline_by_stage'  => ['Pipeline by stage', 'w-6', 'deals'],
        'top_performers'     => ['Top performers', 'w-6', 'leads'],
        'recent_leads'       => ['Recent leads', 'w-6', 'leads'],
        'my_tasks'           => ['My open tasks', 'w-6', 'tasks'],
        'upcoming_followups' => ['Upcoming follow-ups', 'w-6', 'leads'],
        'campaign_leads'     => ['Leads by Meta campaign', 'w-6', 'leads'],
        'my_targets'         => ['My targets this month', 'w-6', 'targets'],
    ];

    public const DEFAULT = ['kpi_total_leads', 'kpi_new_today', 'kpi_conversion', 'kpi_pipeline_value', 'leads_trend', 'leads_by_source', 'leads_by_status', 'meta_platform_split', 'my_tasks', 'recent_leads'];

    /** Widgets available to the current user (module enabled + permission). */
    public static function available(): array
    {
        $out = [];
        foreach (self::WIDGETS as $k => [$label, $w, $module]) {
            if ($module && !Modules::enabled($module)) {
                continue;
            }
            $perm = ['leads' => 'leads.view', 'deals' => 'deals.view', 'tasks' => 'tasks.view', 'targets' => 'targets.view'][$module] ?? null;
            if ($perm && !Auth::can($perm)) {
                continue;
            }
            $out[$k] = ['label' => $label, 'width' => $w];
        }
        return $out;
    }

    /** Ordered widget keys for the current user. */
    public static function selected(): array
    {
        $u = Auth::user();
        $prefs = $u && $u['preferences'] ? (json_decode((string) $u['preferences'], true) ?: []) : [];
        $keys = $prefs['widgets'] ?? \App\Core\Settings::org('dashboard.widgets', self::DEFAULT);
        $avail = self::available();
        return array_values(array_filter((array) $keys, fn ($k) => is_string($k) && isset($avail[$k])));
    }

    /** [sql fragment, params] restricting a lead/deal alias to visible owners. */
    public static function scope(string $col): array
    {
        $ids = Auth::visibleUserIds();
        if (!$ids) {
            return ['', []];
        }
        return [' AND ' . $col . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids];
    }

    public static function data(string $key, array $range): array
    {
        $org = Tenant::id();
        [$ls, $lp] = self::scope('l.owner_id');
        $from = $range['from'];
        $to = $range['to'];
        switch ($key) {
            case 'kpi_total_leads':
                $cur = (int) DB::value("SELECT COUNT(*) FROM leads l WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ?$ls", [$org, $from, $to, ...$lp]);
                $len = strtotime($to) - strtotime($from);
                $pFrom = gmdate('Y-m-d H:i:s', strtotime($from) - $len);
                $prev = (int) DB::value("SELECT COUNT(*) FROM leads l WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ?$ls", [$org, $pFrom, $from, ...$lp]);
                $contacted = $cur ? (int) DB::value("SELECT COUNT(*) FROM leads l WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ? AND l.last_contacted_at IS NOT NULL$ls", [$org, $from, $to, ...$lp]) : 0;
                $pct = $cur ? (int) round(100 * $contacted / $cur) : 0;
                return ['value' => number_format($cur), 'delta' => self::delta($cur, $prev), 'icon' => 'users-round', 'pct' => $pct, 'pill' => $pct . '% contacted'];
            case 'kpi_new_today':
                $start = self::todayStartUtc();
                $n = (int) DB::value("SELECT COUNT(*) FROM leads l WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.created_at >= ?$ls", [$org, $start, ...$lp]);
                $meta = (int) DB::value("SELECT COUNT(*) FROM leads l WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.created_at >= ? AND l.meta_lead_id IS NOT NULL$ls", [$org, $start, ...$lp]);
                $pct = $n ? (int) round(100 * $meta / $n) : 0;
                return ['value' => number_format($n), 'sub' => $meta . ' from Meta ads', 'icon' => 'sparkles', 'pct' => $pct, 'pill' => $pct . '% from ads'];
            case 'kpi_conversion':
                $row = DB::first("SELECT COUNT(*) total, SUM(COALESCE(s.is_won,0)) won FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ?$ls", [$org, $from, $to, ...$lp]);
                $rate = $row['total'] ? round(100 * (int) $row['won'] / (int) $row['total'], 1) : 0;
                return ['value' => $rate . '%', 'sub' => (int) $row['won'] . ' of ' . (int) $row['total'] . ' converted', 'icon' => 'target', 'pct' => (int) round($rate), 'pill' => (int) $row['won'] . ' won'];
            case 'kpi_pipeline_value':
                [$ds, $dp] = self::scope('d.owner_id');
                $row = DB::first("SELECT COALESCE(SUM(d.value),0) v, COUNT(*) c, COALESCE(AVG(d.probability),0) p FROM deals d WHERE d.organization_id = ? AND d.deleted_at IS NULL AND d.status = 'open'$ds", [$org, ...$dp]);
                $pct = (int) round((float) $row['p']);
                return ['value' => money($row['v']), 'sub' => (int) $row['c'] . ' open deals', 'icon' => 'wallet', 'pct' => $pct, 'pill' => $pct . '% avg. win chance'];
            case 'kpi_tasks_due':
                $end = gmdate('Y-m-d H:i:s', strtotime(self::todayStartUtc()) + 86400);
                $n = (int) DB::value("SELECT COUNT(*) FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status IN ('pending','in_progress') AND due_at < ?", [$org, Auth::id(), $end]);
                $over = (int) DB::value("SELECT COUNT(*) FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status IN ('pending','in_progress') AND due_at < UTC_TIMESTAMP()", [$org, Auth::id()]);
                $done = (int) DB::value("SELECT COUNT(*) FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status = 'completed' AND completed_at >= ?", [$org, Auth::id(), self::todayStartUtc()]);
                $pct = ($done + $n) ? (int) round(100 * $done / ($done + $n)) : 0;
                return ['value' => number_format($n), 'sub' => $over . ' overdue', 'icon' => 'check-square', 'pct' => $pct, 'pill' => $done . ' done today'];
            case 'leads_trend':
                $rows = DB::select("SELECT DATE(l.created_at) d, COUNT(*) c, SUM(l.meta_lead_id IS NOT NULL) m FROM leads l WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ?$ls GROUP BY DATE(l.created_at)", [$org, $from, $to, ...$lp]);
                $map = [];
                foreach ($rows as $r) {
                    $map[$r['d']] = $r;
                }
                $labels = $all = $meta = [];
                for ($t = strtotime(substr($from, 0, 10)); $t <= strtotime(substr($to, 0, 10)); $t += 86400) {
                    $d = gmdate('Y-m-d', $t);
                    $labels[] = gmdate('M j', $t);
                    $all[] = (int) ($map[$d]['c'] ?? 0);
                    $meta[] = (int) ($map[$d]['m'] ?? 0);
                }
                return ['chart' => ['type' => 'line', 'labels' => $labels, 'datasets' => [['label' => 'All leads', 'data' => $all], ['label' => 'Meta ads', 'data' => $meta]]]];
            case 'leads_by_source':
                $rows = DB::select("SELECT COALESCE(s.name,'Unknown') n, COALESCE(s.color,'#94a3b8') col, COUNT(*) c FROM leads l LEFT JOIN lead_sources s ON s.id = l.source_id WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ?$ls GROUP BY n, col ORDER BY c DESC LIMIT 10", [$org, $from, $to, ...$lp]);
                return ['chart' => ['type' => 'doughnut', 'labels' => array_column($rows, 'n'), 'datasets' => [['label' => 'Leads', 'data' => array_map('intval', array_column($rows, 'c')), 'colors' => array_column($rows, 'col')]]], 'empty' => !$rows];
            case 'leads_by_status':
                $rows = DB::select("SELECT s.name n, s.color col, COUNT(l.id) c FROM lead_statuses s LEFT JOIN leads l ON l.status_id = s.id AND l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ?$ls WHERE s.organization_id = ? GROUP BY s.id, s.name, s.color, s.sort_order ORDER BY s.sort_order", [$from, $to, ...$lp, $org]);
                return ['chart' => ['type' => 'bar', 'labels' => array_column($rows, 'n'), 'datasets' => [['label' => 'Leads', 'data' => array_map('intval', array_column($rows, 'c')), 'colors' => array_column($rows, 'col')]]]];
            case 'meta_platform_split':
                $rows = DB::select("SELECT l.meta_platform p, COUNT(*) c FROM leads l WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.meta_lead_id IS NOT NULL AND l.created_at BETWEEN ? AND ?$ls GROUP BY l.meta_platform", [$org, $from, $to, ...$lp]);
                $fb = $ig = 0;
                foreach ($rows as $r) {
                    $r['p'] === 'ig' ? $ig += (int) $r['c'] : $fb += (int) $r['c'];
                }
                return ['chart' => ['type' => 'doughnut', 'labels' => ['Facebook', 'Instagram'], 'datasets' => [['label' => 'Leads', 'data' => [$fb, $ig], 'colors' => ['#1877f2', '#e1306c']]]], 'empty' => ($fb + $ig) === 0];
            case 'pipeline_by_stage':
                [$ds, $dp] = self::scope('d.owner_id');
                $pid = DB::value('SELECT id FROM pipelines WHERE organization_id = ? ORDER BY is_default DESC, sort_order LIMIT 1', [$org]);
                $rows = $pid ? DB::select("SELECT st.name n, st.color col, COALESCE(SUM(d.value),0) v, COUNT(d.id) c FROM pipeline_stages st LEFT JOIN deals d ON d.stage_id = st.id AND d.deleted_at IS NULL AND d.status = 'open'$ds WHERE st.organization_id = ? AND st.pipeline_id = ? AND st.is_lost = 0 GROUP BY st.id, st.name, st.color, st.sort_order ORDER BY st.sort_order", [...$dp, $org, $pid]) : [];
                return ['chart' => ['type' => 'bar', 'labels' => array_column($rows, 'n'), 'datasets' => [['label' => 'Value', 'data' => array_map('floatval', array_column($rows, 'v')), 'colors' => array_column($rows, 'col')]]], 'empty' => !$rows];
            case 'my_targets':
                $period = SalesTargets::period();
                $row = SalesTargets::board($period, [(int) Auth::id()])['rows'][0] ?? null;
                $rows = [];
                foreach (SalesTargets::METRICS as $m => [$mLabel]) {
                    $x = $row['metrics'][$m] ?? null;
                    if (!$x || $x['target'] === null || (float) $x['target'] <= 0) {
                        continue;
                    }
                    $rows[] = ['label' => $mLabel, 'pct' => (int) round((float) $x['pct']), 'status' => SalesTargets::STATUSES[$x['status']] ?? ['', '#8f948c'],
                        'achieved' => SalesTargets::format($m, $x['achieved']), 'target' => SalesTargets::format($m, $x['target'])];
                }
                return ['rows' => $rows];
            case 'top_performers':
                $rows = DB::select("SELECT u.id, u.name, COUNT(l.id) leads, SUM(COALESCE(s.is_won,0)) won FROM leads l JOIN users u ON u.id = l.owner_id LEFT JOIN lead_statuses s ON s.id = l.status_id WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.created_at BETWEEN ? AND ?$ls GROUP BY u.id, u.name ORDER BY won DESC, leads DESC LIMIT 6", [$org, $from, $to, ...$lp]);
                return ['rows' => $rows];
            case 'recent_leads':
                $rows = DB::select("SELECT l.id, l.full_name, l.email, l.phone, l.created_at, l.meta_platform, s.name status, s.color status_color FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id WHERE l.organization_id = ? AND l.deleted_at IS NULL$ls ORDER BY l.created_at DESC, l.id DESC LIMIT 7", [$org, ...$lp]);
                return ['rows' => $rows];
            case 'my_tasks':
                $rows = DB::select("SELECT id, title, due_at, priority, type FROM tasks WHERE organization_id = ? AND assigned_to = ? AND status IN ('pending','in_progress') ORDER BY due_at IS NULL, due_at LIMIT 7", [$org, Auth::id()]);
                return ['rows' => $rows];
            case 'upcoming_followups':
                $rows = DB::select("SELECT l.id, l.full_name, l.phone, l.next_follow_up_at FROM leads l WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.next_follow_up_at IS NOT NULL AND l.next_follow_up_at >= ?$ls ORDER BY l.next_follow_up_at LIMIT 7", [$org, gmdate('Y-m-d H:i:s', time() - 86400), ...$lp]);
                return ['rows' => $rows];
            case 'campaign_leads':
                $rows = DB::select("SELECT COALESCE(l.meta_campaign_name, l.meta_campaign_id) n, COUNT(*) c FROM leads l WHERE l.organization_id = ? AND l.deleted_at IS NULL AND l.meta_campaign_id IS NOT NULL AND l.created_at BETWEEN ? AND ?$ls GROUP BY n ORDER BY c DESC LIMIT 8", [$org, $from, $to, ...$lp]);
                return ['chart' => ['type' => 'bar', 'horizontal' => true, 'labels' => array_map(fn ($n) => str_limit((string) $n, 30), array_column($rows, 'n')), 'datasets' => [['label' => 'Leads', 'data' => array_map('intval', array_column($rows, 'c'))]]], 'empty' => !$rows];
        }
        return [];
    }

    private static function delta(int $cur, int $prev): ?array
    {
        if ($prev === 0) {
            return $cur > 0 ? ['up', 'New'] : null;
        }
        $pct = round(100 * ($cur - $prev) / $prev);
        return [$pct >= 0 ? 'up' : 'down', ($pct >= 0 ? '+' : '') . $pct . '% vs previous period'];
    }

    public static function todayStartUtc(): string
    {
        $d = new \DateTime('today', new \DateTimeZone(org_tz()));
        $d->setTimezone(new \DateTimeZone('UTC'));
        return $d->format('Y-m-d H:i:s');
    }

    /** UTC range for the last N days in the viewer timezone. */
    public static function range(int $days): array
    {
        $d = new \DateTime('today', new \DateTimeZone(org_tz()));
        $d->modify('-' . ($days - 1) . ' days');
        $d->setTimezone(new \DateTimeZone('UTC'));
        return ['from' => $d->format('Y-m-d H:i:s'), 'to' => gmdate('Y-m-d H:i:s'), 'days' => $days];
    }
}
