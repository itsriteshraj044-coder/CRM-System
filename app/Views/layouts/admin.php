<?php
use App\Core\Auth;
use App\Core\View;
use App\Services\Navigation;

$admin = Auth::admin();
$path = $GLOBALS['request']->path ?? '/';
$logo = \App\Core\Settings::platform('branding.logo');
echo View::partial('partials/head', ['title' => ($title ?? '') . ' · Super Admin']);
?>
<body>
<div class="app">
  <aside class="sidebar" aria-label="Super admin navigation">
    <div class="sidebar-brand">
      <?php if ($logo): ?><img src="<?= e(url('media/' . $logo)) ?>" alt="<?= e(platform_name()) ?>"><?php else: ?>
      <span class="brand-mark"><?= e(initials(platform_name())) ?></span><span class="truncate"><?= e(platform_name()) ?></span><?php endif; ?>
    </div>
    <div class="sidebar-org"><strong>Super Admin</strong>Platform control centre</div>
    <nav>
      <?php foreach (Navigation::admin() as $section => $items): ?>
        <div class="nav-section"><?= e($section) ?></div>
        <?php foreach ($items as [$label, $ic, $url]):
            $active = $path === $url || ($url !== '/admin' && str_starts_with($path, $url));
        ?>
          <a href="<?= e(url($url)) ?>" class="nav-link <?= $active ? 'active' : '' ?>" title="<?= e($label) ?>"><?= icon($ic) ?><span><?= e($label) ?></span></a>
        <?php endforeach; ?>
      <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot xs"><div class="flex"><span class="avatar"><?= e(initials($admin['name'] ?? 'SA')) ?></span><div class="meta" style="min-width:0"><div class="truncate" style="color:#fff;font-weight:650"><?= e($admin['name'] ?? 'Super Admin') ?></div><div class="truncate">v<?= e(config('app.version')) ?> · PHP <?= PHP_VERSION ?></div></div></div></div>
  </aside>
  <div class="main">
    <header class="topbar">
      <button class="icon-btn menu-toggle" aria-label="Open menu"><?= icon('menu') ?></button>
      <form class="topbar-search" method="get" action="<?= e(url('/admin/organizations')) ?>">
        <?= icon('search', 'sm') ?><input type="search" name="q" placeholder="Search organizations…" aria-label="Search organizations">
      </form>
      <div class="topbar-actions">
        <a href="<?= e(url('/admin/organizations/create')) ?>" class="btn btn-primary hide-sm" style="height:48px;padding:0 22px"><?= icon('plus', 'sm') ?> New organization</a>
        <button class="icon-btn" data-theme-toggle aria-label="Toggle dark mode"><?= icon('moon') ?></button>
        <div class="dropdown">
          <button class="icon-btn" data-dropdown aria-label="Account"><span class="avatar"><?= e(initials($admin['name'])) ?></span></button>
          <div class="dropdown-menu">
            <div class="head"><strong style="color:var(--text)"><?= e($admin['name']) ?></strong><br><?= e($admin['email']) ?></div>
            <div class="sep"></div>
            <a href="<?= e(url('/admin/profile')) ?>"><?= icon('user', 'sm') ?> My account</a>
            <form method="post" action="<?= e(url('/admin/logout')) ?>"><?= csrf_field() ?><button type="submit"><?= icon('log-out', 'sm') ?> Sign out</button></form>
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
