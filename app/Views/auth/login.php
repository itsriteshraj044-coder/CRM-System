<?php $action = $action ?? '/login'; $isAdmin = $isAdmin ?? false; ?>
<h1><?= $isAdmin ? 'Super Admin sign in' : 'Welcome back' ?></h1>
<p class="muted mb-3"><?= $isAdmin ? 'Platform administration access only.' : 'Sign in to ' . e($brand['name'] ?? platform_name()) . ' to continue.' ?></p>
<form method="post" action="<?= e(url($action)) ?>" novalidate>
  <?= csrf_field() ?>
  <div class="field">
    <label for="email">Email address</label>
    <input type="email" id="email" name="email" value="<?= e(old('email')) ?>" autocomplete="username" required autofocus>
    <?= error_for('email') ?>
  </div>
  <div class="field">
    <div class="flex between"><label for="password">Password</label>
      <a class="small" href="<?= e(url($isAdmin ? '/admin/forgot-password' : '/forgot-password')) ?>">Forgot password?</a></div>
    <input type="password" id="password" name="password" autocomplete="current-password" required>
    <?= error_for('password') ?>
  </div>
  <button class="btn btn-primary btn-lg w-full" type="submit">Sign in</button>
</form>
<?php if (!$isAdmin && \App\Controllers\Auth\RegisterController::signupPlan()): ?>
  <div class="divider-text">New here?</div>
  <a href="<?= e(url('/register')) ?>" class="btn w-full">Start a free trial</a>
<?php endif; ?>
