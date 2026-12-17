<div class="page-head"><div class="profile-head"><span class="avatar lg"><?= e(initials($u['name'])) ?></span><div><h1><?= e($u['name']) ?></h1><p><?= e($u['email']) ?> · <?= e($role['name'] ?? '') ?></p></div></div></div>
<div class="grid grid-2" style="align-items:start">
  <form method="post" action="<?= e(url('/profile')) ?>" class="card">
    <?= csrf_field() ?>
    <div class="card-head"><h3>Profile &amp; preferences</h3></div>
    <div class="card-body">
      <div class="field"><label class="req">Name</label><input name="name" value="<?= e(old('name', $u['name'])) ?>" required><?= error_for('name') ?></div>
      <div class="form-grid">
        <div class="field"><label>Phone</label><input name="phone" value="<?= e(old('phone', $u['phone'])) ?>"><?= error_for('phone') ?></div>
        <div class="field"><label>Job title</label><input name="job_title" value="<?= e(old('job_title', $u['job_title'])) ?>"></div>
      </div>
      <div class="field"><label>My timezone</label><select name="timezone"><option value="">Use organization timezone (<?= e(\App\Core\Tenant::org()['timezone']) ?>)</option>
        <?php foreach (\DateTimeZone::listIdentifiers() as $tz): ?><option <?= selected($tz, $prefs['timezone'] ?? '') ?>><?= e($tz) ?></option><?php endforeach; ?></select><?= error_for('timezone') ?></div>
      <div class="field"><label>Theme</label><select name="theme"><?php foreach (['system' => 'Match system', 'light' => 'Light', 'dark' => 'Dark'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($k, $prefs['theme'] ?? 'system') ?>><?= $l ?></option><?php endforeach; ?></select></div>
      <label class="switch"><input type="hidden" name="email_notifications" value="0"><input type="checkbox" name="email_notifications" value="1" <?= checked($prefs['email_notifications'] ?? true) ?>><span class="track"></span> Email me a copy of notifications</label>
    </div>
    <div class="card-foot form-actions"><button class="btn btn-primary">Save profile</button></div>
  </form>
  <div class="stack">
    <form method="post" action="<?= e(url('/profile/password')) ?>" class="card">
      <?= csrf_field() ?>
      <div class="card-head"><h3>Change password</h3></div>
      <div class="card-body">
        <div class="field"><label>Current password</label><input type="password" name="current_password" autocomplete="current-password" required><?= error_for('current_password') ?></div>
        <div class="field"><label>New password</label><input type="password" name="password" autocomplete="new-password" required><?= error_for('password') ?></div>
        <div class="field"><label>Confirm new password</label><input type="password" name="password_confirmation" autocomplete="new-password" required></div>
      </div>
      <div class="card-foot form-actions"><button class="btn btn-primary">Update password</button></div>
    </form>
    <div class="card">
      <div class="card-head"><h3>Calendar sync</h3></div>
      <div class="card-body">
        <p class="small muted">Subscribe to your CRM tasks and follow-ups in Google Calendar, Outlook or Apple Calendar using this private URL. Anyone with the link can see your tasks — keep it secret.</p>
        <div class="copy-field"><input id="ics-url" readonly value="<?= e($icsUrl) ?>"><button class="btn" type="button" data-copy="ics-url">Copy</button></div>
        <form method="post" action="<?= e(url('/profile/calendar-token')) ?>" class="mt-1" data-confirm="The current calendar URL will stop working. Continue?"><?= csrf_field() ?><button class="btn btn-sm btn-ghost"><?= icon('refresh-cw', 'sm') ?> Generate a new URL</button></form>
      </div>
    </div>
  </div>
</div>
