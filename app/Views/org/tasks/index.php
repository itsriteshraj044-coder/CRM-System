<?php
use App\Controllers\Org\TaskController as TC;
use App\Core\View;

$f = $filters;
$typeIcons = ['todo' => 'check-square', 'call' => 'phone', 'email' => 'mail', 'meeting' => 'users', 'follow_up' => 'repeat', 'whatsapp' => 'message-circle'];
?>
<div class="page-head">
  <div><h1>Tasks</h1><p>Your follow-ups, calls and to-dos in one place.</p></div>
  <div class="page-actions">
    <a href="<?= e(url('/calendar')) ?>" class="btn"><?= icon('calendar-days', 'sm') ?> Calendar</a>
    <?php if (can('tasks.create')): ?><button class="btn btn-primary" data-modal-open="task-modal" data-task-new><?= icon('plus', 'sm') ?> New task</button><?php endif; ?>
  </div>
</div>

<div class="grid grid-4 mb-2">
  <?php foreach ([['Due today', $stats['today'], 'calendar-clock', '?due=today&view=mine'], ['Overdue', $stats['overdue'], 'alert-triangle', '?due=overdue&view=mine'], ['Completed today', $stats['done_today'], 'check-circle-2', '?status=completed&view=mine'], ['Open tasks', $stats['open'], 'list-todo', '?view=mine']] as [$label, $val, $ic, $link]): ?>
    <a class="card stat" href="<?= e(url('/tasks') . $link) ?>" style="text-decoration:none;color:inherit">
      <div class="stat-icon" <?= $label === 'Overdue' && $val ? 'style="background:color-mix(in srgb,var(--danger) 12%,transparent);color:var(--danger)"' : '' ?>><?= icon($ic) ?></div>
      <div><div class="stat-label"><?= e($label) ?></div><div class="stat-value"><?= (int) $val ?></div></div>
    </a>
  <?php endforeach; ?>
</div>

