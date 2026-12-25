<?php
use App\Core\View;
use App\Services\Projects;

[$stLabel, $stColor] = Projects::STATUSES[$project['status']];
$pid = (int) $project['id'];
$base = '/projects/' . $pid;
$canLog = $canEdit || $isMember;
$canMoveAny = $canEdit;
$overdue = Projects::isOverdue($project['due_date'], $project['status']);
$segments = 10;
$on = (int) round($stats['progress'] / 100 * $segments);
$fmtDate = fn (?string $d, string $f = 'M d, Y') => $d ? date($f, strtotime($d)) : '—';
$taskJson = fn (array $t) => json_attr([
    'id' => (int) $t['id'], 'title' => $t['title'], 'description' => $t['description'], 'status' => $t['status'], 'priority' => $t['priority'],
    'assigned_to' => $t['assigned_to'], 'milestone_id' => $t['milestone_id'], 'due_date' => $t['due_date'], 'estimate_hours' => $t['estimate_hours'] !== null ? (float) $t['estimate_hours'] : null,
]);
?>
<style>
  .pj-code { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px; color: var(--text-3); font-weight: 600; }
  .pj-stats .stat { min-height: 0; gap: 10px; }
  .pj-stats .stat-value { font-size: clamp(28px, 2.6vw, 38px); }
  .pj-stats .segbar i { height: 30px; border-radius: 10px; }
  .pj-meta { display: flex; flex-wrap: wrap; gap: 6px 18px; font-size: 13px; color: var(--text-2); margin-top: 8px; }
  .pj-meta a { color: inherit; }
  .pj-board .kanban-col { flex-basis: 280px; }
  .pj-board .kanban { min-height: 40vh; }
  .kcard .pj-title { font-weight: 650; color: var(--text); display: block; margin-bottom: 4px; background: none; border: 0; padding: 0; text-align: left; font: inherit; font-weight: 650; cursor: pointer; }
  .kcard .pj-title:hover { text-decoration: underline; }
  .kcard.locked { cursor: default; }
  .pj-ms-done { text-decoration: line-through; color: var(--text-3); }
  .pj-progress { display: flex; align-items: center; gap: 10px; min-width: 140px; } .pj-progress .progress { flex: 1; }
</style>

<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/projects')) ?>">Projects</a> / <span class="pj-code"><?= e($project['code']) ?></span></div>
    <h1><?= e($project['name']) ?> <?= badge($stLabel, $stColor) ?> <span class="badge priority-<?= e($project['priority']) ?>"><?= e(Projects::PRIORITIES[$project['priority']]) ?></span></h1>
    <div class="pj-meta">
      <?php foreach (['customer_id' => ['Customer', 'building-2'], 'contact_id' => ['Contact', 'user'], 'company_id' => ['Company', 'briefcase'], 'deal_id' => ['Deal', 'trophy'], 'owner_id' => ['Owner', 'user-check']] as $k => [$label, $ic]): if (!isset($refs[$k])) continue; [$name, $link] = $refs[$k]; ?>
        <span title="<?= e($label) ?>"><?= icon($ic, 'sm') ?> <?= $link ? '<a href="' . e(url($link)) . '">' . e($name) . '</a>' : e($name) ?></span>
      <?php endforeach; ?>
      <span title="Schedule"><?= icon('calendar', 'sm') ?> <?= e($fmtDate($project['start_date'])) ?> → <?= e($fmtDate($project['due_date'])) ?></span>
    </div>
  </div>
  <div class="page-actions">
    <?php if ($canEdit): ?>
      <button class="btn btn-primary" type="button" data-ptask-new><?= icon('plus', 'sm') ?> New task</button>
      <a class="btn" href="<?= e(url($base . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a>
    <?php endif; ?>
    <?php if (can('projects.delete')): ?>
      <form method="post" action="<?= e(url($base . '/delete')) ?>" class="inline-form" data-confirm="Delete this project? Its tasks, milestones and time logs will no longer be accessible."><?= csrf_field() ?><button class="btn btn-ghost text-danger btn-icon" aria-label="Delete project"><?= icon('trash-2', 'sm') ?></button></form>
    <?php endif; ?>
  </div>
</div>

