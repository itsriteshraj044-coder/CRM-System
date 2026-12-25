<?php
/** @var array $org @var array $portal @var string $slug */
$brandName = $org['custom_crm_name'] ?: $org['name'];
?>
<div class="portal-narrow">
  <div class="card">
    <div class="card-body" style="padding:28px">
      <h1 style="font-size:24px;margin:0 0 6px"><?= e($portal['headline']) ?></h1>
      <p class="muted" style="margin:0 0 20px;white-space:pre-line"><?= e($portal['welcome']) ?></p>
      <form method="post" action="<?= e(url('/portal/' . $slug . '/login')) ?>" novalidate>
        <?= csrf_field() ?>
        <div class="field">
          <label for="email">Your email address</label>
          <input type="email" id="email" name="email" maxlength="190" autocomplete="email" required autofocus placeholder="you@example.com">
          <div class="field-help">We will email you a secure sign-in link. No password needed.</div>
        </div>
        <button class="btn btn-primary btn-lg w-full" type="submit"><?= icon('mail', 'sm') ?> Email me a sign-in link</button>
      </form>
    </div>
  </div>
  <p class="xs subtle center mt-2">Client portal of <?= e($brandName) ?></p>
</div>
