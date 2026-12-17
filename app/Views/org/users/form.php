<?php $isNew = $u === null; $v = fn ($k, $d = '') => old($k, $u[$k] ?? $d); ?>
<div class="breadcrumb"><a href="<?= e(url('/users')) ?>">Employees</a> / <?= $isNew ? 'New' : e($u['name']) ?></div>
<div class="page-head"><h1><?= $isNew ? 'Add employee' : 'Edit employee' ?></h1></div>
<form method="post" action="<?= e(url($isNew ? '/users' : '/users/' . $u['id'])) ?>" class="card" style="max-width:820px">
  <?= csrf_field() ?>
  <div class="card-body">
    <div class="form-grid">
      <div class="field"><label class="req" for="name">Full name</label><input id="name" name="name" value="<?= e($v('name')) ?>" required><?= error_for('name') ?></div>
      <div class="field"><label class="req" for="email">Email</label><input id="email" type="email" name="email" value="<?= e($v('email')) ?>" required><?= error_for('email') ?></div>
      <div class="field"><label for="phone">Phone</label><input id="phone" name="phone" value="<?= e($v('phone')) ?>"><?= error_for('phone') ?></div>
      <div class="field"><label for="job_title">Job title</label><input id="job_title" name="job_title" value="<?= e($v('job_title')) ?>"></div>
      <div class="field"><label class="req" for="role_id">Role</label>
        <select id="role_id" name="role_id" required <?= !$isNew && $u['is_owner'] ? 'disabled' : '' ?>>
          <?php foreach ($roles as $r): ?><option value="<?= (int) $r['id'] ?>" <?= selected($r['id'], $v('role_id')) ?>><?= e($r['name']) ?></option><?php endforeach; ?>
        </select>
        <?php if (!$isNew && $u['is_owner']): ?><input type="hidden" name="role_id" value="<?= (int) $u['role_id'] ?>"><div class="field-help">The organization owner always has the admin role.</div><?php endif; ?>
        <?= error_for('role_id') ?></div>
      <div class="field"><label for="team_id">Team</label>
        <select id="team_id" name="team_id"><option value="">No team</option>
          <?php foreach ($teams as $t): ?><option value="<?= (int) $t['id'] ?>" <?= selected($t['id'], $v('team_id')) ?>><?= e($t['name']) ?></option><?php endforeach; ?>
        </select></div>
      <?php if (!$isNew): ?>
      <div class="field"><label for="status">Status</label>
        <select id="status" name="status" <?= $u['is_owner'] || (int) $u['id'] === \App\Core\Auth::id() ? 'disabled' : '' ?>>
          <option value="active" <?= selected('active', $v('status')) ?>>Active</option><option value="inactive" <?= selected('inactive', $v('status')) ?>>Inactive (cannot sign in)</option>
        </select>
        <?php if ($u['is_owner'] || (int) $u['id'] === \App\Core\Auth::id()): ?><input type="hidden" name="status" value="active"><?php endif; ?></div>
      <?php endif; ?>
    </div>
    <hr>
    <h3 class="mb-1">Password</h3>
    <?php if ($isNew): ?>
      <label class="check"><input type="radio" name="password_mode" value="invite" <?= old('password_mode', 'invite') === 'invite' ? 'checked' : '' ?>> Email an invitation link so they choose their own password</label>
      <label class="check"><input type="radio" name="password_mode" value="set" <?= old('password_mode') === 'set' ? 'checked' : '' ?>> Set a password now</label>
    <?php else: ?><p class="small muted">Leave blank to keep the current password. Changing it signs the employee out everywhere.</p><?php endif; ?>
    <div class="form-grid">
      <div class="field"><label for="password">Password</label><input id="password" type="password" name="password" autocomplete="new-password"><?= error_for('password') ?></div>
      <div class="field"><label for="password_confirmation">Confirm password</label><input id="password_confirmation" type="password" name="password_confirmation" autocomplete="new-password"></div>
    </div>
  </div>
  <div class="card-foot form-actions"><a class="btn" href="<?= e(url('/users')) ?>">Cancel</a><button class="btn btn-primary" type="submit"><?= $isNew ? 'Add employee' : 'Save changes' ?></button></div>
</form>
