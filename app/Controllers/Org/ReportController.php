<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Modules;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Services\Audit;
use App\Services\Exporter;

/**
 * Reports & analytics. Every report is computed by compute() so the page and the CSV/Excel export
 * always show identical numbers. Data honours the viewer's visibility scope (own / team / all).
 */
final class ReportController extends Controller
{
    public const REPORTS = [
        'overview' => ['Overview', 'layout-dashboard', null],
        'sources' => ['Leads by source', 'pie-chart', null],
        'platforms' => ['Facebook vs Instagram', 'facebook', null],
        'campaigns' => ['Campaigns', 'megaphone', null],
        'forms' => ['Lead forms', 'file-text', null],
        'employees' => ['Employee performance', 'trophy', null],
        'funnel' => ['Conversion funnel', 'filter', null],
        'lost' => ['Lost leads', 'x-circle', null],
        'pipeline' => ['Pipeline value', 'kanban-square', 'deals'],
        'revenue' => ['Sales revenue', 'trending-up', 'deals'],
        'followups' => ['Follow-up performance', 'calendar-check', 'tasks'],
    ];

    public function index(Request $request): Response
    {
        Auth::authorize('reports.view');
        $f = $this->filters($request);
        $tab = $request->str('report', 'overview');
        $reports = $this->available();
        if (!isset($reports[$tab])) {
            $tab = 'overview';
        }
        $data = $this->compute($tab, $f);
        $owners = $this->ownerOptions();
        return $this->view('org/reports/index', [
            'title' => 'Reports', 'f' => $f, 'tab' => $tab, 'reports' => $reports, 'data' => $data, 'owners' => $owners,
            'sources' => DB::select('SELECT id, name FROM lead_sources WHERE organization_id = ? ORDER BY sort_order, name', [Tenant::id()]),
            'teams' => DB::select('SELECT id, name FROM teams WHERE organization_id = ? ORDER BY name', [Tenant::id()]),
        ]);
    }

    public function export(Request $request): Response
    {
        Auth::authorize('reports.export');
        $f = $this->filters($request);
        $tab = $request->str('report', 'overview');
        if (!isset($this->available()[$tab])) {
            throw new HttpException(404, 'Unknown report.');
        }
        $data = $this->compute($tab, $f);
        Audit::log('report.exported', 'report', null, "Exported $tab report ({$f['from_date']} – {$f['to_date']})");
        return Exporter::download($request->str('format', 'csv'), 'report-' . $tab, $data['headers'], $data['rows']);
    }

    private function available(): array
    {
        return array_filter(self::REPORTS, fn ($r) => $r[2] === null || Modules::enabled($r[2]));
    }

