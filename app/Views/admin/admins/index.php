<div class="page-head"><div><h1>Super admins</h1><p>Platform operators with access to every organization. Keep this list short.</p></div>
  <div class="page-actions"><button class="btn btn-primary" data-modal-open="admin-modal"><?= icon('plus', 'sm') ?> Add super admin</button></div></div>
<div class="card"><div class="table-wrap"><table class="table">
  <thead><tr><th>Name</th><th>Status</th><th>2FA</th><th>Last login</th><th>Added</th><th></th></tr></thead>
  <tbody>
  <?php foreach ($admins as $a): ?>
    <tr><td><div class="cell-main"><span class="avatar sm"><?= e(initials($a['name'])) ?></span><div><strong><?= e($a['name']) ?></strong><?= (int) $a['id'] === (int) $me['id'] ? ' <span class="pill">You</span>' : '' ?><div class="sub"><?= e($a['email']) ?></div></div></div></td>
      <td><?= badge(ucfirst($a['status']), $a['status'] === 'active' ? '#10b981' : '#64748b') ?></td>
      <td><?= \App\Services\AdminTwoFactor::enabled($a) ? badge('On', '#10b981') : badge('Off', '#64748b') ?></td>
      <td class="small subtle"><?= e(fmt_datetime($a['last_login_at'])) ?></td><td class="small subtle"><?= e(fmt_date($a['created_at'])) ?></td>
      <td class="actions"><?php if ((int) $a['id'] !== (int) $me['id']): ?>
        <form method="post" action="<?= e(url('/admin/admins/' . $a['id'] . '/toggle')) ?>" class="inline-form" data-confirm="<?= $a['status'] === 'active' ? 'Disable' : 'Enable' ?> <?= e($a['email']) ?>?"><?= csrf_field() ?><button class="btn btn-sm" type="submit"><?= $a['status'] === 'active' ? 'Disable' : 'Enable' ?></button></form>
      <?php endif; ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div></div>
<div class="modal-backdrop" id="admin-modal"><form method="post" action="<?= e(url('/admin/admins')) ?>" class="modal sm">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>Add super admin</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <div class="field"><label class="req">Name</label><input name="name" required></div>
    <div class="field"><label class="req">Email</label><input type="email" name="email" required><?= error_for('email') ?></div>
    <div class="field"><label class="req">Password</label><input type="password" name="password" autocomplete="new-password" required><div class="field-help">At least 8 characters with letters and numbers.</div><?= error_for('password') ?></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Add</button></div>
</form></div>
