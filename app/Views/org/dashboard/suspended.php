<h1>Account <?= $org['status'] === 'cancelled' ? 'cancelled' : 'suspended' ?></h1>
<p class="muted mt-1">Access to <strong><?= e($org['name']) ?></strong> is currently paused<?= $org['suspended_reason'] ? ': ' . e($org['suspended_reason']) : '.' ?></p>
<p class="muted">Your data is safe and has not been deleted. <?= $isAdmin ? 'Review your subscription to restore access, or contact platform support.' : 'Please contact your organization administrator.' ?></p>
<div class="flex mt-2">
  <?php if ($isAdmin): ?><a class="btn btn-primary" href="<?= e(url('/billing')) ?>">View billing</a><?php endif; ?>
  <form method="post" action="<?= e(url('/logout')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn" type="submit">Sign out</button></form>
</div>
