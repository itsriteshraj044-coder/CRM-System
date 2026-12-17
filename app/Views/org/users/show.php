<?php $types = \App\Services\Activity::TYPES; ?>
<div class="breadcrumb"><a href="<?= e(url('/users')) ?>">Employees</a> / <?= e($u['name']) ?></div>
<div class="page-head">
  <div class="profile-head"><span class="avatar lg"><?= e(initials($u['name'])) ?></span>
    <div><h1><?= e($u['name']) ?></h1><p><?= e($u['job_title'] ?: ($role['name'] ?? '')) ?> · <?= $u['status'] === 'active' ? badge('Active', '#10b981') : badge('Inactive', '#94a3b8') ?></p></div></div>
  <div class="page-actions">
    <?php if (can('users.edit')): ?><a class="btn" href="<?= e(url('/users/' . $u['id'] . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a><?php endif; ?>
    <?php if (can('users.delete') && !$u['is_owner'] && (int) $u['id'] !== \App\Core\Auth::id()): ?><button class="btn btn-danger" data-modal-open="delete-user"><?= icon('trash-2', 'sm') ?> Remove</button><?php endif; ?>
  </div>
</div>
<div class="grid grid-4 mb-2">
  <?php foreach (['leads' => ['Leads owned', 'users-round'], 'converted' => ['Converted', 'badge-check'], 'deals_open' => ['Open deals', 'handshake'], 'open_tasks' => ['Open tasks', 'check-square']] as $k => [$l, $ic]): ?>
    <div class="card stat"><div class="stat-icon"><?= icon($ic) ?></div><div><div class="stat-label"><?= e($l) ?></div><div class="stat-value"><?= number_format($stats[$k]) ?></div></div></div>
  <?php endforeach; ?>
</div>
<div class="grid grid-sidebar">
  <div class="card"><div class="card-head"><h3>Recent activity</h3></div><div class="card-body">
    <?php if (!$activities): ?><div class="empty small">No activity yet.</div><?php endif; ?>
    <div class="timeline">
      <?php foreach ($activities as $a): [$lbl, $ic, $col] = $types[$a['type']] ?? ['Activity', 'activity', '#64748b']; ?>
        <div class="timeline-item"><div class="timeline-icon" style="color:<?= e($col) ?>"><?= icon($ic, 'sm') ?></div>
          <div class="timeline-body"><div class="t"><a href="<?= e(url('/' . ($a['subject_type'] === 'company' ? 'companies' : $a['subject_type'] . 's') . '/' . $a['subject_id'])) ?>"><?= e($a['title']) ?></a></div><div class="m"><?= e(ucfirst($a['subject_type'])) ?> #<?= (int) $a['subject_id'] ?> · <?= e(time_ago($a['created_at'])) ?></div></div></div>
      <?php endforeach; ?>
    </div>
  </div></div>
  <div class="card"><div class="card-head"><h3>Details</h3></div><div class="card-body">
    <dl class="kv">
      <dt>Email</dt><dd><?= e($u['email']) ?></dd>
      <dt>Phone</dt><dd><?= e($u['phone'] ?: '—') ?></dd>
      <dt>Role</dt><dd><?= e($role['name'] ?? '—') ?></dd>
      <dt>Team</dt><dd><?= e($team['name'] ?? '—') ?></dd>
      <dt>Last login</dt><dd><?= $u['last_login_at'] ? e(fmt_datetime($u['last_login_at'])) : 'Never' ?></dd>
      <dt>Joined</dt><dd><?= e(fmt_date($u['created_at'])) ?></dd>
    </dl>
  </div></div>
</div>
<div class="modal-backdrop" id="delete-user"><div class="modal sm">
  <form method="post" action="<?= e(url('/users/' . $u['id'] . '/delete')) ?>">
    <?= csrf_field() ?>
    <div class="modal-head"><h2>Remove <?= e($u['name']) ?></h2><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
    <div class="modal-body"><p class="muted">They will be signed out immediately and their API keys revoked. Reassign their open leads, deals and tasks to:</p>
      <select name="reassign_to"><option value="">Leave unassigned</option><?php foreach ($others as $o): ?><option value="<?= (int) $o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?></select></div>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-danger" type="submit">Remove employee</button></div>
  </form>
</div></div>