<div class="grid grid-4 mb-2 pj-stats" id="pj-stats">
  <div class="card stat dark">
    <div class="stat-top"><span class="stat-icon"><?= icon('gauge') ?></span><span class="stat-label">Progress</span></div>
    <div class="stat-value"><?= (int) $stats['progress'] ?>%</div>
    <div class="segbar" aria-hidden="true"><?php for ($i = 0; $i < $segments; $i++): ?><i class="<?= $i < $on ? 'on' : '' ?>"></i><?php endfor; ?></div>
  </div>
  <div class="card stat">
    <div class="stat-top"><span class="stat-icon"><?= icon('check-square') ?></span><span class="stat-label">Tasks done</span></div>
    <div class="stat-value"><?= (int) $stats['done'] ?> <small>/ <?= (int) $stats['total'] ?></small></div>
    <div class="stat-delta <?= $stats['overdue'] ? 'down' : '' ?>"><?= $stats['overdue'] ? (int) $stats['overdue'] . ' overdue' : 'Nothing overdue' ?></div>
  </div>
  <div class="card stat lime">
    <div class="stat-top"><span class="stat-icon"><?= icon('timer') ?></span><span class="stat-label">Hours logged</span></div>
    <div class="stat-value"><?= e(Projects::hours($stats['hours'])) ?> <small>/ <?= e(Projects::hours($stats['estimate_hours'])) ?> est.</small></div>
    <?php if ($stats['estimate_hours'] > 0): $hp = min(100, (int) round($stats['hours'] / $stats['estimate_hours'] * 100)); ?>
      <div class="progress <?= $stats['hours'] > $stats['estimate_hours'] ? 'danger' : '' ?>"><span style="width:<?= $hp ?>%"></span></div>
    <?php else: ?><div class="stat-delta">No estimates yet</div><?php endif; ?>
  </div>
  <div class="card stat">
    <div class="stat-top"><span class="stat-icon"><?= icon('wallet') ?></span><span class="stat-label">Budget</span></div>
    <div class="stat-value"><?= $project['budget'] !== null ? e(money($project['budget'], $project['currency'])) : '—' ?></div>
    <div class="stat-delta">
      <?php if ($project['due_date']): ?>
        <?= $overdue ? badge('Overdue · due ' . $fmtDate($project['due_date'], 'M d'), '#e2483d') : 'Due ' . e($fmtDate($project['due_date'])) ?>
      <?php elseif ($project['completed_at']): ?>Completed <?= e(fmt_date($project['completed_at'])) ?>
      <?php else: ?>No due date<?php endif; ?>
    </div>
  </div>
</div>

