<?php
declare(strict_types=1);

namespace App\Controllers\Org;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\DB;
use App\Core\Request;
use App\Core\Response;
use App\Core\Tenant;
use App\Core\ValidationException;
use App\Models\SalesTarget;
use App\Services\Audit;
use App\Services\SalesTargets;
use App\Services\TenantGuard;

/**
 * Sales Targets: monthly targets per employee and metric with live progress.
 * targets.view sees own (or own team for team-scope roles); targets.manage / org admins see and edit everyone.
 */
final class SalesTargetController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::authorize('targets.view');
        $period = SalesTargets::period($request->str('month'));
        $metric = $request->str('metric', 'revenue');
        if (!isset(SalesTargets::METRICS[$metric])) {
            $metric = 'revenue';
        }
        $board = SalesTargets::board($period, SalesTargets::visibleUserIds());
        $prevHasTargets = SalesTargets::canManage()
            && (bool) DB::value('SELECT 1 FROM sales_targets WHERE organization_id = ? AND period_month = ? LIMIT 1', [Tenant::id(), SalesTargets::period($period['prev'])['date']]);
        return $this->view('org/targets/index', [
            'title' => 'Sales targets',
            'period' => $period,
            'metric' => $metric,
            'board' => $board,
            'months' => SalesTargets::monthOptions($period),
            'canManage' => SalesTargets::canManage(),
            'prevHasTargets' => $prevHasTargets,
            'meId' => (int) Auth::id(),
        ]);
    }

    /** Bulk save: targets[user_id][metric] = value; an empty value removes that target. */
    public function save(Request $request): Response
    {
        Auth::authorize('targets.manage');
        $period = SalesTargets::period($request->str('month'), true);
        $input = $request->input('targets');
        if (!is_array($input) || !$input) {
            throw new ValidationException(['targets' => 'Enter at least one target.']);
        }
        $errors = [];
        $wanted = [];
        foreach ($input as $userId => $values) {
            $uid = TenantGuard::id('users', (string) $userId, 'targets', 'Employee');
            if ($uid === null || !is_array($values)) {
                throw new ValidationException(['targets' => 'Employee is invalid.']);
            }
            foreach (SalesTargets::METRICS as $metric => [$label, , $isMoney]) {
                if (!array_key_exists($metric, $values)) {
                    continue;
                }
                $raw = is_scalar($values[$metric]) ? trim((string) $values[$metric]) : null;
                $field = "targets.$uid.$metric";
                if ($raw === null) {
                    $errors[$field] = "$label target is invalid.";
                    continue;
                }
                if ($raw === '') {
                    $wanted[$uid][$metric] = null;
                    continue;
                }
                if (!is_numeric($raw) || (float) $raw < 0) {
                    $errors[$field] = "$label target must be a number of zero or more.";
                } elseif ((float) $raw > SalesTargets::MAX_VALUE) {
                    $errors[$field] = "$label target is too large.";
                } elseif (!$isMoney && floor((float) $raw) != (float) $raw) {
                    $errors[$field] = "$label target must be a whole number.";
                } else {
                    $wanted[$uid][$metric] = round((float) $raw, 2);
                }
            }
        }
        if ($errors) {
            throw new ValidationException($errors, $request->all());
        }

        $org = Tenant::id();
        $changes = DB::transaction(function () use ($wanted, $period, $org) {
            $ids = array_keys($wanted);
            $existing = $ids ? SalesTargets::targets($period, $ids) : [];
            $names = [];
            if ($ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                foreach (DB::select("SELECT id, name FROM users WHERE organization_id = ? AND id IN ($in)", [$org, ...$ids]) as $u) {
                    $names[(int) $u['id']] = $u['name'];
                }
            }
            $changes = [];
            foreach ($wanted as $uid => $metrics) {
                foreach ($metrics as $metric => $value) {
                    $old = $existing[$uid][$metric]['value'] ?? null;
                    $key = ($names[$uid] ?? "User #$uid") . ' · ' . SalesTargets::METRICS[$metric][0];
                    if ($value === null) {
                        if ($old !== null) {
                            DB::delete('sales_targets', ['organization_id' => $org, 'user_id' => $uid, 'period_month' => $period['date'], 'metric' => $metric]);
                            $changes[$key] = ['from' => $old, 'to' => null];
                        }
                        continue;
                    }
                    if ($old !== null && abs($old - $value) < 0.005) {
                        continue;
                    }
                    DB::upsert('sales_targets', [
                        'organization_id' => $org, 'user_id' => $uid, 'period_month' => $period['date'], 'metric' => $metric,
                        'target_value' => number_format($value, 2, '.', ''), 'created_by' => Auth::id(), 'created_at' => DB::now(), 'updated_at' => DB::now(),
                    ], ['target_value', 'updated_at']);
                    $changes[$key] = ['from' => $old, 'to' => $value];
                }
            }
            return $changes;
        });

        if ($changes) {
            Audit::log('targets.updated', 'sales_target', null, 'Updated ' . count($changes) . ' sales target(s) for ' . $period['label'], $changes);
        }
        $msg = $changes ? 'Targets saved for ' . $period['label'] . '.' : 'No changes to save.';
        return $this->done($request, $msg, $this->pageUrl($request, $period['month']), ['changes' => count($changes)]);
    }

    /** Copy the previous month's targets into this month (targets already set this month are kept). */
    public function copy(Request $request): Response
    {
        Auth::authorize('targets.manage');
        $period = SalesTargets::period($request->str('month'), true);
        $prev = SalesTargets::period($period['prev']);
        $org = Tenant::id();
        $available = (int) DB::value('SELECT COUNT(*) FROM sales_targets WHERE organization_id = ? AND period_month = ?', [$org, $prev['date']]);
        if (!$available) {
            return $this->redirect($this->pageUrl($request, $period['month']), 'There are no targets in ' . $prev['label'] . ' to copy.', 'error');
        }
        $now = DB::now();
        $copied = DB::query(
            'INSERT IGNORE INTO sales_targets (organization_id, user_id, period_month, metric, target_value, created_by, created_at, updated_at)
             SELECT st.organization_id, st.user_id, ?, st.metric, st.target_value, ?, ?, ?
             FROM sales_targets st JOIN users u ON u.id = st.user_id AND u.organization_id = st.organization_id AND u.deleted_at IS NULL
             WHERE st.organization_id = ? AND st.period_month = ?',
            [$period['date'], Auth::id(), $now, $now, $org, $prev['date']]
        )->rowCount();
        Audit::log('targets.copied', 'sales_target', null, "Copied $copied sales target(s) from {$prev['label']} to {$period['label']}");
        $msg = $copied
            ? "Copied $copied target" . ($copied === 1 ? '' : 's') . " from {$prev['label']}."
            : "All targets from {$prev['label']} are already set for {$period['label']}.";
        return $this->done($request, $msg, $this->pageUrl($request, $period['month']), ['copied' => $copied]);
    }

    public function destroy(Request $request, int $id): Response
    {
        Auth::authorize('targets.manage');
        $t = SalesTarget::findOrFail($id);
        SalesTarget::delete($id);
        $name = (string) DB::value('SELECT name FROM users WHERE id = ? AND organization_id = ?', [(int) $t['user_id'], Tenant::id()]);
        $label = SalesTargets::METRICS[$t['metric']][0] ?? $t['metric'];
        $month = substr((string) $t['period_month'], 0, 7);
        Audit::log('targets.deleted', 'sales_target', $id, "Deleted $label target of $name for $month", ['target_value' => ['from' => (float) $t['target_value'], 'to' => null]]);
        return $this->done($request, 'Target deleted.', $this->pageUrl($request, $month));
    }

    /** Current user's progress for the month (for dashboard widgets): GET /targets/me.json?month=YYYY-MM */
    public function me(Request $request): Response
    {
        Auth::authorize('targets.view');
        $period = SalesTargets::period($request->str('month'));
        $me = (int) Auth::id();
        $board = SalesTargets::board($period, [$me]);
        $row = $board['rows'][0] ?? null;
        $metrics = [];
        foreach (SalesTargets::METRICS as $m => [$label, , $isMoney]) {
            $x = $row['metrics'][$m] ?? ['target' => null, 'achieved' => 0.0, 'pct' => null, 'status' => 'none'];
            $metrics[$m] = [
                'label' => $label, 'target' => $x['target'], 'achieved' => $x['achieved'], 'pct' => $x['pct'],
                'status' => $x['status'], 'status_label' => SalesTargets::STATUSES[$x['status']][0],
                'target_display' => SalesTargets::format($m, $x['target']), 'achieved_display' => SalesTargets::format($m, $x['achieved']),
            ];
        }
        return $this->json([
            'month' => $period['month'], 'label' => $period['label'], 'elapsed' => round($period['elapsed'], 4),
            'user_id' => $me, 'score' => $row['score'] ?? null, 'metrics' => $metrics,
        ]);
    }

    private function pageUrl(Request $request, string $month): string
    {
        $metric = $request->str('metric');
        return '/targets?' . http_build_query(['month' => $month] + (isset(SalesTargets::METRICS[$metric]) ? ['metric' => $metric] : []));
    }
}