<div class="card">
  <form class="filters" method="get" action="<?= e(url('/tasks')) ?>">
    <div class="seg">
      <?php foreach (['mine' => 'My tasks', 'team' => 'Team', 'all' => 'All'] as $k => $l): ?>
        <a href="<?= e(url('/tasks') . qs(['view' => $k, 'page' => null])) ?>" class="<?= $view === $k ? 'active' : '' ?>"><?= e($l) ?></a>
      <?php endforeach; ?>
    </div>
    <input type="hidden" name="view" value="<?= e($view) ?>">
    <input type="search" name="q" class="grow" placeholder="Search tasks…" value="<?= e($f['q'] ?? '') ?>">
    <select name="status" data-autosubmit>
      <option value="open" <?= selected($f['status'] ?? 'open', 'open') ?>>Open</option>
      <?php foreach (TC::STATUSES as $k => $l): ?><option value="<?= $k ?>" <?= selected($f['status'] ?? '', $k) ?>><?= e($l) ?></option><?php endforeach; ?>
      <option value="any" <?= selected($f['status'] ?? '', 'any') ?>>Any status</option>
    </select>
    <select name="due" data-autosubmit>
      <option value="">Any due date</option>
      <?php foreach (['overdue' => 'Overdue', 'today' => 'Due today', 'week' => 'Next 7 days'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($f['due'] ?? '', $k) ?>><?= e($l) ?></option><?php endforeach; ?>
    </select>
    <select name="priority" data-autosubmit>
      <option value="">Any priority</option>
      <?php foreach (TC::PRIORITIES as $k => $l): ?><option value="<?= $k ?>" <?= selected($f['priority'] ?? '', $k) ?>><?= e($l) ?></option><?php endforeach; ?>
    </select>
    <select name="type" data-autosubmit>
      <option value="">Any type</option>
      <?php foreach (TC::TYPES as $k => $l): ?><option value="<?= $k ?>" <?= selected($f['type'] ?? '', $k) ?>><?= e($l) ?></option><?php endforeach; ?>
    </select>
    <button class="btn btn-sm" type="submit">Filter</button>
  </form>

  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('check-square') ?><h3>No tasks here</h3><p>Nothing matches these filters. Enjoy the calm, or create a new task.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th style="width:40px"></th><th>Task</th><th>Related to</th><th>Due</th><th>Priority</th><th>Assignee</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($p['data'] as $t):
          $overdue = $t['due_at'] && in_array($t['status'], ['pending', 'in_progress'], true) && strtotime($t['due_at'] . ' UTC') < time();
          $rel = $t['related_type'] ? ($related[$t['related_type'] . ':' . $t['related_id']] ?? null) : null;
          $json = ['id' => $t['id'], 'title' => $t['title'], 'description' => $t['description'], 'type' => $t['type'], 'priority' => $t['priority'], 'status' => $t['status'],
              'due_at' => to_local_input($t['due_at']), 'remind_at' => to_local_input($t['remind_at']), 'assigned_to' => $t['assigned_to'], 'related_type' => $t['related_type'], 'related_id' => $t['related_id']];
      ?>
        <tr id="task-<?= (int) $t['id'] ?>" <?= $focus && (int) $focus['id'] === (int) $t['id'] ? 'style="background:var(--primary-50)"' : '' ?>>
          <td>
            <form method="post" action="<?= e(url('/tasks/' . $t['id'] . '/complete')) ?>" class="inline-form"><?= csrf_field() ?>
              <button class="btn btn-ghost btn-sm btn-icon" title="<?= $t['status'] === 'completed' ? 'Reopen' : 'Mark complete' ?>" type="submit"><?= icon($t['status'] === 'completed' ? 'check-circle-2' : 'circle', $t['status'] === 'completed' ? 'text-success' : '') ?></button>
            </form>
          </td>
          <td>
            <div class="cell-main"><?= icon($typeIcons[$t['type']] ?? 'check-square', 'sm subtle') ?>
              <div style="min-width:0"><div style="font-weight:550;<?= $t['status'] === 'completed' ? 'text-decoration:line-through;color:var(--text-3)' : '' ?>"><?= e($t['title']) ?></div>
              <?php if ($t['description']): ?><div class="xs subtle truncate" style="max-width:380px"><?= e($t['description']) ?></div><?php endif; ?></div>
            </div>
          </td>
          <td><?php if ($rel): ?><a href="<?= e(url($rel[1])) ?>"><?= e(str_limit($rel[0], 32)) ?></a> <span class="xs subtle"><?= e(ucfirst($t['related_type'])) ?></span><?php else: ?><span class="subtle">—</span><?php endif; ?></td>
          <td class="nowrap <?= $overdue ? 'text-danger' : '' ?>"><?= $t['due_at'] ? e(fmt_datetime($t['due_at'])) : '<span class="subtle">No due date</span>' ?><?= $overdue ? '<div class="xs">Overdue</div>' : '' ?></td>
          <td><span class="badge priority-<?= e($t['priority']) ?>"><?= e(TC::PRIORITIES[$t['priority']]) ?></span></td>
          <td><?= $t['assignee_name'] ? '<span class="flex gap-sm"><span class="avatar sm">' . e(initials($t['assignee_name'])) . '</span>' . e($t['assignee_name']) . '</span>' : '<span class="subtle">—</span>' ?></td>
          <td class="actions">
            <?php if (can('tasks.edit')): ?><button class="btn btn-ghost btn-sm btn-icon" title="Edit" data-task-edit="<?= json_attr($json) ?>"><?= icon('pencil', 'sm') ?></button><?php endif; ?>
            <?php if (can('tasks.delete')): ?>
              <form method="post" action="<?= e(url('/tasks/' . $t['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this task?"><?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-icon" title="Delete"><?= icon('trash-2', 'sm') ?></button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= View::partial('partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>

<?= View::partial('org/tasks/_modal', ['users' => $users]) ?>

<?php View::push('scripts'); ?>
<script>
(function () {
  const focus = <?= json_encode($focus ? ['id' => (int) $focus['id']] : null) ?>;
  if (focus) { const row = document.getElementById('task-' + focus.id); if (row) row.scrollIntoView({ block: 'center' }); }
})();
</script>
<?php View::endPush(); ?>
