<?php
use App\Core\View;
use App\Services\Helpdesk;

$f = $filters;
$fv = fn (string $k) => is_scalar($f[$k] ?? null) ? (string) $f[$k] : '';
$tabCounts = ['' => $stats['open'], 'mine' => $stats['mine'], 'unassigned' => $stats['unassigned'], 'overdue' => $stats['overdue']];
$hasFilters = $fv('q') !== '' || $fv('status') !== '' || $fv('priority') !== '' || $fv('assignee') !== '' || $fv('category') !== '';
?>
<style>
  .tk-stats .stat { min-height: 0; gap: 10px; }
  .tk-stats .stat-value { font-size: clamp(30px, 2.6vw, 40px); }
  .tk-tab-count { display: inline-grid; place-items: center; min-width: 22px; height: 22px; padding: 0 7px; border-radius: 999px; background: var(--surface-3); color: var(--text-2); font-size: 11.5px; font-weight: 700; }
  .tabs .active .tk-tab-count { background: color-mix(in srgb, var(--on-ink) 18%, transparent); color: var(--on-ink); }
  .tk-num { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; color: var(--text-3); font-weight: 600; }
  .tk-sla { font-size: 12px; font-weight: 600; white-space: nowrap; }
</style>

<div class="page-head">
  <div>
    <h1>Support tickets</h1>
    <p><?= number_format($stats['open']) ?> open<?= $stats['overdue'] ? ' · <span class="text-danger">' . number_format($stats['overdue']) . ' overdue</span>' : '' ?><?= $canAssign || !\App\Core\Auth::visibleUserIds() ? ' · ' . number_format($stats['unassigned']) . ' unassigned' : '' ?></p>
  </div>
  <div class="page-actions">
    <?php if (can('tickets.edit')): ?><button class="btn" data-modal-open="m-sla"><?= icon('timer', 'sm') ?> SLA targets</button><?php endif; ?>
    <?php if (can('tickets.create')): ?><a href="<?= e(url('/tickets/create')) ?>" class="btn btn-primary"><?= icon('plus', 'sm') ?> New ticket</a><?php endif; ?>
  </div>
</div>

<div class="grid grid-4 mb-2 tk-stats">
  <a class="card stat dark" href="<?= e(url('/tickets')) ?>" style="text-decoration:none">
    <div class="stat-top"><span class="stat-icon"><?= icon('inbox') ?></span><span class="stat-label">Open tickets</span></div>
    <div class="stat-value"><?= number_format($stats['open']) ?></div>
    <div class="stat-delta"><?= number_format($stats['mine']) ?> assigned to you</div>
  </a>
  <a class="card stat" href="<?= e(url('/tickets', ['view' => 'overdue'])) ?>" style="text-decoration:none;color:inherit">
    <div class="stat-top"><span class="stat-icon" <?= $stats['overdue'] ? 'style="background:color-mix(in srgb,var(--danger) 14%,var(--surface));color:var(--danger)"' : '' ?>><?= icon('alarm-clock') ?></span><span class="stat-label">Overdue</span></div>
    <div class="stat-value"><?= number_format($stats['overdue']) ?></div>
    <div class="stat-delta <?= $stats['overdue'] ? 'down' : '' ?>"><?= $stats['overdue'] ? 'Past their SLA due time' : 'Everything within SLA' ?></div>
  </a>
  <a class="card stat lime" href="<?= e(url('/tickets', ['view' => 'done'])) ?>" style="text-decoration:none">
    <div class="stat-top"><span class="stat-icon"><?= icon('check-circle-2') ?></span><span class="stat-label">Resolved this week</span></div>
    <div class="stat-value"><?= number_format($stats['resolved_week']) ?></div>
    <div class="stat-delta">Since Monday</div>
  </a>
  <div class="card stat">
    <div class="stat-top"><span class="stat-icon"><?= icon('reply') ?></span><span class="stat-label">Avg first response</span></div>
    <div class="stat-value"><?= e(Helpdesk::duration($stats['avg_first_response'])) ?></div>
    <div class="stat-delta">Tickets from the last 30 days</div>
  </div>
</div>

