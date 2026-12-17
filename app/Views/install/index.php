<h1>Install</h1>
<p class="muted mb-2">Use the MySQL database created in your hosting panel (hPanel → Databases).</p>
<div class="card mb-2"><div class="card-body" style="padding:12px 14px">
  <?php foreach ($requirements as $label => $ok): ?>
    <div class="flex small" style="padding:3px 0"><span class="status-dot <?= $ok ? 'ok' : 'err' ?>"></span> <?= e($label) ?></div>
  <?php endforeach; ?>
</div></div>
<form method="post" action="<?= e(url('/install')) ?>">
  <?= csrf_field() ?>
  <h3 class="mb-1">Application</h3>
  <div class="field"><label>Platform name</label><input name="app_name" value="<?= e(old('app_name', 'NexaCRM')) ?>" required></div>
  <div class="field"><label>Application URL</label><input name="app_url" value="<?= e(old('app_url', $suggestedUrl)) ?>" required><div class="field-help">HTTPS is required for Meta webhooks.</div></div>
  <h3 class="mb-1 mt-2">Database</h3>
  <div class="form-grid">
    <div class="field"><label>Host</label><input name="db_host" value="<?= e(old('db_host', 'localhost')) ?>" required></div>
    <div class="field"><label>Port</label><input name="db_port" value="<?= e(old('db_port', '3306')) ?>" required></div>
    <div class="field"><label>Database name</label><input name="db_database" value="<?= e(old('db_database')) ?>" required></div>
    <div class="field"><label>Username</label><input name="db_username" value="<?= e(old('db_username')) ?>" required></div>
    <div class="field span-2"><label>Password</label><input type="password" name="db_password" autocomplete="off"></div>
  </div>
  <h3 class="mb-1 mt-2">Super admin account</h3>
  <div class="field"><label>Name</label><input name="admin_name" value="<?= e(old('admin_name')) ?>" required></div>
  <div class="field"><label>Email</label><input type="email" name="admin_email" value="<?= e(old('admin_email')) ?>" required></div>
  <div class="form-grid">
    <div class="field"><label>Password</label><input type="password" name="admin_password" autocomplete="new-password" required><?= error_for('admin_password') ?></div>
    <div class="field"><label>Confirm</label><input type="password" name="admin_password_confirmation" autocomplete="new-password" required></div>
  </div>
  <button class="btn btn-primary btn-lg w-full" type="submit">Install now</button>
</form>
