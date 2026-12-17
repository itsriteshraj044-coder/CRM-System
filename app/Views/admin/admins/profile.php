<div class="page-head"><div><h1>My account</h1></div></div>
<form method="post" action="<?= e(url('/admin/profile')) ?>" class="card" style="max-width:640px">
  <?= csrf_field() ?>
  <div class="card-body">
    <div class="form-grid">
      <div class="field"><label class="req">Name</label><input name="name" value="<?= e(old('name', $me['name'])) ?>" required></div>
      <div class="field"><label class="req">Email</label><input type="email" name="email" value="<?= e(old('email', $me['email'])) ?>" required><?= error_for('email') ?></div>
    </div>
    <hr>
    <h3 class="mb-1">Change password</h3>
    <div class="field"><label>Current password</label><input type="password" name="current_password" autocomplete="current-password"><div class="field-help">Required when changing email or password.</div><?= error_for('current_password') ?></div>
    <div class="form-grid">
      <div class="field"><label>New password</label><input type="password" name="password" autocomplete="new-password"><?= error_for('password') ?></div>
      <div class="field"><label>Confirm new password</label><input type="password" name="password_confirmation" autocomplete="new-password"></div>
    </div>
    <p class="small subtle">Changing your password signs out your other sessions.</p>
  </div>
  <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
</form>