    private function filters(Request $request): array
    {
        $tz = new \DateTimeZone(org_tz());
        $preset = $request->str('preset', $request->has('from') ? '' : '30');
        $toDate = $request->str('to') ?: (new \DateTime('today', $tz))->format('Y-m-d');
        $fromDate = $request->str('from') ?: (new \DateTime('today', $tz))->modify('-29 days')->format('Y-m-d');
        if (in_array($preset, ['7', '30', '90', '365'], true)) {
            $toDate = (new \DateTime('today', $tz))->format('Y-m-d');
            $fromDate = (new \DateTime('today', $tz))->modify('-' . ((int) $preset - 1) . ' days')->format('Y-m-d');
        } elseif ($preset === 'month') {
            $fromDate = (new \DateTime('first day of this month', $tz))->format('Y-m-d');
            $toDate = (new \DateTime('today', $tz))->format('Y-m-d');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $toDate)) {
            throw new \App\Core\ValidationException(['from' => 'Invalid date range.']);
        }
        if ($fromDate > $toDate) {
            [$fromDate, $toDate] = [$toDate, $fromDate];
        }
        $from = new \DateTime($fromDate . ' 00:00:00', $tz);
        $to = new \DateTime($toDate . ' 23:59:59', $tz);
        $offset = $tz->getOffset(new \DateTime('now', $tz));
        $from->setTimezone(new \DateTimeZone('UTC'));
        $to->setTimezone(new \DateTimeZone('UTC'));
        $group = in_array($request->str('group'), ['day', 'week', 'month'], true) ? $request->str('group') : 'day';
        return [
            'preset' => $preset, 'from_date' => $fromDate, 'to_date' => $toDate,
            'from' => $from->format('Y-m-d H:i:s'), 'to' => $to->format('Y-m-d H:i:s'), 'offset' => $offset, 'group' => $group,
            'owner_id' => $request->int('owner_id') ?: null, 'source_id' => $request->int('source_id') ?: null, 'team_id' => $request->int('team_id') ?: null,
        ];
    }

    private function ownerOptions(): array
    {
        $ids = Auth::visibleUserIds();
        $sql = 'SELECT id, name FROM users WHERE organization_id = ? AND deleted_at IS NULL';
        $p = [Tenant::id()];
        if ($ids) {
            $sql .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $p = [...$p, ...$ids];
        }
        return DB::select($sql . ' ORDER BY name', $p);
    }

    /** WHERE clause for leads alias l (org, range, scope, filters). */
    private function leadWhere(array $f, string $dateCol = 'l.created_at'): array
    {
        $sql = "l.organization_id = ? AND l.deleted_at IS NULL AND $dateCol BETWEEN ? AND ?";
        $p = [Tenant::id(), $f['from'], $f['to']];
        $ids = Auth::visibleUserIds();
        if ($ids) {
            $sql .= ' AND l.owner_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $p = [...$p, ...$ids];
        }
        foreach (['owner_id' => 'l.owner_id', 'source_id' => 'l.source_id', 'team_id' => 'l.team_id'] as $k => $col) {
            if ($f[$k]) {
                $sql .= " AND $col = ?";
                $p[] = $f[$k];
            }
        }
        return [$sql, $p];
    }

    private function dealWhere(array $f, string $dateCol): array
    {
        $sql = "d.organization_id = ? AND d.deleted_at IS NULL" . ($dateCol ? " AND $dateCol BETWEEN ? AND ?" : '');
        $p = $dateCol ? [Tenant::id(), $f['from'], $f['to']] : [Tenant::id()];
        $ids = Auth::visibleUserIds();
        if ($ids) {
            $sql .= ' AND d.owner_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $p = [...$p, ...$ids];
        }
        if ($f['owner_id']) {
            $sql .= ' AND d.owner_id = ?';
            $p[] = $f['owner_id'];
        }
        if ($f['team_id']) {
            $sql .= ' AND d.owner_id IN (SELECT id FROM users WHERE organization_id = ? AND team_id = ?)';
            $p[] = Tenant::id();
            $p[] = $f['team_id'];
        }
        return [$sql, $p];
    }

    private function periodExpr(string $col, array $f): string
    {
        $local = "DATE_ADD($col, INTERVAL " . (int) $f['offset'] . ' SECOND)';
        return match ($f['group']) {
            'week' => "DATE_FORMAT($local, '%x-W%v')",
            'month' => "DATE_FORMAT($local, '%Y-%m')",
            default => "DATE($local)",
        };
    }

    /** List of period labels covering the range. */
    private function periods(array $f): array
    {
        $out = [];
        $t = new \DateTime($f['from_date']);
        $end = new \DateTime($f['to_date']);
        while ($t <= $end && count($out) < 800) {
            $k = match ($f['group']) { 'week' => $t->format('o-\WW'), 'month' => $t->format('Y-m'), default => $t->format('Y-m-d') };
            $out[$k] = $k;
            $t->modify('+1 day');
        }
        return array_values($out);
    }

    private static function pct(int|float $a, int|float $b): float
    {
        return $b > 0 ? round(100 * $a / $b, 1) : 0.0;
    }

    /** @return array{kpis?:array, chart?:array, chart2?:array, headers:array, rows:array, note?:string} */
    public function compute(string $tab, array $f): array
    {
        [$w, $p] = $this->leadWhere($f);
        $org = Tenant::id();
        switch ($tab) {
            case 'overview':
                $row = DB::first("SELECT COUNT(*) total, SUM(COALESCE(s.is_won,0)) won, SUM(COALESCE(s.is_lost,0)) lost,
                    SUM(l.meta_lead_id IS NOT NULL) meta, AVG(CASE WHEN l.last_contacted_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, l.created_at, l.last_contacted_at) END) resp
                    FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id WHERE $w", $p);
                $won = $pipeline = 0.0;
                if (Modules::enabled('deals')) {
                    [$dw, $dp] = $this->dealWhere($f, 'd.won_at');
                    $won = (float) DB::value("SELECT COALESCE(SUM(d.value),0) FROM deals d WHERE $dw AND d.status = 'won'", $dp);
                    [$dw2, $dp2] = $this->dealWhere($f, '');
                    $pipeline = (float) DB::value("SELECT COALESCE(SUM(d.value),0) FROM deals d WHERE $dw2 AND d.status = 'open'", $dp2);
                }
                $total = (int) $row['total'];
                $resp = $row['resp'] !== null ? (float) $row['resp'] : null;
                $kpis = [
                    'Total leads' => number_format($total), 'Converted' => number_format((int) $row['won']), 'Conversion rate' => self::pct((int) $row['won'], $total) . '%',
                    'Lost leads' => number_format((int) $row['lost']), 'Meta ad leads' => number_format((int) $row['meta']),
                    'Avg first response' => $resp === null ? '—' : ($resp < 60 ? round($resp) . ' min' : round($resp / 60, 1) . ' h'),
                ];
                if (Modules::enabled('deals')) {
                    $kpis['Revenue won'] = money($won);
                    $kpis['Open pipeline'] = money($pipeline);
                }
                $pe = $this->periodExpr('l.created_at', $f);
                $trend = [];
                foreach (DB::select("SELECT $pe k, COUNT(*) c, SUM(COALESCE(s.is_won,0)) won FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id WHERE $w GROUP BY k", $p) as $r) {
                    $trend[$r['k']] = $r;
                }
                $labels = $this->periods($f);
                return [
                    'kpis' => $kpis,
                    'chart' => ['type' => 'line', 'labels' => $labels, 'datasets' => [
                        ['label' => 'Leads', 'data' => array_map(fn ($k) => (int) ($trend[$k]['c'] ?? 0), $labels)],
                        ['label' => 'Converted', 'data' => array_map(fn ($k) => (int) ($trend[$k]['won'] ?? 0), $labels)],
                    ]],
                    'headers' => ['period' => 'Period', 'leads' => 'Leads', 'converted' => 'Converted'],
                    'rows' => array_map(fn ($k) => ['period' => $k, 'leads' => (int) ($trend[$k]['c'] ?? 0), 'converted' => (int) ($trend[$k]['won'] ?? 0)], $labels),
                ];

            case 'sources':
                $rows = DB::select("SELECT COALESCE(src.name, 'Unknown') source, COALESCE(src.color,'#94a3b8') color, COUNT(*) leads,
                    SUM(COALESCE(s.is_won,0)) converted, SUM(COALESCE(s.is_lost,0)) lost, COALESCE(SUM(l.value),0) value
                    FROM leads l LEFT JOIN lead_sources src ON src.id = l.source_id LEFT JOIN lead_statuses s ON s.id = l.status_id
                    WHERE $w GROUP BY source, color ORDER BY leads DESC", $p);
                foreach ($rows as &$r) {
                    $r['rate'] = self::pct((int) $r['converted'], (int) $r['leads']) . '%';
                }
                unset($r);
                return [
                    'chart' => ['type' => 'doughnut', 'labels' => array_column($rows, 'source'), 'datasets' => [['label' => 'Leads', 'data' => array_map('intval', array_column($rows, 'leads')), 'colors' => array_column($rows, 'color')]]],
                    'headers' => ['source' => 'Source', 'leads' => 'Leads', 'converted' => 'Converted', 'rate' => 'Conversion', 'lost' => 'Lost', 'value' => 'Lead value'],
                    'rows' => $rows,
                ];

            case 'platforms':
                $rows = DB::select("SELECT CASE WHEN l.meta_lead_id IS NULL THEN 'Other channels' WHEN l.meta_platform = 'ig' THEN 'Instagram' ELSE 'Facebook' END platform,
                    COUNT(*) leads, SUM(COALESCE(s.is_won,0)) converted, SUM(COALESCE(s.is_lost,0)) lost
                    FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id WHERE $w GROUP BY platform ORDER BY leads DESC", $p);
                foreach ($rows as &$r) {
                    $r['rate'] = self::pct((int) $r['converted'], (int) $r['leads']) . '%';
                }
                unset($r);
                $colors = ['Facebook' => '#1877f2', 'Instagram' => '#e1306c', 'Other channels' => '#94a3b8'];
                return [
                    'chart' => ['type' => 'doughnut', 'labels' => array_column($rows, 'platform'), 'datasets' => [['label' => 'Leads', 'data' => array_map('intval', array_column($rows, 'leads')), 'colors' => array_map(fn ($x) => $colors[$x], array_column($rows, 'platform'))]]],
                    'headers' => ['platform' => 'Platform', 'leads' => 'Leads', 'converted' => 'Converted', 'rate' => 'Conversion', 'lost' => 'Lost'],
                    'rows' => $rows,
                ];

            case 'campaigns':
                $rows = DB::select("SELECT COALESCE(l.meta_campaign_name, l.meta_campaign_id) campaign, l.meta_campaign_id campaign_id, COUNT(*) leads,
                    SUM(l.meta_platform = 'fb') facebook, SUM(l.meta_platform = 'ig') instagram, SUM(COALESCE(s.is_won,0)) converted
                    FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id WHERE $w AND l.meta_campaign_id IS NOT NULL
                    GROUP BY campaign, campaign_id ORDER BY leads DESC LIMIT 200", $p);
                foreach ($rows as &$r) {
                    $r['rate'] = self::pct((int) $r['converted'], (int) $r['leads']) . '%';
                }
                unset($r);
                $top = array_slice($rows, 0, 10);
                return [
                    'chart' => ['type' => 'bar', 'horizontal' => true, 'stacked' => true, 'labels' => array_map(fn ($x) => str_limit((string) $x, 34), array_column($top, 'campaign')),
                        'datasets' => [['label' => 'Facebook', 'data' => array_map('intval', array_column($top, 'facebook')), 'color' => '#1877f2'], ['label' => 'Instagram', 'data' => array_map('intval', array_column($top, 'instagram')), 'color' => '#e1306c']]],
                    'headers' => ['campaign' => 'Campaign', 'campaign_id' => 'Campaign ID', 'leads' => 'Leads', 'facebook' => 'Facebook', 'instagram' => 'Instagram', 'converted' => 'Converted', 'rate' => 'Conversion'],
                    'rows' => $rows,
                ];

            case 'forms':
                $rows = DB::select("SELECT COALESCE(mf.name, l.meta_form_id) form, l.meta_form_id form_id, COALESCE(mp.name, l.meta_page_id) page, COUNT(*) leads,
                    SUM(COALESCE(s.is_won,0)) converted, MAX(l.created_at) last_lead
                    FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id
                    LEFT JOIN meta_forms mf ON mf.organization_id = l.organization_id AND mf.form_id = l.meta_form_id
                    LEFT JOIN meta_pages mp ON mp.organization_id = l.organization_id AND mp.page_id = l.meta_page_id
                    WHERE $w AND l.meta_form_id IS NOT NULL GROUP BY form, form_id, page ORDER BY leads DESC LIMIT 200", $p);
                foreach ($rows as &$r) {
                    $r['rate'] = self::pct((int) $r['converted'], (int) $r['leads']) . '%';
                    $r['last_lead'] = fmt_datetime($r['last_lead']);
                }
                unset($r);
                return [
                    'chart' => ['type' => 'bar', 'labels' => array_map(fn ($x) => str_limit((string) $x, 24), array_column(array_slice($rows, 0, 12), 'form')), 'datasets' => [['label' => 'Leads', 'data' => array_map('intval', array_column(array_slice($rows, 0, 12), 'leads'))]]],
                    'headers' => ['form' => 'Form', 'form_id' => 'Form ID', 'page' => 'Facebook page', 'leads' => 'Leads', 'converted' => 'Converted', 'rate' => 'Conversion', 'last_lead' => 'Last lead'],
                    'rows' => $rows,
                ];

            case 'employees':
                $rows = DB::select("SELECT u.id, u.name, COUNT(l.id) assigned, SUM(l.last_contacted_at IS NOT NULL) contacted, SUM(COALESCE(s.is_won,0)) converted,
                    AVG(CASE WHEN l.last_contacted_at IS NOT NULL THEN TIMESTAMPDIFF(MINUTE, COALESCE(l.assigned_at, l.created_at), l.last_contacted_at) END) resp
                    FROM leads l JOIN users u ON u.id = l.owner_id LEFT JOIN lead_statuses s ON s.id = l.status_id
                    WHERE $w GROUP BY u.id, u.name ORDER BY converted DESC, assigned DESC", $p);
                $dealWon = $tasks = [];
                if (Modules::enabled('deals')) {
                    [$dw, $dp] = $this->dealWhere($f, 'd.won_at');
                    foreach (DB::select("SELECT d.owner_id, COALESCE(SUM(d.value),0) v FROM deals d WHERE $dw AND d.status = 'won' GROUP BY d.owner_id", $dp) as $r) {
                        $dealWon[(int) $r['owner_id']] = (float) $r['v'];
                    }
                }
                if (Modules::enabled('tasks')) {
                    foreach (DB::select("SELECT assigned_to, COUNT(*) c FROM tasks WHERE organization_id = ? AND status = 'completed' AND completed_at BETWEEN ? AND ? GROUP BY assigned_to", [$org, $f['from'], $f['to']]) as $r) {
                        $tasks[(int) $r['assigned_to']] = (int) $r['c'];
                    }
                }
                foreach ($rows as &$r) {
                    $r['rate'] = self::pct((int) $r['converted'], (int) $r['assigned']) . '%';
                    $r['response'] = $r['resp'] === null ? '—' : ((float) $r['resp'] < 60 ? round((float) $r['resp']) . ' min' : round((float) $r['resp'] / 60, 1) . ' h');
                    $r['deals_won'] = money($dealWon[(int) $r['id']] ?? 0);
                    $r['tasks_done'] = $tasks[(int) $r['id']] ?? 0;
                    unset($r['resp']);
                }
                unset($r);
                return [
                    'chart' => ['type' => 'bar', 'labels' => array_column($rows, 'name'), 'datasets' => [
                        ['label' => 'Assigned', 'data' => array_map('intval', array_column($rows, 'assigned'))],
                        ['label' => 'Converted', 'data' => array_map('intval', array_column($rows, 'converted'))],
                    ]],
                    'headers' => ['name' => 'Employee', 'assigned' => 'Leads assigned', 'contacted' => 'Contacted', 'converted' => 'Converted', 'rate' => 'Conversion', 'response' => 'Avg first response', 'deals_won' => 'Deals won', 'tasks_done' => 'Tasks completed'],
                    'rows' => $rows,
                ];

            case 'funnel':
                $counts = [];
                foreach (DB::select("SELECT l.status_id, COUNT(*) c FROM leads l WHERE $w GROUP BY l.status_id", $p) as $r) {
                    $counts[(int) $r['status_id']] = (int) $r['c'];
                }
                $total = array_sum($counts);
                $rows = [];
                foreach (DB::select('SELECT id, name, color, is_won, is_lost FROM lead_statuses WHERE organization_id = ? ORDER BY sort_order', [$org]) as $s) {
                    $c = $counts[(int) $s['id']] ?? 0;
                    $rows[] = ['status' => $s['name'], 'color' => $s['color'], 'leads' => $c, 'share' => self::pct($c, $total) . '%', 'type' => $s['is_won'] ? 'Won' : ($s['is_lost'] ? 'Lost' : 'Open')];
                }
                return [
                    'chart' => ['type' => 'bar', 'horizontal' => true, 'labels' => array_column($rows, 'status'), 'datasets' => [['label' => 'Leads', 'data' => array_column($rows, 'leads'), 'colors' => array_column($rows, 'color')]]],
                    'headers' => ['status' => 'Status', 'type' => 'Stage type', 'leads' => 'Leads', 'share' => 'Share'],
                    'rows' => $rows, 'note' => 'Shows the current status of leads created in the selected period.',
                ];

            case 'lost':
                $rows = DB::select("SELECT COALESCE(NULLIF(l.lost_reason,''), 'No reason given') reason, COUNT(*) leads, COALESCE(SUM(l.value),0) value
                    FROM leads l JOIN lead_statuses s ON s.id = l.status_id AND s.is_lost = 1 WHERE $w GROUP BY reason ORDER BY leads DESC", $p);
                return [
                    'chart' => ['type' => 'doughnut', 'labels' => array_column($rows, 'reason'), 'datasets' => [['label' => 'Leads', 'data' => array_map('intval', array_column($rows, 'leads'))]]],
                    'headers' => ['reason' => 'Lost reason', 'leads' => 'Leads', 'value' => 'Lead value'],
                    'rows' => $rows,
                ];

            case 'pipeline':
                [$dw, $dp] = $this->dealWhere($f, '');
                $rows = DB::select("SELECT pl.name pipeline, st.name stage, st.color color, st.probability, COUNT(d.id) deals, COALESCE(SUM(d.value),0) value,
                    COALESCE(SUM(d.value * d.probability / 100),0) weighted
                    FROM pipeline_stages st JOIN pipelines pl ON pl.id = st.pipeline_id
                    LEFT JOIN deals d ON d.stage_id = st.id AND d.status = 'open' AND $dw
                    WHERE st.organization_id = ? AND st.is_won = 0 AND st.is_lost = 0
                    GROUP BY pl.id, pl.name, st.id, st.name, st.color, st.probability, pl.sort_order, st.sort_order ORDER BY pl.sort_order, st.sort_order", [...$dp, $org]);
                foreach ($rows as &$r) {
                    $r['value'] = round((float) $r['value'], 2);
                    $r['weighted'] = round((float) $r['weighted'], 2);
                }
                unset($r);
                return [
                    'chart' => ['type' => 'bar', 'labels' => array_map(fn ($r) => $r['stage'], $rows), 'datasets' => [
                        ['label' => 'Value', 'data' => array_column($rows, 'value')], ['label' => 'Weighted', 'data' => array_column($rows, 'weighted')],
                    ]],
                    'headers' => ['pipeline' => 'Pipeline', 'stage' => 'Stage', 'probability' => 'Probability %', 'deals' => 'Open deals', 'value' => 'Value', 'weighted' => 'Weighted value'],
                    'rows' => $rows, 'note' => 'Open deals currently in each stage (date range not applied).',
                ];

            case 'revenue':
                [$dw, $dp] = $this->dealWhere($f, 'd.won_at');
                $pe = $this->periodExpr('d.won_at', $f);
                $map = [];
                foreach (DB::select("SELECT $pe k, COUNT(*) c, COALESCE(SUM(d.value),0) v FROM deals d WHERE $dw AND d.status = 'won' GROUP BY k", $dp) as $r) {
                    $map[$r['k']] = $r;
                }
                $labels = $this->periods($f);
                $rows = array_map(fn ($k) => ['period' => $k, 'deals' => (int) ($map[$k]['c'] ?? 0), 'revenue' => round((float) ($map[$k]['v'] ?? 0), 2)], $labels);
                return [
                    'kpis' => ['Revenue won' => money(array_sum(array_column($rows, 'revenue'))), 'Deals won' => number_format(array_sum(array_column($rows, 'deals')))],
                    'chart' => ['type' => 'bar', 'labels' => $labels, 'datasets' => [['label' => 'Revenue', 'data' => array_column($rows, 'revenue')]]],
                    'headers' => ['period' => 'Period', 'deals' => 'Deals won', 'revenue' => 'Revenue'],
                    'rows' => $rows,
                ];

            case 'followups':
                $sql = "SELECT u.name, COUNT(*) due, SUM(t.status = 'completed' AND t.completed_at <= t.due_at) on_time,
                    SUM(t.status = 'completed' AND t.completed_at > t.due_at) late, SUM(t.status IN ('pending','in_progress') AND t.due_at < UTC_TIMESTAMP()) overdue
                    FROM tasks t LEFT JOIN users u ON u.id = t.assigned_to
                    WHERE t.organization_id = ? AND t.type = 'follow_up' AND t.due_at BETWEEN ? AND ?";
                $tp = [$org, $f['from'], $f['to']];
                $ids = Auth::visibleUserIds();
                if ($ids) {
                    $sql .= ' AND t.assigned_to IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                    $tp = [...$tp, ...$ids];
                }
                if ($f['owner_id']) {
                    $sql .= ' AND t.assigned_to = ?';
                    $tp[] = $f['owner_id'];
                }
                $rows = DB::select($sql . ' GROUP BY u.name ORDER BY due DESC', $tp);
                foreach ($rows as &$r) {
                    $r['name'] ??= 'Unassigned';
                    $r['on_time_rate'] = self::pct((int) $r['on_time'], (int) $r['due']) . '%';
                }
                unset($r);
                $tot = ['due' => array_sum(array_column($rows, 'due')), 'on_time' => array_sum(array_column($rows, 'on_time')), 'late' => array_sum(array_column($rows, 'late')), 'overdue' => array_sum(array_column($rows, 'overdue'))];
                return [
                    'kpis' => ['Follow-ups due' => number_format($tot['due']), 'Done on time' => number_format($tot['on_time']), 'Done late' => number_format($tot['late']), 'Overdue' => number_format($tot['overdue']), 'On-time rate' => self::pct($tot['on_time'], $tot['due']) . '%'],
                    'chart' => ['type' => 'bar', 'stacked' => true, 'labels' => array_column($rows, 'name'), 'datasets' => [
                        ['label' => 'On time', 'data' => array_map('intval', array_column($rows, 'on_time')), 'color' => '#10b981'],
                        ['label' => 'Late', 'data' => array_map('intval', array_column($rows, 'late')), 'color' => '#f59e0b'],
                        ['label' => 'Overdue', 'data' => array_map('intval', array_column($rows, 'overdue')), 'color' => '#ef4444'],
                    ]],
                    'headers' => ['name' => 'Employee', 'due' => 'Follow-ups due', 'on_time' => 'On time', 'late' => 'Late', 'overdue' => 'Overdue', 'on_time_rate' => 'On-time rate'],
                    'rows' => $rows,
                ];
        }
        throw new HttpException(404, 'Unknown report.');
    }
}
