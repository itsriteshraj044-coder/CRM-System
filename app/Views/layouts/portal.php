<?php
/**
 * Customer Portal layout: organization branding (name, logo, colour), no CRM navigation.
 * @var array $org @var string $slug @var ?array $identity @var string $content
 */
use App\Core\View;

$brandName = $org['custom_crm_name'] ?: $org['name'];
echo View::partial('partials/head', [
    'title' => $title ?? '', 'brandName' => $brandName . ' · Client portal',
    'primary' => $org['primary_color'] ?: (string) \App\Core\Settings::platform('branding.primary_color', '#4f46e5'),
    'favicon' => $org['favicon_path'] ?: null,
]);
?>
<body>
<style>
  .portal { min-height: 100vh; display: flex; flex-direction: column; }
  .portal-bar { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 14px 24px; background: var(--card); border-bottom: 1px solid var(--border); }
  .portal-brand { display: flex; align-items: center; gap: 10px; font-weight: 700; font-size: 16px; color: var(--text); text-decoration: none; min-width: 0; }
  .portal-brand img { height: 34px; max-width: 180px; object-fit: contain; }
  .portal-brand .brand-mark { background: var(--primary); color: #fff; }
  .portal-user { display: flex; align-items: center; gap: 10px; font-size: 13px; color: var(--text-2); min-width: 0; }
  .portal-user .truncate { max-width: 220px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .portal-main { flex: 1; width: 100%; max-width: 1080px; margin: 0 auto; padding: 28px 16px 48px; }
  .portal-narrow { max-width: 460px; margin: 6vh auto 0; }
  .portal-foot { text-align: center; padding: 18px 16px 26px; font-size: 12px; color: var(--text-3); }
  .portal-hero { margin-bottom: 22px; }
  .portal-hero h1 { font-size: clamp(24px, 3vw, 32px); letter-spacing: -.02em; margin: 0 0 6px; }
  .portal-hero p { margin: 0; color: var(--text-2); max-width: 680px; white-space: pre-line; }
  .portal-grid { display: grid; gap: 18px; grid-template-columns: repeat(auto-fit, minmax(min(100%, 460px), 1fr)); }
  .portal-table { width: 100%; border-collapse: collapse; font-size: 13.5px; }
  .portal-table th { text-align: left; font-size: 12px; font-weight: 600; color: var(--text-3); padding: 0 8px 8px; white-space: nowrap; }
  .portal-table td { padding: 10px 8px; border-top: 1px solid var(--border); vertical-align: middle; }
  .portal-table td.num, .portal-table th.num { text-align: right; white-space: nowrap; }
  .portal-table a { font-weight: 600; }
  .portal-empty { color: var(--text-3); font-size: 13px; padding: 8px 0 4px; }
  .portal-summary { display: flex; gap: 10px; flex-wrap: wrap; margin-bottom: 18px; }
  .portal-summary .pill { font-size: 13px; }
  .portal-thread { display: flex; flex-direction: column; gap: 14px; }
  .portal-msg { border-radius: var(--radius-md, 14px); padding: 12px 16px 14px; background: var(--surface); }
  .portal-msg.mine { background: color-mix(in srgb, var(--primary) 9%, var(--surface)); }
  .portal-msg .meta { display: flex; flex-wrap: wrap; gap: 6px 10px; font-size: 12px; color: var(--text-3); margin-bottom: 6px; }
  .portal-msg .meta strong { color: var(--text); font-size: 13px; }
  .portal-msg .body { white-space: pre-wrap; word-break: break-word; line-height: 1.55; }
  @media (max-width: 600px) { .portal-bar { padding: 12px 16px; } .portal-user .truncate { display: none; } .portal-table .hide-sm { display: none; } }
</style>
<div class="portal">
  <header class="portal-bar">
    <a class="portal-brand" href="<?= e(url('/portal/' . $slug . (!empty($identity) ? '/home' : ''))) ?>">
      <?php if (!empty($org['logo_path'])): ?><img src="<?= e(url('media/' . $org['logo_path'])) ?>" alt="<?= e($brandName) ?>"><?php else: ?>
      <span class="brand-mark"><?= e(initials($brandName)) ?></span><span><?= e($brandName) ?></span><?php endif; ?>
    </a>
    <?php if (!empty($identity)): ?>
    <div class="portal-user">
      <span class="truncate"><?= icon('user', 'sm') ?> <?= e($identity['email']) ?></span>
      <form method="post" action="<?= e(url('/portal/' . $slug . '/logout')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn-sm" type="submit"><?= icon('log-out', 'sm') ?> Sign out</button></form>
    </div>
    <?php endif; ?>
  </header>
  <main class="portal-main">
    <?= View::partial('partials/alerts') ?>
    <?= $content ?>
  </main>
  <footer class="portal-foot"><?= e($org['name']) ?><?= !empty($org['email']) ? ' · ' . e($org['email']) : '' ?><?= !empty($org['phone']) ? ' · ' . e($org['phone']) : '' ?></footer>
</div>
<script src="<?= asset('vendor/lucide.min.js') ?>"></script>
<script src="<?= asset('js/app.js') ?>"></script>
</body>
</html>
