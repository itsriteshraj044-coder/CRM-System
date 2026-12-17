<h1>Choose a new password</h1>
<p class="muted mb-3">At least 8 characters, including letters and numbers.</p>
<form method="post" action="<?= e(url($action)) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="token" value="<?= e($token) ?>">
  <input type="hidden" name="email" value="<?= e($email) ?>">
  <div class="field"><label for="password">New password</label><input type="password" id="password" name="password" autocomplete="new-password" required><?= error_for('password') ?></div>
  <div class="field"><label for="password_confirmation">Confirm password</label><input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required></div>
  <button class="btn btn-primary btn-lg w-full" type="submit">Update password</button>
</form>