<div class="tabs">
  <?php foreach ($views as $k => $label): if ($k === 'unassigned' && !$canAssign && \App\Core\Auth::visibleUserIds()) { continue; } ?>
    <a href="<?= e(url('/tickets') . qs(['view' => $k ?: null, 'page' => null])) ?>" class="<?= $view === $k ? 'active' : '' ?>"><?= e($label) ?><?php if (isset($tabCounts[$k])): ?> <span class="tk-tab-count"><?= number_format($tabCounts[$k]) ?></span><?php endif; ?></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <form class="filters" method="get" action="<?= e(url('/tickets')) ?>">
    <?php if ($view !== ''): ?><input type="hidden" name="view" value="<?= e($view) ?>"><?php endif; ?>
    <input type="search" name="q" class="grow" value="<?= e($fv('q')) ?>" placeholder="Search number, subject, requester…" aria-label="Search tickets">
    <select name="status" data-autosubmit aria-label="Status">
      <option value=""><?= $view === 'done' ? 'Resolved or closed' : 'Any open status' ?></option>
      <?php foreach (Helpdesk::STATUSES as $k => [$label]): ?><option value="<?= e($k) ?>" <?= selected($k, $fv('status')) ?>><?= e($label) ?></option><?php endforeach; ?>
    </select>
    <select name="priority" data-autosubmit aria-label="Priority">
      <option value="">Any priority</option>
      <?php foreach (Helpdesk::PRIORITIES as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $fv('priority')) ?>><?= e($label) ?></option><?php endforeach; ?>
    </select>
    <select name="assignee" data-autosubmit aria-label="Assignee">
      <option value="">Any assignee</option>
      <option value="me" <?= selected('me', $fv('assignee')) ?>>Me</option>
      <?php if ($canAssign || !\App\Core\Auth::visibleUserIds()): ?><option value="none" <?= selected('none', $fv('assignee')) ?>>Unassigned</option><?php endif; ?>
      <?php if (\App\Core\Auth::scope() !== 'own'): foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $fv('assignee')) ?>><?= e($u['name']) ?></option><?php endforeach; endif; ?>
    </select>
    <select name="category" data-autosubmit aria-label="Category">
      <option value="">Any category</option>
      <?php foreach ($categories as $cat): ?><option value="<?= e($cat) ?>" <?= selected($cat, $fv('category')) ?>><?= e($cat) ?></option><?php endforeach; ?>
    </select>
    <?php if ($hasFilters): ?><a href="<?= e(url('/tickets', $view !== '' ? ['view' => $view] : [])) ?>" class="btn btn-sm btn-ghost">Reset</a><?php endif; ?>
  </form>

  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('life-buoy') ?><h3>No tickets here</h3>
      <p><?= $hasFilters ? 'Try clearing the filters.' : ($view === 'overdue' ? 'Nothing is past its SLA. Nice work.' : 'New support requests will show up here.') ?></p>
      <?php if (can('tickets.create') && !$hasFilters): ?><a class="btn btn-primary" href="<?= e(url('/tickets/create')) ?>"><?= icon('plus', 'sm') ?> New ticket</a><?php endif; ?>
    </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr>
        <th>Ticket</th><th>Status</th><th>Priority</th><th class="hide-sm">Requester</th><th>Assignee</th><th>SLA</th><th class="hide-sm">Updated</th>
      </tr></thead>
      <tbody>
      <?php foreach ($p['data'] as $t): [$slaText, $slaColor] = Helpdesk::slaLabel($t); [$stLabel, $stColor] = Helpdesk::STATUSES[$t['status']]; ?>
        <tr>
          <td><div class="cell-main"><div style="min-width:0">
            <span class="tk-num"><?= e($t['number']) ?></span>
            <a href="<?= e(url('/tickets/' . $t['id'])) ?>"><?= e(str_limit($t['subject'], 80)) ?></a>
            <div class="sub truncate"><?= e(implode(' · ', array_filter([$t['category'], Helpdesk::CHANNELS[$t['channel']] ?? null]))) ?></div>
          </div></div></td>
          <td><?= badge($stLabel, $stColor) ?></td>
          <td><span class="badge priority-<?= e($t['priority']) ?>"><?= e(Helpdesk::PRIORITIES[$t['priority']]) ?></span></td>
          <td class="hide-sm small"><?= e($t['requester_name'] ?: ($t['requester_email'] ?: '—')) ?><?php if ($t['requester_name'] && $t['requester_email']): ?><div class="xs subtle truncate"><?= e($t['requester_email']) ?></div><?php endif; ?></td>
          <td class="small"><?= $t['assignee_name'] ? e($t['assignee_name']) : '<span class="subtle">Unassigned</span>' ?></td>
          <td><span class="tk-sla" style="color:<?= e($slaColor) ?>" title="<?= e($t['due_at'] ? 'Due ' . fmt_datetime($t['due_at']) : '') ?>"><?= e($slaText) ?></span></td>
          <td class="hide-sm small nowrap" title="<?= e(fmt_datetime($t['updated_at'])) ?>"><?= e(time_ago($t['updated_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= View::partial('partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>

<?php if (can('tickets.edit')): ?>
<div class="modal-backdrop" id="m-sla"><div class="modal sm">
  <form method="post" action="<?= e(url('/tickets/settings')) ?>">
    <?= csrf_field() ?>
    <div class="modal-head"><h3>SLA targets</h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
    <div class="modal-body">
      <p class="muted small">Hours from creation until a ticket is due, by priority. Changes apply to new tickets and when a ticket's priority changes.</p>
      <div class="form-grid">
        <?php foreach (Helpdesk::PRIORITIES as $k => $label): ?>
          <div class="field"><label for="sla_<?= e($k) ?>"><span class="badge priority-<?= e($k) ?>"><?= e($label) ?></span></label>
            <input type="number" id="sla_<?= e($k) ?>" name="sla_<?= e($k) ?>" min="1" max="<?= Helpdesk::MAX_SLA_HOURS ?>" required value="<?= (int) $sla[$k] ?>"><?= error_for('sla_' . $k) ?></div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Save targets</button></div>
  </form>
</div></div>
<?php endif; ?>
