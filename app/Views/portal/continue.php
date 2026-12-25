<?php
/**
 * Sign-in link landing page. The link only signs in after this button is pressed (POST), so email security
 * scanners that open links in advance cannot use up the one-time token.
 * @var array $org @var string $slug @var string $token
 */
?>
<div class="portal-narrow">
  <div class="card">
    <div class="card-body" style="padding:28px;text-align:center">
      <span class="chip-icon" style="margin-bottom:12px"><?= icon('log-in') ?></span>
      <h1 style="font-size:24px;margin:0 0 6px">Continue to your portal</h1>
      <p class="muted" style="margin:0 0 20px">Press the button to sign in to <?= e($org['custom_crm_name'] ?: $org['name']) ?>.</p>
      <form method="post" action="<?= e(url('/portal/' . $slug . '/auth/' . $token)) ?>">
        <?= csrf_field() ?>
        <button class="btn btn-primary btn-lg w-full" type="submit"><?= icon('arrow-right', 'sm') ?> Continue</button>
      </form>
    </div>
  </div>
</div>
