<?php
/**
 * Marketing unsubscribe page (no login). @var string $token @var array $org @var string $channel @var string $address @var bool $done
 */
use App\Core\View;
use App\Services\Campaigns;

echo View::partial('partials/head', [
    'title' => 'Unsubscribe', 'brandName' => $org['name'],
    'primary' => $org['primary_color'] ?: (string) \App\Core\Settings::platform('branding.primary_color', '#4f46e5'),
    'favicon' => $org['favicon_path'] ?: null,
]);
$channelLabel = Campaigns::CHANNELS[$channel] ?? 'marketing';
?>
<body>
<style>
  .unsub { min-height: 100vh; display: grid; place-items: center; padding: 24px 16px; background: var(--bg); }
  .unsub .card { width: 100%; max-width: 460px; }
  .unsub .card-body { padding: 30px 28px; text-align: center; }
  .unsub .chip-icon { margin: 0 auto 14px; }
  .unsub h1 { font-size: 22px; margin: 0 0 8px; letter-spacing: -.02em; }
  .unsub .addr { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px; color: var(--text-2); }
</style>
<main class="unsub">
  <div class="card">
    <div class="card-body">
      <?php if ($done): ?>
        <span class="chip-icon" style="background:color-mix(in srgb,var(--success) 16%,var(--surface));color:var(--success)"><?= icon('check') ?></span>
        <h1>You are unsubscribed</h1>
        <p class="muted"><span class="addr"><?= e($address) ?></span> will no longer receive <?= e(strtolower($channelLabel)) ?> marketing from <strong><?= e($org['name']) ?></strong>.</p>
        <p class="xs subtle mt-2">You may still receive messages about your own requests or orders.</p>
      <?php else: ?>
        <span class="chip-icon"><?= icon('mail-x') ?></span>
        <h1>Unsubscribe?</h1>
        <p class="muted">Stop <?= e(strtolower($channelLabel)) ?> marketing from <strong><?= e($org['name']) ?></strong> to <span class="addr"><?= e($address) ?></span>.</p>
        <form method="post" action="<?= e(url('/u/' . $token)) ?>" class="mt-2">
          <?= csrf_field() ?>
          <button class="btn btn-primary" type="submit"><?= icon('bell-off', 'sm') ?> Unsubscribe</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
</main>
<script src="<?= asset('vendor/lucide.min.js') ?>"></script>
<script>window.lucide && window.lucide.createIcons();</script>
</body>
</html>
