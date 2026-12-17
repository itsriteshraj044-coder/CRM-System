<?php
use App\Core\View;

$brand = $brand ?? ['name' => platform_name(), 'logo' => \App\Core\Settings::platform('branding.logo'), 'color' => null];
echo View::partial('partials/head', ['title' => $title ?? '', 'brandName' => $brand['name'], 'primary' => $brand['color'] ?: (string) \App\Core\Settings::platform('branding.primary_color', '#4f46e5')]);
?>
<body>
<div class="auth">
  <section class="auth-side">
    <div class="sidebar-brand" style="padding:0;position:relative;z-index:1">
      <?php if (!empty($brand['logo'])): ?><img src="<?= e(url('media/' . $brand['logo'])) ?>" alt="<?= e($brand['name']) ?>" style="height:36px"><?php else: ?>
      <span class="brand-mark"><?= e(initials($brand['name'])) ?></span><span><?= e($brand['name']) ?></span><?php endif; ?>
    </div>
    <div style="position:relative;z-index:1">
      <h2><?= e($sideTitle ?? 'Every lead, every deal, one place.') ?></h2>
      <p class="mt-2"><?= e($sideText ?? 'Capture Facebook & Instagram leads in real time, route them to the right person instantly, and close more deals with pipelines, automation and analytics.') ?></p>
      <ul class="auth-points">
        <li><?= icon('zap') ?> Real-time Meta Lead Ads sync</li>
        <li><?= icon('shuffle') ?> Smart round-robin assignment</li>
        <li><?= icon('kanban-square') ?> Visual pipelines & automation</li>
        <li><?= icon('shield-check') ?> Secure, isolated workspaces</li>
      </ul>
    </div>
    <div class="xs" style="color:#8b90a8;position:relative;z-index:1">© <?= date('Y') ?> <?= e(platform_name()) ?></div>
  </section>
  <main class="auth-main">
    <div class="auth-box">
      <?= View::partial('partials/alerts') ?>
      <?= $content ?>
    </div>
  </main>
</div>
<script src="<?= asset('vendor/lucide.min.js') ?>"></script>
<script src="<?= asset('js/app.js') ?>"></script>
</body>
</html>
