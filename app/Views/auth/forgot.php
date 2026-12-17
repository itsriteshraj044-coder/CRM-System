<h1>Reset your password</h1>
<p class="muted mb-3">Enter your email and we'll send you a secure reset link.</p>
<form method="post" action="<?= e(url($action)) ?>">
  <?= csrf_field() ?>
  <div class="field">
    <label for="email">Email address</label>
    <input type="email" id="email" name="email" required autofocus>
    <?= error_for('email') ?>
  </div>
  <button class="btn btn-primary btn-lg w-full" type="submit">Send reset link</button>
</form>
<p class="center mt-2 small"><a href="<?= e(url(str_starts_with($action, '/admin') ? '/admin/login' : '/login')) ?>">Back to sign in</a></p>
