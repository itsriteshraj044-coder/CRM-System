<?php
use App\Core\View;
use App\Services\Projects;

$f = $filters;
$fv = fn (string $k) => is_scalar($f[$k] ?? null) ? (string) $f[$k] : '';
$tabs = ['' => 'All', 'open' => 'Open'] + array_map(fn ($s) => $s[0], Projects::STATUSES);
$hasFilters = $fv('q') !== '' || $fv('owner_id') !== '' || $fv('customer_id') !== '';
?>
<style>
  .pj-code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; color: var(--text-3); font-weight: 600; }
  .pj-tab-count { display: inline-grid; place-items: center; min-width: 22px; height: 22px; padding: 0 7px; border-radius: 999px; background: var(--surface-3); color: var(--text-2); font-size: 11.5px; font-weight: 700; }
  .tabs .active .pj-tab-count { background: color-mix(in srgb, var(--on-ink) 18%, transparent); color: var(--on-ink); }
  .pj-progress { display: flex; align-items: center; gap: 10px; min-width: 150px; }
  .pj-progress .progress { flex: 1; }
  .pj-progress span.pct { font-size: 12px; font-weight: 700; min-width: 36px; text-align: right; }
</style>

<div class="page-head">
  <div>
    <h1>Projects</h1>
    <p><?= number_format($counts['open']) ?> open · <?= number_format($counts['completed']) ?> completed</p>
  </div>
  <div class="page-actions">
    <?php if (can('projects.create')): ?><a href="<?= e(url('/projects/create')) ?>" class="btn btn-primary"><?= icon('plus', 'sm') ?> New project</a><?php endif; ?>
  </div>
</div>

<div class="tabs">
  <?php foreach ($tabs as $k => $label): ?>
    <a href="<?= e(url('/projects') . qs(['status' => $k ?: null, 'page' => null])) ?>" class="<?= $status === $k ? 'active' : '' ?>"><?= e($label) ?> <span class="pj-tab-count"><?= number_format($counts[$k] ?? 0) ?></span></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <form class="filters" method="get" action="<?= e(url('/projects')) ?>">
    <?php if ($status !== ''): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
    <input type="search" name="q" class="grow" value="<?= e($fv('q')) ?>" placeholder="Search code, name, customer…" aria-label="Search projects">
    <?php if (\App\Core\Auth::scope() !== 'own'): ?>
    <select name="owner_id" data-autosubmit aria-label="Owner">
      <option value="">Any owner</option>
      <?php foreach ($owners as $id => $name): ?><option value="<?= (int) $id ?>" <?= selected($id, $fv('owner_id')) ?>><?= e($name) ?></option><?php endforeach; ?>
    </select>
    <?php endif; ?>
    <?php if ($customers): ?>
    <select name="customer_id" data-autosubmit aria-label="Customer">
      <option value="">Any customer</option>
      <?php foreach ($customers as $id => $name): ?><option value="<?= (int) $id ?>" <?= selected($id, $fv('customer_id')) ?>><?= e($name) ?></option><?php endforeach; ?>
    </select>
    <?php endif; ?>
    <?php if ($hasFilters): ?><a href="<?= e(url('/projects', $status !== '' ? ['status' => $status] : [])) ?>" class="btn btn-sm btn-ghost">Reset</a><?php endif; ?>
  </form>

  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('folder-kanban') ?><h3>No projects here</h3>
      <p><?= $hasFilters ? 'Try clearing the filters.' : 'Start a delivery project when a deal is won, or create one from scratch.' ?></p>
      <?php if (can('projects.create') && !$hasFilters): ?><a class="btn btn-primary" href="<?= e(url('/projects/create')) ?>"><?= icon('plus', 'sm') ?> New project</a><?php endif; ?>
    </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Project</th><th>Status</th><th>Progress</th><th class="hide-sm">Customer</th><th class="hide-sm">Owner</th><th>Due</th><th class="hide-sm">Budget</th></tr></thead>
      <tbody>
      <?php foreach ($p['data'] as $row):
          [$stLabel, $stColor] = Projects::STATUSES[$row['status']];
          $pct = Projects::progress((int) $row['task_done'], (int) $row['task_total']);
          $overdue = Projects::isOverdue($row['due_date'], $row['status']); ?>
        <tr>
          <td><div style="min-width:0">
            <span class="pj-code"><?= e($row['code']) ?></span>
            <a href="<?= e(url('/projects/' . $row['id'])) ?>"><?= e(str_limit($row['name'], 80)) ?></a>
            <div class="xs subtle"><?= e(Projects::PRIORITIES[$row['priority']]) ?> priority ·<?= (int) $row['member_count'] ?> member<?= (int) $row['member_count'] === 1 ? '' : 's' ?></div>
          </div></td>
          <td><?= badge($stLabel, $stColor) ?></td>
          <td><div class="pj-progress" title="<?= (int) $row['task_done'] ?> of <?= (int) $row['task_total'] ?> tasks done">
            <div class="progress"><span style="width:<?= $pct ?>%"></span></div><span class="pct"><?= $pct ?>%</span>
          </div><div class="xs subtle"><?= (int) $row['task_done'] ?>/<?= (int) $row['task_total'] ?> tasks</div></td>
          <td class="hide-sm small"><?= $row['customer_name'] ? e($row['customer_name']) : '<span class="subtle">—</span>' ?></td>
          <td class="hide-sm small"><?= $row['owner_name'] ? e($row['owner_name']) : '<span class="subtle">—</span>' ?></td>
          <td class="small nowrap">
            <?php if ($row['due_date']): ?>
              <?= $overdue ? badge('Overdue · ' . date('M d', strtotime($row['due_date'])), '#e2483d') : e(date('M d, Y', strtotime($row['due_date']))) ?>
            <?php else: ?><span class="subtle">—</span><?php endif; ?>
          </td>
          <td class="hide-sm small nowrap"><?= $row['budget'] !== null ? e(money($row['budget'], $row['currency'])) : '<span class="subtle">—</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= View::partial('partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>