<div>
  <div class="tabs" role="tablist">
    <button type="button" data-tab="board" class="active"><?= icon('kanban-square', 'sm') ?> Board</button>
    <button type="button" data-tab="list"><?= icon('list', 'sm') ?> List</button>
    <button type="button" data-tab="milestones"><?= icon('flag', 'sm') ?> Milestones <span class="pill"><?= count($milestones) ?></span></button>
    <button type="button" data-tab="team"><?= icon('users', 'sm') ?> Team <span class="pill"><?= count($members) ?></span></button>
    <button type="button" data-tab="time"><?= icon('timer', 'sm') ?> Time</button>
    <button type="button" data-tab="activity"><?= icon('history', 'sm') ?> Activity</button>
  </div>

  <!-- Board -->
  <div class="tab-panel active pj-board" id="board">
    <div class="kanban" id="pj-kanban" <?= $canLog ? 'data-kanban="' . e(url($base . '/tasks/move')) . '"' : '' ?>>
      <?php foreach (Projects::TASK_STATUSES as $sk => [$sLabel, $sColor]): $items = $byStatus[$sk]; $est = array_sum(array_map(fn ($t) => (float) $t['estimate_hours'], $items)); ?>
        <div class="kanban-col" data-col="<?= e($sk) ?>">
          <div class="kanban-col-head">
            <div class="name"><span class="dot" style="background:<?= e($sColor) ?>"></span><?= e($sLabel) ?> <span class="pill col-count"><?= count($items) ?></span></div>
            <?php if ($canEdit): ?><button type="button" class="btn btn-xs btn-ghost btn-icon" data-ptask-new="<?= e($sk) ?>" aria-label="Add task to <?= e($sLabel) ?>"><?= icon('plus', 'sm') ?></button><?php endif; ?>
          </div>
          <div class="kanban-col-sum"><span class="col-sum"><?= e(Projects::hours($est)) ?> est.</span></div>
          <div class="kanban-list" data-stage="<?= e($sk) ?>">
            <?php foreach ($items as $t): $movable = $canMoveAny || ($isMember && (int) $t['assigned_to'] === $meId); $late = Projects::isOverdue($t['due_date'], $t['status']); ?>
              <div class="kcard <?= $movable ? '' : 'locked' ?>" draggable="<?= $movable ? 'true' : 'false' ?>" data-id="<?= (int) $t['id'] ?>" data-stage="<?= e($sk) ?>">
                <?php if ($canEdit): ?>
                  <button type="button" class="pj-title" data-ptask-edit="<?= $taskJson($t) ?>"><?= e($t['title']) ?></button>
                <?php else: ?>
                  <span class="title"><?= e($t['title']) ?></span>
                <?php endif; ?>
                <?php if ($t['milestone_name']): ?><div class="xs subtle truncate"><?= icon('flag', 'sm') ?> <?= e($t['milestone_name']) ?></div><?php endif; ?>
                <div class="meta">
                  <span class="badge priority-<?= e($t['priority']) ?>"><?= e(Projects::PRIORITIES[$t['priority']]) ?></span>
                  <span class="<?= $late ? 'text-danger' : '' ?>"><?= $t['due_date'] ? icon('calendar', 'sm') . ' ' . e($fmtDate($t['due_date'], 'M d')) : '' ?></span>
                  <span class="avatar sm" title="<?= e($t['assignee_name'] ?? 'Unassigned') ?>"><?= e($t['assignee_name'] ? initials($t['assignee_name']) : '–') ?></span>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php if (!$canEdit && $isMember): ?><p class="small subtle">You can drag the tasks assigned to you to update their status.</p><?php endif; ?>
  </div>

  <!-- List -->
  <div class="tab-panel" id="list">
    <div class="card">
      <?php if (!$tasks): ?>
        <div class="empty"><?= icon('check-square') ?><h3>No tasks yet</h3><p>Break the project down into tasks and assign them to the team.</p>
          <?php if ($canEdit): ?><button type="button" class="btn btn-primary" data-ptask-new><?= icon('plus', 'sm') ?> New task</button><?php endif; ?></div>
      <?php else: ?>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Task</th><th>Status</th><th>Priority</th><th class="hide-sm">Milestone</th><th>Assignee</th><th>Due</th><th class="hide-sm">Logged / est.</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($tasks as $t): [$tl, $tc] = Projects::TASK_STATUSES[$t['status']]; $late = Projects::isOverdue($t['due_date'], $t['status']); ?>
          <tr>
            <td><div style="min-width:0"><span class="<?= $t['status'] === 'done' ? 'pj-ms-done' : '' ?>"><?= e($t['title']) ?></span><?php if ($t['description']): ?><div class="xs subtle truncate"><?= e(str_limit($t['description'], 90)) ?></div><?php endif; ?></div></td>
            <td><?= badge($tl, $tc) ?></td>
            <td><span class="badge priority-<?= e($t['priority']) ?>"><?= e(Projects::PRIORITIES[$t['priority']]) ?></span></td>
            <td class="hide-sm small"><?= $t['milestone_name'] ? e($t['milestone_name']) : '<span class="subtle">—</span>' ?></td>
            <td class="small"><?= $t['assignee_name'] ? e($t['assignee_name']) : '<span class="subtle">Unassigned</span>' ?></td>
            <td class="small nowrap <?= $late ? 'text-danger' : '' ?>"><?= e($fmtDate($t['due_date'], 'M d')) ?></td>
            <td class="hide-sm small nowrap"><?= e(Projects::duration((int) $t['logged_minutes'])) ?> / <?= $t['estimate_hours'] !== null ? e(Projects::hours((float) $t['estimate_hours'])) : '—' ?></td>
            <?php if ($canEdit): ?>
            <td class="actions">
              <button type="button" class="btn btn-xs btn-ghost btn-icon" data-ptask-edit="<?= $taskJson($t) ?>" aria-label="Edit task"><?= icon('pencil', 'sm') ?></button>
              <form method="post" action="<?= e(url($base . '/tasks/' . $t['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this task and its time entries?"><?= csrf_field() ?><input type="hidden" name="_tab" value="list"><button class="btn btn-xs btn-ghost btn-icon text-danger" aria-label="Delete task"><?= icon('trash-2', 'sm') ?></button></form>
            </td>
            <?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Milestones -->
  <div class="tab-panel" id="milestones">
    <div class="grid grid-sidebar">
      <div class="card"><div class="card-head"><h3>Milestones</h3></div><div class="card-body" style="padding-top:4px">
        <?php if (!$milestones): ?><div class="small subtle" style="padding:10px 0">No milestones yet.</div><?php endif; ?>
        <ul class="list">
          <?php foreach ($milestones as $m): $done = $m['completed_at'] !== null; $mp = Projects::progress((int) $m['task_done'], (int) $m['task_total']); $mLate = !$done && Projects::isOverdue($m['due_date'], 'open'); ?>
            <li>
              <?php if ($canEdit): ?>
                <form method="post" action="<?= e(url($base . '/milestones/' . $m['id'] . '/complete')) ?>" class="inline-form"><?= csrf_field() ?>
                  <button class="btn btn-xs btn-ghost btn-icon" aria-label="<?= $done ? 'Reopen milestone' : 'Complete milestone' ?>" title="<?= $done ? 'Reopen' : 'Mark complete' ?>"><?= icon($done ? 'check-circle-2' : 'circle', 'sm') ?></button></form>
              <?php else: ?><?= icon($done ? 'check-circle-2' : 'circle', 'sm') ?><?php endif; ?>
              <div style="flex:1;min-width:0">
                <div class="<?= $done ? 'pj-ms-done' : '' ?>" style="font-weight:600"><?= e($m['name']) ?></div>
                <div class="xs subtle">
                  <?= $m['due_date'] ? '<span class="' . ($mLate ? 'text-danger' : '') . '">Due ' . e($fmtDate($m['due_date'])) . '</span> · ' : '' ?><?= (int) $m['task_done'] ?>/<?= (int) $m['task_total'] ?> tasks<?= $done ? ' · completed ' . e(fmt_date($m['completed_at'])) : '' ?>
                </div>
              </div>
              <div class="pj-progress" style="max-width:180px"><div class="progress"><span style="width:<?= $mp ?>%"></span></div><span class="xs"><?= $mp ?>%</span></div>
              <?php if ($canEdit): ?>
                <form method="post" action="<?= e(url($base . '/milestones/' . $m['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this milestone? Its tasks are kept."><?= csrf_field() ?><button class="btn btn-xs btn-ghost btn-icon text-danger" aria-label="Delete milestone"><?= icon('trash-2', 'sm') ?></button></form>
              <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
      </div></div>
      <?php if ($canEdit): ?>
      <div class="card"><div class="card-head"><h3>Add milestone</h3></div><div class="card-body">
        <form method="post" action="<?= e(url($base . '/milestones')) ?>">
          <?= csrf_field() ?>
          <div class="field"><label class="req" for="ms-name">Name</label><input id="ms-name" name="name" required maxlength="190" placeholder="e.g. Design sign-off"><?= error_for('name') ?></div>
          <div class="field"><label for="ms-due">Due date</label><input id="ms-due" type="date" name="due_date"></div>
          <button class="btn btn-primary w-full" type="submit"><?= icon('flag', 'sm') ?> Add milestone</button>
        </form>
      </div></div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Team -->
  <div class="tab-panel" id="team">
    <div class="grid grid-sidebar">
      <div class="card"><div class="card-head"><h3>Team</h3></div>
        <div class="table-wrap"><table class="table">
          <thead><tr><th>Member</th><th>Role</th><th>Tasks done</th><th>Time</th><?php if ($canEdit): ?><th></th><?php endif; ?></tr></thead>
          <tbody>
          <?php foreach ($members as $uid => $m): $ms = $memberStats[$uid] ?? ['total' => 0, 'done' => 0]; ?>
            <tr>
              <td><div class="flex"><span class="avatar sm"><?= e(initials($m['name'])) ?></span><div style="min-width:0"><div><?= e($m['name']) ?><?= $uid === $meId ? ' <span class="subtle">(you)</span>' : '' ?></div><div class="xs subtle truncate"><?= e($m['email']) ?></div></div></div></td>
              <td class="small"><?= e($m['role'] ?: 'Member') ?><?= (int) $project['owner_id'] === $uid ? ' ' . badge('Owner', '#151618') : '' ?></td>
              <td class="small"><?= (int) $ms['done'] ?>/<?= (int) $ms['total'] ?></td>
              <td class="small"><?= e(Projects::duration($timeByUser[$uid]['minutes'] ?? 0)) ?></td>
              <?php if ($canEdit): ?>
              <td class="actions"><?php if ((int) $project['owner_id'] !== $uid): ?>
                <form method="post" action="<?= e(url($base . '/members/' . $uid . '/delete')) ?>" class="inline-form" data-confirm="Remove <?= e($m['name']) ?> from the team? Their open tasks become unassigned."><?= csrf_field() ?><button class="btn btn-xs btn-ghost btn-icon text-danger" aria-label="Remove member"><?= icon('user-minus', 'sm') ?></button></form>
              <?php endif; ?></td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          <?php if (!$members): ?><tr><td colspan="5" class="subtle small">No team members yet.</td></tr><?php endif; ?>
          </tbody>
        </table></div>
      </div>
      <?php if ($canEdit): $candidates = array_diff_key($users, $members); ?>
      <div class="card"><div class="card-head"><h3>Add member</h3></div><div class="card-body">
        <?php if (!$candidates): ?><p class="small subtle">Everyone in the organization is already on this project.</p><?php else: ?>
        <form method="post" action="<?= e(url($base . '/members')) ?>">
          <?= csrf_field() ?>
          <div class="field"><label class="req" for="tm-user">Employee</label><select id="tm-user" name="user_id" required><?php foreach ($candidates as $uid => $name): ?><option value="<?= (int) $uid ?>"><?= e($name) ?></option><?php endforeach; ?></select><?= error_for('user_id') ?></div>
          <div class="field"><label for="tm-role">Role</label><input id="tm-role" name="role" maxlength="60" placeholder="e.g. Developer" list="tm-roles"><datalist id="tm-roles"><option>Project manager</option><option>Developer</option><option>Designer</option><option>Consultant</option><option>QA</option></datalist></div>
          <button class="btn btn-primary w-full" type="submit"><?= icon('user-plus', 'sm') ?> Add to team</button>
        </form>
        <?php endif; ?>
      </div></div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Time -->
  <div class="tab-panel" id="time">
    <div class="grid grid-sidebar">
      <div class="stack">
        <div class="card"><div class="card-head"><h3>Totals per member</h3><span class="pill"><?= e(Projects::duration($stats['minutes'])) ?> total</span></div>
          <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th>Member</th><th>Entries</th><th>Time</th><th>Share</th></tr></thead>
            <tbody>
            <?php foreach ($timeByUser as $uid => $tu): $share = $stats['minutes'] ? (int) round($tu['minutes'] * 100 / $stats['minutes']) : 0; ?>
              <tr data-time-user="<?= (int) $uid ?>"><td><?= e($tu['name']) ?></td><td class="small"><?= (int) $tu['entries'] ?></td><td class="small"><strong><?= e(Projects::duration($tu['minutes'])) ?></strong></td>
                <td><div class="pj-progress"><div class="progress"><span style="width:<?= $share ?>%"></span></div><span class="xs"><?= $share ?>%</span></div></td></tr>
            <?php endforeach; ?>
            <?php if (!$timeByUser): ?><tr><td colspan="4" class="subtle small">No time logged yet.</td></tr><?php endif; ?>
            </tbody>
          </table></div>
        </div>
        <div class="card"><div class="card-head"><h3>Recent entries</h3></div>
          <div class="table-wrap"><table class="table table-compact">
            <thead><tr><th>Date</th><th>Member</th><th>Task</th><th>Time</th><th class="hide-sm">Note</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($timeLogs as $l): ?>
              <tr>
                <td class="small nowrap"><?= e($fmtDate($l['logged_on'], 'M d')) ?></td>
                <td class="small"><?= e($l['user_name']) ?></td>
                <td class="small"><?= e(str_limit($l['task_title'], 50)) ?></td>
                <td class="small nowrap"><?= e(Projects::duration((int) $l['minutes'])) ?></td>
                <td class="hide-sm xs subtle"><?= e(str_limit($l['note'], 80)) ?></td>
                <td class="actions"><?php if ($canEdit || (int) $l['user_id'] === $meId): ?>
                  <form method="post" action="<?= e(url($base . '/time/' . $l['id'] . '/delete')) ?>" class="inline-form" data-confirm="Remove this time entry?"><?= csrf_field() ?><button class="btn btn-xs btn-ghost btn-icon text-danger" aria-label="Remove time entry"><?= icon('trash-2', 'sm') ?></button></form>
                <?php endif; ?></td>
              </tr>
            <?php endforeach; ?>
            <?php if (!$timeLogs): ?><tr><td colspan="6" class="subtle small">No entries.</td></tr><?php endif; ?>
            </tbody>
          </table></div>
        </div>
      </div>
      <?php if ($canLog): ?>
      <div class="card"><div class="card-head"><h3>Log time</h3></div><div class="card-body">
        <?php if (!$tasks): ?><p class="small subtle">Add a task first, then log time against it.</p><?php else: ?>
        <form method="post" action="<?= e(url($base . '/time')) ?>">
          <?= csrf_field() ?>
          <div class="field"><label class="req" for="tl-task">Task</label><select id="tl-task" name="project_task_id" required>
            <?php foreach ($tasks as $t): ?><option value="<?= (int) $t['id'] ?>" <?= (int) $t['assigned_to'] === $meId && $t['status'] !== 'done' ? 'selected' : '' ?>><?= e(str_limit($t['title'], 60)) ?></option><?php endforeach; ?>
          </select><?= error_for('project_task_id') ?></div>
          <div class="form-grid">
            <div class="field"><label class="req" for="tl-hours">Hours</label><input id="tl-hours" type="number" name="hours" step="0.25" min="0.25" max="24" required placeholder="1.5"><?= error_for('minutes') ?></div>
            <div class="field"><label for="tl-date">Date</label><input id="tl-date" type="date" name="logged_on" value="<?= e(Projects::today()) ?>"><?= error_for('logged_on') ?></div>
          </div>
          <div class="field"><label for="tl-note">Note</label><input id="tl-note" name="note" maxlength="500" placeholder="What did you work on?"></div>
          <button class="btn btn-primary w-full" type="submit"><?= icon('timer', 'sm') ?> Log time</button>
        </form>
        <?php endif; ?>
      </div></div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Activity -->
  <div class="tab-panel" id="activity">
    <div class="card"><div class="card-body">
      <?php if (!$activity): ?><div class="small subtle">No activity yet.</div><?php endif; ?>
      <div class="timeline">
        <?php foreach ($activity as $a): $changes = $a['changes'] ? (json_decode((string) $a['changes'], true) ?: []) : []; ?>
          <div class="timeline-item">
            <div class="timeline-icon"><?= icon(str_contains($a['action'], 'time') ? 'timer' : (str_contains($a['action'], 'milestone') ? 'flag' : (str_contains($a['action'], 'member') ? 'users' : (str_contains($a['action'], 'task') ? 'check-square' : 'folder-kanban'))), 'sm') ?></div>
            <div class="timeline-body">
              <div class="t"><?= e(preg_replace('/^' . preg_quote($project['code'], '/') . ' · /', '', (string) $a['description'])) ?></div>
              <div class="m"><?= e($a['actor_name'] ?? 'System') ?> · <span title="<?= e(fmt_datetime($a['created_at'])) ?>"><?= e(time_ago($a['created_at'])) ?></span></div>
              <?php if ($changes && $a['action'] !== 'project.created'): ?>
                <div class="b"><?php foreach ($changes as $field => $chg): if (!is_array($chg)) continue; ?><div><strong><?= e(str_replace(['_id', '_'], ['', ' '], (string) $field)) ?></strong>: <?= e(is_scalar($chg['from'] ?? null) ? (string) $chg['from'] : '—') ?> → <?= e(is_scalar($chg['to'] ?? null) ? (string) $chg['to'] : '—') ?></div><?php endforeach; ?></div>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div></div>
  </div>
