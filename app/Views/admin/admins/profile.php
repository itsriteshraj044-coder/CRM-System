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

<div class="card mt-2" id="two-factor" style="max-width:640px">
  <div class="card-head"><h2>Two-factor authentication</h2><?= $twoFactor ? badge('On', '#10b981') : badge('Off', '#64748b') ?></div>
  <div class="card-body">
    <?php if ($recoveryCodes): ?>
      <div class="alert alert-warning"><?= icon('key-round') ?><div style="flex:1"><strong>Your recovery codes</strong> — each works once if you lose your authenticator. Store them somewhere safe now: they will not be shown again.
        <pre class="mono mt-1" id="recovery-codes" style="background:var(--surface-2);border:1px solid var(--border);border-radius:10px;padding:12px"><?= e(implode("\n", $recoveryCodes)) ?></pre></div></div>
    <?php endif; ?>
    <?php if ($twoFactor): ?>
      <p class="small muted">Sign-in asks for a 6-digit code from your authenticator app after your password. Recovery codes left: <strong><?= (int) $recoveryLeft ?></strong>.</p>
      <form method="post" action="<?= e(url('/admin/profile/2fa/disable')) ?>" data-confirm="Turn off two-factor authentication for your account?">
        <?= csrf_field() ?>
        <div class="form-grid">
          <div class="field"><label class="req">Current password</label><input type="password" name="current_password" autocomplete="current-password" required><?= error_for('current_password') ?></div>
          <div class="field"><label class="req">Code or recovery code</label><input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="40" required></div>
        </div>
        <button class="btn" type="submit">Turn off two-factor authentication</button>
      </form>
    <?php elseif ($setupSecret): ?>
      <ol class="small">
        <li>In your authenticator app (Google Authenticator, Microsoft Authenticator, 1Password…) add an account manually with this key (time-based, 6 digits, 30 seconds):</li>
      </ol>
      <div class="copy-field mb-1"><input id="totp-secret" readonly value="<?= e(trim(chunk_split($setupSecret, 4, ' '))) ?>"><button class="btn" type="button" data-copy="totp-secret"><?= icon('copy', 'sm') ?> Copy</button></div>
      <p class="xs subtle">Or paste this setup link into an app that accepts <code>otpauth://</code> URIs:</p>
      <div class="copy-field mb-2"><input id="totp-uri" readonly value="<?= e($setupUri) ?>"><button class="btn" type="button" data-copy="totp-uri"><?= icon('copy', 'sm') ?> Copy</button></div>
      <form method="post" action="<?= e(url('/admin/profile/2fa/enable')) ?>" class="flex">
        <?= csrf_field() ?>
        <input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" placeholder="6-digit code" required style="max-width:180px">
        <button class="btn btn-primary" type="submit">Confirm and turn on</button>
      </form>
    <?php else: ?>
      <p class="small muted">Protect this super admin account with a second factor: after your password you will also enter a code from an authenticator app on your phone.</p>
      <form method="post" action="<?= e(url('/admin/profile/2fa/setup')) ?>"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><?= icon('shield-check', 'sm') ?> Set up two-factor authentication</button></form>
    <?php endif; ?>
  </div>
</div>
