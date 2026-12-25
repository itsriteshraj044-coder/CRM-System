<?php
use App\Services\SalesTargets;

/** @var array $period @var string $metric @var array $board @var array $months @var bool $canManage @var bool $prevHasTargets @var int $meId */
$rows = $board['rows'];
$totals = $board['totals'];
$top = $board['top'];
$fmt = fn (string $m, ?float $v): string => SalesTargets::format($m, $v);
$segs = function (?float $pct, int $n = 10): string {
    $on = $pct === null ? 0 : (int) round(max(0, min(100, $pct)) / 100 * $n);
    $out = '<div class="segbar" aria-hidden="true">';
    for ($i = 0; $i < $n; $i++) {
        $out .= '<i class="' . ($i < $on ? 'on' : '') . '"></i>';
    }
    return $out . '</div>';
};
$statusBadge = fn (string $s): string => badge(SalesTargets::STATUSES[$s][0], SalesTargets::STATUSES[$s][1]);
$who = count($rows) > 1 ? 'Team' : 'My';
$pageQs = fn (array $merge = []): string => url('/targets', array_merge(['month' => $period['month'], 'metric' => $metric], $merge));
$elapsedText = match ($period['state']) {
    'past' => 'Month closed',
    'future' => 'Upcoming month',
    default => 'Day ' . max(1, (int) ceil($period['elapsed'] * $period['days'])) . ' of ' . $period['days'] . ' · ' . (int) round($period['elapsed'] * 100) . '% of the month elapsed',
};
$oldTargets = old('targets', null);
$hasErrors = (bool) array_filter(array_keys(errors()), fn ($k) => str_starts_with((string) $k, 'targets'));
[$mLabel, $mIcon] = SalesTargets::METRICS[$metric];
?>
<style>
  .targets-picker { display: flex; gap: 6px; align-items: center; }
  .targets-picker select { height: 36px; width: auto; min-width: 160px; border-radius: 999px; font-size: 13px; }
  .targets-stat .stat-value { font-size: clamp(30px, 2.8vw, 42px); }
  .targets-top { display: flex; align-items: center; gap: 12px; }
  .targets-top .avatar { width: 46px; height: 46px; font-size: 15px; background: var(--ink); color: var(--on-ink); }
  .stat.lime .targets-top .avatar { background: #151618; color: #e7f47e; }
  .targets-grid td { padding: 6px 8px; }
  .targets-grid input { height: 36px; min-width: 96px; max-width: 150px; font-size: 13px; }
  .targets-grid th { white-space: nowrap; }
  .targets-rank { width: 26px; height: 26px; border-radius: 50%; display: inline-grid; place-items: center; font-size: 12px; font-weight: 700; background: var(--surface); color: var(--text-2); flex-shrink: 0; }
  .targets-rank.first { background: var(--lime); color: var(--on-lime); }
</style>

<div class="page-head">
  <div><h1>Sales targets</h1><p><?= e($period['label']) ?> · <?= e($elapsedText) ?></p></div>
  <div class="page-actions">
    <form class="targets-picker" method="get" action="<?= e(url('/targets')) ?>">
      <input type="hidden" name="metric" value="<?= e($metric) ?>">
      <a class="btn btn-sm btn-icon" href="<?= e($pageQs(['month' => $period['prev']])) ?>" aria-label="Previous month" title="Previous month"><?= icon('chevron-left', 'sm') ?></a>
      <select name="month" aria-label="Month" onchange="this.form.submit()">
        <?php foreach ($months as $k => $l): ?><option value="<?= e($k) ?>" <?= selected($k, $period['month']) ?>><?= e($l) ?></option><?php endforeach; ?>
      </select>
      <a class="btn btn-sm btn-icon" href="<?= e($pageQs(['month' => $period['next']])) ?>" aria-label="Next month" title="Next month"><?= icon('chevron-right', 'sm') ?></a>
      <?php if ($period['month'] !== $period['current']): ?><a class="btn btn-sm btn-ghost" href="<?= e($pageQs(['month' => $period['current']])) ?>">This month</a><?php endif; ?>
      <noscript><button class="btn btn-sm">Go</button></noscript>
    </form>
    <?php if ($canManage): ?>
      <?php if ($prevHasTargets): ?>
      <form method="post" action="<?= e(url('/targets/copy')) ?>" data-confirm="Copy last month's targets into <?= e($period['label']) ?>? Targets already set for this month are kept.">
        <?= csrf_field() ?><input type="hidden" name="month" value="<?= e($period['month']) ?>"><input type="hidden" name="metric" value="<?= e($metric) ?>">
        <button class="btn btn-sm"><?= icon('copy', 'sm') ?> Copy previous month</button>
      </form>
      <?php endif; ?>
      <button class="btn btn-sm btn-primary" data-modal-open="targets-modal"><?= icon('target', 'sm') ?> Set targets</button>
    <?php endif; ?>
  </div>
</div>

<?php if (!$rows): ?>
  <div class="card"><div class="empty"><?= icon('target') ?><h3>No employees to show</h3><p>Targets appear here once employees are added.</p></div></div>
<?php else: ?>

<div class="grid grid-4 mb-2">
  <?php $t = $totals['revenue']; ?>
  <div class="card stat dark targets-stat">
    <div class="stat-top"><span class="stat-icon"><?= icon('trending-up') ?></span><span class="stat-label"><?= e($who) ?> revenue</span></div>
    <div>
      <div class="stat-value"><?= e($fmt('revenue', $t['achieved'])) ?><?php if ($t['pct'] !== null): ?><span class="stat-pill"><?= e((string) $t['pct']) ?>%</span><?php endif; ?></div>
      <div class="stat-delta mt-1"><?= $t['target'] > 0 ? 'of ' . e($fmt('revenue', $t['target'])) . ' target · ' . e(SalesTargets::STATUSES[$t['status']][0]) : 'No revenue target set' ?></div>
    </div>
    <?= $segs($t['pct']) ?>
  </div>
  <?php foreach (['deals_won' => 'handshake', 'leads_converted' => 'badge-check'] as $m => $ic): $t = $totals[$m]; ?>
  <div class="card stat targets-stat">
    <div class="stat-top"><span class="stat-icon"><?= icon($ic) ?></span><span class="stat-label"><?= e(SalesTargets::METRICS[$m][0]) ?></span></div>
    <div>
      <div class="stat-value"><?= e($fmt($m, $t['achieved'])) ?><?php if ($t['target'] > 0): ?><small>/ <?= e($fmt($m, $t['target'])) ?></small><?php endif; ?></div>
      <div class="stat-delta mt-1"><?= $t['pct'] !== null ? e((string) $t['pct']) . '% of target · ' . e(SalesTargets::STATUSES[$t['status']][0]) : 'No target set' ?></div>
    </div>
    <?= $segs($t['pct']) ?>
  </div>
  <?php endforeach; ?>
  <div class="card stat lime targets-stat">
    <div class="stat-top"><span class="stat-icon"><?= icon('crown') ?></span><span class="stat-label">Top performer</span></div>
    <?php if ($top): ?>
      <div>
        <div class="targets-top"><span class="avatar"><?= e(initials($top['name'])) ?></span>
          <div style="min-width:0"><div class="truncate" style="font-weight:650;font-size:17px"><?= e($top['name']) ?></div><div class="stat-delta truncate"><?= e($top['team_name'] ?: ($top['job_title'] ?: 'No team')) ?></div></div></div>
        <div class="stat-delta mt-1"><?= e((string) $top['score']) ?>% average of targets reached</div>
      </div>
      <?= $segs($top['score']) ?>
    <?php else: ?>
      <div class="stat-delta">Set targets to see who is leading this month.</div>
      <?= $segs(null) ?>
    <?php endif; ?>
  </div>
</div>

<nav class="tabs" aria-label="Metric">
  <?php foreach (SalesTargets::METRICS as $k => [$label, $ic]): ?>
    <a href="<?= e($pageQs(['metric' => $k])) ?>" class="<?= $k === $metric ? 'active' : '' ?>"><?= icon($ic, 'sm') ?> <?= e($label) ?></a>
  <?php endforeach; ?>
</nav>

<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-head"><h3><span class="chip-icon"><?= icon($mIcon, 'sm') ?></span><?= e($mLabel) ?> by employee</h3>
      <span class="small subtle"><?= $metric === 'activities' ? 'Calls, emails, WhatsApp, SMS, meetings and notes' : ($metric === 'leads_converted' ? 'Leads converted during the month' : 'Deals marked won during the month') ?></span></div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Employee</th><th class="hide-sm">Team</th><th class="right">Target</th><th class="right">Achieved</th><th style="min-width:160px">Progress</th><th>Status</th><?php if ($canManage): ?><th class="actions"><span class="sr-only">Actions</span></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $x = $r['metrics'][$metric]; $pct = $x['pct'];
            $barClass = ['at_risk' => 'warn', 'missed' => 'danger'][$x['status']] ?? ''; ?>
          <tr>
            <td><div class="cell-main"><span class="avatar sm"><?= e(initials($r['name'])) ?></span>
              <div style="min-width:0"><strong><?= e($r['name']) ?></strong><?= (int) $r['id'] === $meId ? ' <span class="pill">You</span>' : '' ?><?= $r['status'] !== 'active' ? ' <span class="pill">Inactive</span>' : '' ?>
                <div class="sub truncate"><?= e($r['job_title'] ?: '') ?></div></div></div></td>
            <td class="hide-sm"><?= $r['team_name'] ? e($r['team_name']) : '<span class="subtle">—</span>' ?></td>
            <td class="right nowrap"><?= e($fmt($metric, $x['target'])) ?></td>
            <td class="right nowrap"><strong><?= e($fmt($metric, $x['achieved'])) ?></strong></td>
            <td><?php if ($pct !== null): ?><div class="flex gap-sm"><div class="progress <?= e($barClass) ?>" style="flex:1;min-width:80px"><span style="width:<?= (int) round(max(0, min(100, $pct))) ?>%"></span></div><span class="small nowrap"><?= e((string) $pct) ?>%</span></div>
              <?php else: ?><span class="small subtle">—</span><?php endif; ?></td>
            <td><?= $statusBadge($x['status']) ?></td>
            <?php if ($canManage): ?><td class="actions">
              <?php if ($x['target_id']): ?><form method="post" action="<?= e(url('/targets/' . $x['target_id'] . '/delete')) ?>" data-confirm="Delete the <?= e(strtolower($mLabel)) ?> target of <?= e($r['name']) ?> for <?= e($period['label']) ?>?" style="display:inline"><?= csrf_field() ?><input type="hidden" name="metric" value="<?= e($metric) ?>"><button class="btn btn-sm btn-ghost btn-icon" aria-label="Delete target" title="Delete target"><?= icon('trash-2', 'sm') ?></button></form><?php endif; ?>
            </td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>

  <div class="card">
    <div class="card-head"><h3><span class="chip-icon"><?= icon('trophy', 'sm') ?></span>Leaderboard</h3><span class="small subtle">Avg. % of targets</span></div>
    <div class="card-body" style="padding-top:4px">
      <?php if (!$board['leaderboard']): ?>
        <div class="empty small" style="padding:28px 10px">No targets set for <?= e($period['label']) ?>.<?php if ($canManage): ?><div class="mt-2"><button class="btn btn-sm btn-primary" data-modal-open="targets-modal">Set targets</button></div><?php endif; ?></div>
      <?php else: ?>
      <ul class="list">
        <?php foreach (array_slice($board['leaderboard'], 0, 8) as $i => $r): ?>
          <li>
            <span class="targets-rank <?= $i === 0 ? 'first' : '' ?>"><?= $i + 1 ?></span>
            <div style="flex:1;min-width:0"><div class="truncate" style="font-weight:600"><?= e($r['name']) ?></div>
              <div class="progress mt-1"><span style="width:<?= (int) round(min(100, (float) $r['score'])) ?>%"></span></div></div>
            <span class="small nowrap"><?= e((string) $r['score']) ?>%</span>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<?php if ($canManage && $rows): ?>
<div class="modal-backdrop<?= $hasErrors ? ' open' : '' ?>" id="targets-modal"><div class="modal lg"><form method="post" action="<?= e(url('/targets')) ?>">
  <div class="modal-head"><h2>Targets for <?= e($period['label']) ?></h2><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
  <?= csrf_field() ?>
  <input type="hidden" name="month" value="<?= e($period['month']) ?>"><input type="hidden" name="metric" value="<?= e($metric) ?>">
  <div class="modal-body">
    <p class="small muted" style="margin-top:0">Enter a monthly target per employee. Leave a cell blank to remove that target. Revenue is in your organization currency; the other metrics are counts.</p>
    <?php if ($hasErrors): ?><div class="field-error mb-1"><?= e((string) (array_values(array_filter(errors(), fn ($v, $k) => str_starts_with((string) $k, 'targets'), ARRAY_FILTER_USE_BOTH))[0] ?? 'Please correct the highlighted targets.')) ?></div><?php endif; ?>
    <div style="max-height:58vh;overflow:auto">
      <table class="table table-compact targets-grid">
        <thead><tr><th>Employee</th><?php foreach (SalesTargets::METRICS as [$label]): ?><th><?= e($label) ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $uid = (int) $r['id']; ?>
          <tr>
            <td><div class="cell-main"><span class="avatar sm"><?= e(initials($r['name'])) ?></span><div style="min-width:0"><strong class="truncate"><?= e($r['name']) ?></strong><div class="sub truncate"><?= e($r['team_name'] ?: '') ?></div></div></div></td>
            <?php foreach (SalesTargets::METRICS as $m => [$label, , $isMoney]):
                $cur = $r['metrics'][$m]['target'];
                $val = is_array($oldTargets) && isset($oldTargets[$uid][$m]) && is_scalar($oldTargets[$uid][$m]) ? (string) $oldTargets[$uid][$m] : ($cur === null ? '' : ($isMoney ? rtrim(rtrim(number_format($cur, 2, '.', ''), '0'), '.') : (string) (int) $cur));
                $err = error_for("targets.$uid.$m"); ?>
              <td><input type="number" name="targets[<?= $uid ?>][<?= e($m) ?>]" value="<?= e($val) ?>" min="0" step="<?= $isMoney ? '0.01' : '1' ?>" inputmode="<?= $isMoney ? 'decimal' : 'numeric' ?>" aria-label="<?= e($label) ?> target for <?= e($r['name']) ?>" placeholder="—"<?= $err ? ' aria-invalid="true" style="border-color:var(--danger)"' : '' ?>><?= $err ?></td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Save targets</button></div>
</form></div></div>
<?php endif; ?>