</div>

<?php if ($project['description']): ?>
<div class="card mt-2"><div class="card-head"><h3>Scope</h3></div><div class="card-body"><div style="white-space:pre-wrap" class="small"><?= e($project['description']) ?></div></div></div>
<?php endif; ?>

<?php if ($canEdit): ?>
<div class="modal-backdrop" id="ptask-modal">
  <div class="modal">
    <form method="post" action="<?= e(url($base . '/tasks')) ?>" id="ptask-form">
      <?= csrf_field() ?>
      <input type="hidden" name="_tab" value="board">
      <div class="modal-head"><h3 id="ptask-title">New task</h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
      <div class="modal-body">
        <div class="field"><label class="req" for="pt-title">Title</label><input id="pt-title" name="title" required maxlength="190"></div>
        <div class="form-grid">
          <div class="field"><label for="pt-status">Status</label><select id="pt-status" name="status"><?php foreach (Projects::TASK_STATUSES as $k => [$l]): ?><option value="<?= e($k) ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="pt-priority">Priority</label><select id="pt-priority" name="priority"><?php foreach (Projects::PRIORITIES as $k => $l): ?><option value="<?= e($k) ?>" <?= $k === 'medium' ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="pt-assignee">Assign to</label><select id="pt-assignee" name="assigned_to"><option value="">Unassigned</option><?php foreach ($members as $uid => $m): ?><option value="<?= (int) $uid ?>"><?= e($m['name']) ?><?= $uid === $meId ? ' (me)' : '' ?></option><?php endforeach; ?></select>
            <div class="field-help">Only project team members can be assigned.</div></div>
          <div class="field"><label for="pt-milestone">Milestone</label><select id="pt-milestone" name="milestone_id"><option value="">None</option><?php foreach ($milestones as $m): ?><option value="<?= (int) $m['id'] ?>"><?= e($m['name']) ?><?= $m['completed_at'] ? ' (completed)' : '' ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="pt-due">Due date</label><input id="pt-due" type="date" name="due_date"></div>
          <div class="field"><label for="pt-est">Estimate (hours)</label><input id="pt-est" type="number" name="estimate_hours" step="0.25" min="0" max="9999"></div>
        </div>
        <div class="field"><label for="pt-desc">Description</label><textarea id="pt-desc" name="description" rows="3"></textarea></div>
      </div>
      <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Save task</button></div>
    </form>
  </div>
