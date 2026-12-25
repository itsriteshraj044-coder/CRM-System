<?php
use App\Core\Auth;
use App\Core\Session;
use App\Core\View;
use App\Services\Navigation;

$org = $currentOrg ?? \App\Core\Tenant::org();
$me = Auth::user();
$prefs = $me['preferences'] ? (json_decode((string) $me['preferences'], true) ?: []) : [];
$brandName = $org['custom_crm_name'] ?: $org['name'];
$path = $GLOBALS['request']->path ?? '/';
$nav = Navigation::org();
echo View::partial('partials/head', [
    'title' => $title ?? '', 'brandName' => $brandName,
    'primary' => $org['primary_color'] ?: (string) \App\Core\Settings::platform('branding.primary_color', '#4f46e5'),
    'favicon' => $org['favicon_path'] ?: null, 'theme' => $prefs['theme'] ?? 'system',
]);
?>
<body>
<div class="app">
  <aside class="sidebar" aria-label="Main navigation">
    <div class="sidebar-brand">
      <?php if ($org['logo_path']): ?>
        <img src="<?= e(url('media/' . $org['logo_path'])) ?>" alt="<?= e($brandName) ?>">
      <?php else: ?>
        <span class="brand-mark"><?= e(initials($brandName)) ?></span><span class="truncate"><?= e($brandName) ?></span>
      <?php endif; ?>
    </div>
    <nav>
      <?php foreach (Navigation::SECTIONS as $sk => $sLabel): if (empty($nav[$sk])) continue; ?>
        <div class="nav-section"><?= e($sLabel) ?></div>
        <?php foreach ($nav[$sk] as $key => $item):
            $active = $path === $item['url'] || ($item['url'] !== '/dashboard' && str_starts_with($path, $item['url'] . '/') && !($key === 'deals' && str_starts_with($path, '/deals/board')));
        ?>
          <a href="<?= e(url($item['url'])) ?>" class="nav-link <?= $active ? 'active' : '' ?>" title="<?= e($item['label']) ?>"><?= icon($item['icon']) ?><span><?= e($item['label']) ?></span></a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot">
      <a class="flex" href="<?= e(url('/profile')) ?>" style="text-decoration:none;color:inherit">
        <span class="avatar"><?= e(initials($me['name'])) ?></span>
        <div class="meta" style="min-width:0"><div class="truncate" style="color:#fff;font-weight:650"><?= e($me['name']) ?></div><div class="xs truncate"><?= e(Auth::role()['name'] ?? '') ?></div></div>
      </a>
    </div>
  </aside>

  <div class="main">
    <?php if (Auth::impersonating()): ?>
      <div class="impersonation-bar"><?= icon('eye', 'sm') ?> You are viewing <strong><?= e($org['name']) ?></strong> as <?= e($me['name']) ?> (super admin support session).
        <form method="post" action="<?= e(url('/impersonation/stop')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn-xs">Return to Super Admin</button></form></div>
    <?php endif; ?>
    <?php if ($org['status'] === 'trial' && $org['trial_ends_at']): $days = max(0, (int) ceil((strtotime($org['trial_ends_at'] . ' UTC') - time()) / 86400)); ?>
      <div class="impersonation-bar"><?= icon('sparkles', 'sm') ?> Trial: <?= $days ?> day<?= $days === 1 ? '' : 's' ?> left<?php if (Auth::isOrgAdmin()): ?> · <a href="<?= e(url('/billing')) ?>">View plans</a><?php endif; ?></div>
    <?php endif; ?>
    <header class="topbar">
      <button class="icon-btn menu-toggle" aria-label="Open menu"><?= icon('menu') ?></button>
      <div class="topbar-search">
        <?= icon('search', 'sm') ?>
        <input type="search" id="global-search" placeholder="Search leads, contacts, deals…  (Ctrl+K)" autocomplete="off" aria-label="Search">
        <div class="search-results hidden" id="search-results"></div>
      </div>
      <div class="topbar-actions">
        <?php if (can('leads.create')): ?>
          <a href="<?= e(url('/leads/create')) ?>" class="btn btn-primary hide-sm" style="height:48px;padding:0 22px"><?= icon('plus', 'sm') ?> New lead</a>
        <?php endif; ?>
        <button class="icon-btn" data-theme-toggle aria-label="Toggle dark mode" title="Toggle theme"><?= icon('moon') ?></button>
        <?php if (\App\Core\Modules::enabled('inbox') && can('inbox.view')): ?>
          <a class="icon-btn" href="<?= e(url('/inbox')) ?>" id="inbox-btn" data-unread-url="<?= e(url('/inbox/unread-count')) ?>" aria-label="Inbox" title="Inbox"><?= icon('inbox') ?><span class="dot hidden" id="inbox-dot">0</span></a>
        <?php endif; ?>
        <div class="dropdown" id="notif-dropdown">
          <button class="icon-btn" data-dropdown aria-label="Notifications"><?= icon('bell') ?><span class="dot hidden" id="notif-dot">0</span></button>
          <div class="dropdown-menu notif-menu" id="notif-menu">
            <div class="flex between" style="padding:12px 14px;border-bottom:1px solid var(--border)">
              <strong>Notifications</strong>
              <form method="post" action="<?= e(url('/notifications/read-all')) ?>" class="inline-form"><?= csrf_field() ?><button class="link-btn small">Mark all read</button></form>
            </div>
            <div id="notif-list"><div class="empty small" style="padding:28px">Loading…</div></div>
            <a href="<?= e(url('/notifications')) ?>" class="notif-item center small" style="border:0">View all notifications</a>
          </div>
        </div>
        <div class="dropdown">
          <button class="icon-btn" data-dropdown aria-label="Account menu"><span class="avatar"><?= e(initials($me['name'])) ?></span></button>
          <div class="dropdown-menu">
            <div class="head"><strong style="color:var(--text)"><?= e($me['name']) ?></strong><br><?= e($me['email']) ?></div>
            <div class="sep"></div>
            <a href="<?= e(url('/profile')) ?>"><?= icon('user', 'sm') ?> My profile</a>
            <a href="<?= e(url('/notifications')) ?>"><?= icon('bell', 'sm') ?> Notifications</a>
            <button data-theme-set="light"><?= icon('sun', 'sm') ?> Light mode</button>
            <button data-theme-set="dark"><?= icon('moon', 'sm') ?> Dark mode</button>
            <button data-theme-set="system"><?= icon('monitor', 'sm') ?> System theme</button>
            <div class="sep"></div>
            <form method="post" action="<?= e(url('/logout')) ?>"><?= csrf_field() ?><button type="submit"><?= icon('log-out', 'sm') ?> Sign out</button></form>
          </div>
        </div>
      </div>
    </header>
    <main class="content">
      <?= View::partial('partials/alerts') ?>
      <?= $content ?>
    </main>
  </div>
</div>
<script src="<?= asset('vendor/lucide.min.js') ?>"></script>
<script src="<?= asset('vendor/chart.umd.min.js') ?>"></script>
<script src="<?= asset('js/app.js') ?>"></script>
<?= View::stack('scripts') ?>
</body>
</html>
