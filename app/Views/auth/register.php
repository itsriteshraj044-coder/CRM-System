<h1>Start your free trial</h1>
<p class="muted mb-3"><?= e($plan['name']) ?> plan<?= (int) $plan['trial_days'] > 0 ? ' · ' . (int) $plan['trial_days'] . ' days free' : '' ?>. Your own private CRM workspace, ready in seconds.</p>
<form method="post" action="<?= e(url('/register')) ?>" novalidate>
  <?= csrf_field() ?>
  <div style="position:absolute;left:-10000px" aria-hidden="true"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
  <div class="field">
    <label for="company" class="req">Company / business name</label>
    <input id="company" name="company" value="<?= e(old('company')) ?>" maxlength="190" required autofocus>
    <?= error_for('company') ?>
  </div>
  <div class="field">
    <label for="name" class="req">Your name</label>
    <input id="name" name="name" value="<?= e(old('name')) ?>" maxlength="120" autocomplete="name" required>
    <?= error_for('name') ?>
  </div>
  <div class="field">
    <label for="email" class="req">Work email</label>
    <input type="email" id="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required>
    <?= error_for('email') ?>
  </div>
  <div class="field">
    <label for="phone">Phone</label>
    <input type="tel" id="phone" name="phone" value="<?= e(old('phone')) ?>" autocomplete="tel">
    <?= error_for('phone') ?>
  </div>
  <div class="field">
    <label for="industry_template_id">Industry</label>
    <select id="industry_template_id" name="industry_template_id">
      <option value="">Generic CRM</option>
      <?php foreach ($templates as $t): ?><option value="<?= (int) $t['id'] ?>" <?= selected($t['id'], old('industry_template_id')) ?>><?= e($t['name']) ?></option><?php endforeach; ?>
    </select>
    <div class="field-help">Pre-loads lead statuses, sources, pipelines and fields for your industry. You can change everything later.</div>
  </div>
  <div class="form-grid">
    <div class="field">
      <label for="timezone" class="req">Timezone</label>
      <select id="timezone" name="timezone" data-detect-tz><?php foreach (\DateTimeZone::listIdentifiers() as $tz): ?><option <?= selected($tz, old('timezone', $defaultTz)) ?>><?= e($tz) ?></option><?php endforeach; ?></select>
      <?= error_for('timezone') ?>
    </div>
    <div class="field">
      <label for="currency" class="req">Currency</label>
      <select id="currency" name="currency"><?php foreach ($currencies as $cur): ?><option <?= selected($cur, old('currency', 'USD')) ?>><?= e($cur) ?></option><?php endforeach; ?></select>
    </div>
  </div>
  <div class="field">
    <label for="password" class="req">Password</label>
    <input type="password" id="password" name="password" autocomplete="new-password" required>
    <div class="field-help">At least 8 characters, with letters and numbers.</div>
    <?= error_for('password') ?>
  </div>
  <div class="field">
    <label for="password_confirmation" class="req">Confirm password</label>
    <input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" required>
  </div>
  <button class="btn btn-primary btn-lg w-full" type="submit">Create my workspace</button>
</form>
<p class="center mt-2 small">Already have an account? <a href="<?= e(url('/login')) ?>">Sign in</a></p>
<script>
(function () {
  // Pre-select the browser's timezone when the visitor has not chosen one yet.
  var s = document.querySelector('[data-detect-tz]');
  if (!s || <?= json_encode(old('timezone') !== '') ?>) return;
  try {
    var tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
    for (var i = 0; i < s.options.length; i++) if (s.options[i].value === tz) { s.selectedIndex = i; break; }
  } catch (e) {}
})();
</script>