</div>
<?php endif; ?>

<?php View::push('scripts'); ?>
<script>
(function () {
  const base = <?= json_encode(rtrim(url($base), '/')) ?>;
  const form = document.getElementById('ptask-form');
  if (form) {
    const set = (n, v) => { const el = form.elements[n]; if (el) el.value = v == null ? '' : v; };
    document.addEventListener('click', (e) => {
      const nb = e.target.closest('[data-ptask-new]');
      if (nb) {
        e.preventDefault();
        form.reset(); form.action = base + '/tasks';
        document.getElementById('ptask-title').textContent = 'New task';
        set('status', nb.dataset.ptaskNew || 'todo'); set('priority', 'medium');
        set('_tab', location.hash === '#list' ? 'list' : 'board');
        CRM.openModal('ptask-modal');
        return;
      }
      const eb = e.target.closest('[data-ptask-edit]');
      if (!eb) return;
      e.preventDefault();
      const t = JSON.parse(eb.dataset.ptaskEdit);
      form.reset(); form.action = base + '/tasks/' + t.id;
      document.getElementById('ptask-title').textContent = 'Edit task';
      ['title', 'description', 'status', 'priority', 'assigned_to', 'milestone_id', 'due_date', 'estimate_hours'].forEach(k => set(k, t[k]));
      set('_tab', location.hash === '#list' ? 'list' : 'board');
      CRM.openModal('ptask-modal');
    });
  }
  // After a drag & drop on the board, refresh the header figures (progress, tasks done, hours).
  const board = document.getElementById('pj-kanban');
  if (board && board.dataset.kanban) {
    board.addEventListener('drop', () => {
      setTimeout(() => {
        fetch(location.pathname, { credentials: 'same-origin' }).then(r => r.ok ? r.text() : null).then(html => {
          if (!html) return;
          const fresh = new DOMParser().parseFromString(html, 'text/html').getElementById('pj-stats');
          const cur = document.getElementById('pj-stats');
          if (fresh && cur) { cur.innerHTML = fresh.innerHTML; CRM.refreshIcons(); }
        }).catch(() => {});
      }, 900);
    });
  }
})();
</script>
<?php View::endPush(); ?>
