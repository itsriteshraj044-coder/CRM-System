<div class="page-head"><div><h1>Platform settings</h1><p>White-label branding, outgoing email and global defaults.</p></div></div>
<div class="tabs"><button class="active" data-tab="branding">Branding</button><button data-tab="mail">Email delivery</button><button data-tab="general">General & billing</button></div>

<div class="tab-panel active" id="branding">
  <form method="post" action="<?= e(url('/admin/settings/branding')) ?>" enctype="multipart/form-data" class="card" style="max-width:780px">
    <?= csrf_field() ?>
    <div class="card-head"><h2>Platform branding</h2><span class="small subtle">Used on the super admin panel, login pages and emails</span></div>
    <div class="card-body"><div class="form-grid">
      <div class="field"><label class="req">Platform name</label><input name="name" value="<?= e(old('name', $branding['name'])) ?>" required><?= error_for('name') ?></div>
      <div class="field"><label class="req">Primary colour</label><input type="color" name="primary_color" value="<?= e($branding['primary_color']) ?>"><?= error_for('primary_color') ?></div>
      <div class="field"><label>Support email</label><input type="email" name="support_email" value="<?= e($branding['support_email']) ?>"></div>
      <div></div>
      <div class="field"><label>Logo</label><input type="file" name="logo" accept=".png,.jpg,.jpeg,.webp">
        <?php if ($branding['logo']): ?><div class="flex mt-1"><img src="<?= e(url('media/' . $branding['logo'])) ?>" alt="" style="height:32px;background:#0f1222;padding:4px;border-radius:6px"><label class="check small" style="margin:0"><input type="checkbox" name="remove_logo" value="1"> Remove</label></div><?php endif; ?></div>
      <div class="field"><label>Favicon</label><input type="file" name="favicon" accept=".png,.ico,.jpg,.jpeg,.webp">
        <?php if ($branding['favicon']): ?><div class="flex mt-1"><img src="<?= e(url('media/' . $branding['favicon'])) ?>" alt="" style="height:24px"><label class="check small" style="margin:0"><input type="checkbox" name="remove_favicon" value="1"> Remove</label></div><?php endif; ?></div>
    </div></div>
    <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Save branding</button></div>
  </form>
</div>

<div class="tab-panel" id="mail">
  <div class="grid grid-sidebar">
    <form method="post" action="<?= e(url('/admin/settings/mail')) ?>" class="card">
      <?= csrf_field() ?>
      <div class="card-head"><h2>Outgoing email</h2><span class="small subtle">Default for password resets & notifications. Organizations may add their own SMTP.</span></div>
      <div class="card-body">
        <div class="field"><label>Driver</label>
          <select name="driver" id="mail-driver">
            <option value="none" <?= selected('none', $mail['driver']) ?>>Disabled</option>
            <option value="smtp" <?= selected('smtp', $mail['driver']) ?>>SMTP (recommended — e.g. smtp.hostinger.com)</option>
            <option value="mail" <?= selected('mail', $mail['driver']) ?>>PHP mail() (hosting sendmail)</option>
          </select></div>
        <div class="form-grid" id="smtp-fields">
          <div class="field"><label>SMTP host</label><input name="host" value="<?= e($mail['host']) ?>" placeholder="smtp.hostinger.com"><?= error_for('host') ?></div>
          <div class="field"><label>Port</label><input type="number" name="port" value="<?= e($mail['port']) ?>"></div>
          <div class="field"><label>Encryption</label><select name="encryption"><?php foreach (['tls' => 'STARTTLS (587)', 'ssl' => 'SSL/TLS (465)', 'none' => 'None'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($k, $mail['encryption']) ?>><?= $l ?></option><?php endforeach; ?></select></div>
          <div class="field"><label>Username</label><input name="username" value="<?= e($mail['username']) ?>" autocomplete="off"></div>
          <div class="field span-2"><label>Password</label><input type="password" name="password" autocomplete="new-password" placeholder="<?= $mail['has_password'] ? '•••••••• (saved, encrypted) — leave blank to keep' : '' ?>">
            <?php if ($mail['has_password']): ?><label class="check small mt-1"><input type="checkbox" name="clear_password" value="1"> Clear saved password</label><?php endif; ?></div>
        </div>
        <div class="form-grid">
          <div class="field"><label>From email</label><input type="email" name="from_email" value="<?= e($mail['from_email']) ?>"><?= error_for('from_email') ?></div>
          <div class="field"><label>From name</label><input name="from_name" value="<?= e($mail['from_name']) ?>"></div>
        </div>
      </div>
      <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Save mail settings</button></div>
    </form>
    <form method="post" action="<?= e(url('/admin/settings/mail/test')) ?>" class="card">
      <?= csrf_field() ?>
      <div class="card-head"><h2>Send a test</h2></div>
      <div class="card-body"><div class="field"><label>Recipient</label><input type="email" name="to" value="<?= e(\App\Core\Auth::admin()['email'] ?? '') ?>" required></div>
        <p class="small subtle">Every attempt is recorded in the message log. Save settings first.</p></div>
      <div class="card-foot form-actions"><button class="btn" type="submit"><?= icon('send', 'sm') ?> Send test email</button></div>
    </form>
  </div>
</div>

<div class="tab-panel" id="general">
  <form method="post" action="<?= e(url('/admin/settings/general')) ?>" class="card" style="max-width:780px">
    <?= csrf_field() ?>
    <div class="card-body">
      <label class="switch mb-2"><input type="hidden" name="registration" value="0"><input type="checkbox" name="registration" value="1" <?= checked($general['registration'] === '1') ?>><span class="track"></span> Show “Start a free trial” link on the login page</label>
      <div class="form-grid mt-2">
        <div class="field"><label>Default plan for new sign-ups</label><div class="field-help">Required for self sign-up: without a plan the “Start a free trial” link stays hidden.</div><select name="default_plan"><option value="">—</option><?php foreach ($plans as $pl): ?><option value="<?= (int) $pl['id'] ?>" <?= selected($pl['id'], $general['default_plan']) ?>><?= e($pl['name']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Default timezone</label><select name="timezone"><?php foreach (\DateTimeZone::listIdentifiers() as $tz): ?><option <?= selected($tz, $general['timezone']) ?>><?= e($tz) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Grace period after expiry (days)</label><input type="number" min="0" max="90" name="grace_days" value="<?= e($general['grace_days']) ?>"><div class="field-help">Organizations are suspended automatically when a subscription is unpaid for longer than this.</div><?= error_for('grace_days') ?></div>
        <div class="field"><label>Invoice tax (%)</label><input type="number" min="0" max="100" step="0.01" name="tax_percent" value="<?= e($general['tax_percent']) ?>"><?= error_for('tax_percent') ?></div>
      </div>
    </div>
    <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Save</button></div>
  </form>
</div>
<?php \App\Core\View::push('scripts'); ?>
<script>
(function(){var d=document.getElementById('mail-driver'),f=document.getElementById('smtp-fields');function u(){f.style.display=d.value==='smtp'?'':'none';}d.addEventListener('change',u);u();})();
</script>
<?php \App\Core\View::endPush(); ?>
