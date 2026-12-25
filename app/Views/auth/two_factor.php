<?php $action = $action ?? '/admin/login/2fa'; ?>
<h1>Two-factor authentication</h1>
<p class="muted mb-3">Enter the 6-digit code from your authenticator app, or one of your recovery codes.</p>
<form method="post" action="<?= e(url($action)) ?>" novalidate>
  <?= csrf_field() ?>
  <div class="field">
    <label for="code">Authentication code</label>
    <input type="text" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="40" required autofocus placeholder="123456">
    <?= error_for('code') ?>
  </div>
  <button class="btn btn-primary btn-lg w-full" type="submit">Verify</button>
</form>
<p class="small subtle mt-2">Lost your device? Use a recovery code (format XXXXX-XXXXX). If you have none left, another operator can reset your two-factor setup on the server with <code>php bin/console admin:2fa-reset your@email</code>.</p>
<p class="small mt-1"><a href="<?= e(url('/admin/login')) ?>">Back to sign in</a></p>
