<?php
use App\Services\DashboardWidgets;
use App\Services\Navigation;

$me = user();
$hour = (int) fmt_date(now_utc(), 'G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$navFlat = array_merge([], ...array_values(Navigation::org()));
$tabs = array_intersect_key($navFlat, array_flip(['dashboard', 'leads', 'pipeline', 'contacts', 'tasks', 'calendar', 'reports']));
$tileDesc = [
    'meta' => 'Capture Facebook & Instagram leads in real time', 'automation' => 'Auto-assign, follow up and notify your team',
    'assignment' => 'Route every new lead to the right person', 'users' => 'Invite employees and manage access',
    'products' => 'Your catalogue of products and services', 'customers' => 'Lifetime value and purchase history',
];
$sideTiles = array_slice(array_intersect_key($navFlat, $tileDesc), 0, 4, true);
$rowTiles = array_slice(array_intersect_key($navFlat, array_flip(['integrations', 'reports', 'calendar', 'teams'])), 0, 2, true);
$kpiStyles = ['', 'lime', 'dark', ''];
$kpiIndex = 0;
$showPromo = isset($navFlat['meta']) && !\App\Core\DB::value('SELECT id FROM meta_pages WHERE organization_id = ? AND is_selected = 1 LIMIT 1', [\App\Core\Tenant::id()]);
?>
<div class="dash-hero">
  <div>
    <h1 class="hero-title">Growing <span class="hero-chip"><?= icon('users-round') ?></span> your leads<br>and <span class="hero-chip lime"><?= icon('sparkles') ?></span> pipeline</h1>
    <p><?= e($greet) ?>, <?= e(explode(' ', $me['name'])[0]) ?>. Here's what's happening in <?= e(\App\Core\Tenant::org()['name']) ?> over the last <?= (int) $days ?> days.</p>
  </div>
  <div class="page-actions">
    <button class="icon-btn" data-modal-open="widgets-modal" title="Customize dashboard" aria-label="Customize dashboard"><?= icon('settings-2') ?></button>
    <?php if (can('leads.create')): ?><a href="<?= e(url('/leads/create')) ?>" class="btn btn-primary btn-lg"><?= icon('plus', 'sm') ?> Add a new lead</a><?php endif; ?>
  </div>
</div>

<div class="flex between flex-wrap mb-2" style="gap:12px">
  <nav class="tabs" style="margin:0" aria-label="Quick navigation">
    <?php foreach ($tabs as $k => $t): ?><a href="<?= e(url($t['url'])) ?>" class="<?= $k === 'dashboard' ? 'active' : '' ?>"><?= e($k === 'dashboard' ? 'Overview' : $t['label']) ?></a><?php endforeach; ?>
  </nav>
  <div class="seg">
    <?php foreach ([7, 30, 90] as $d): ?><a href="<?= e(url('/dashboard', ['days' => $d])) ?>" class="<?= $days === $d ? 'active' : '' ?>"><?= $d ?> days</a><?php endforeach; ?>
  </div>
</div>

<?php if (!$widgets): ?>
  <div class="card"><div class="empty"><?= icon('layout-dashboard') ?><h3>Your dashboard is empty</h3><p>Choose widgets to display.</p><button class="btn btn-primary" data-modal-open="widgets-modal">Customize dashboard</button></div></div>
<?php endif; ?>

<div class="dash">
<div>
<div class="widget-grid">
<?php foreach ($widgets as $key => $w):
    [$label, $width] = DashboardWidgets::WIDGETS[$key];
    if (str_starts_with($key, 'kpi_')): $style = $kpiStyles[$kpiIndex++ % 4]; $pct = max(0, min(100, (int) ($w['pct'] ?? 0))); $on = (int) round($pct / 100 * 8); ?>
    <div class="card stat <?= e($style) ?> <?= e($width) ?>">
      <div class="stat-top"><span class="stat-icon"><?= icon($w['icon'] ?? 'activity') ?></span><span class="stat-label"><?= e($label) ?></span></div>
      <div>
        <div class="stat-value"><?= e($w['value']) ?><?php if (!empty($w['pill'])): ?><span class="stat-pill"><?= e($w['pill']) ?></span><?php endif; ?></div>
        <?php if (!empty($w['delta'])): ?><div class="stat-delta <?= e($w['delta'][0]) ?> mt-1"><?= e($w['delta'][1]) ?></div><?php elseif (!empty($w['sub'])): ?><div class="stat-delta mt-1"><?= e($w['sub']) ?></div><?php endif; ?>
      </div>
      <div class="segbar" aria-hidden="true"><?php for ($i = 0; $i < 8; $i++): ?><i class="<?= $i < $on ? 'on' : '' ?>"></i><?php endfor; ?></div>
    </div>
  <?php elseif (isset($w['chart'])): ?>
    <div class="card <?= e($width) ?>">
      <div class="card-head"><h3><span class="chip-icon"><?= icon(str_contains($key, 'source') || str_contains($key, 'split') ? 'pie-chart' : 'bar-chart-3', 'sm') ?></span><?= e($label) ?></h3></div>
      <div class="card-body">
        <?php if (!empty($w['empty'])): ?><div class="empty small" style="padding:40px 10px">No data for this period yet.</div>
        <?php else: ?><div class="chart-box sm"><canvas data-chart="<?= json_attr($w['chart']) ?>"></canvas></div><?php endif; ?>
      </div>
    </div>
  <?php else: ?>
    <div class="card <?= e($width) ?>">
      <div class="card-head"><h3><span class="chip-icon"><?= icon(['recent_leads' => 'users-round', 'my_tasks' => 'check-square', 'upcoming_followups' => 'calendar-clock', 'top_performers' => 'trophy', 'campaign_leads' => 'megaphone', 'my_targets' => 'target'][$key] ?? 'list', 'sm') ?></span><?= e($label) ?></h3>
        <?php $more = ['recent_leads' => '/leads', 'my_tasks' => '/tasks', 'upcoming_followups' => '/leads', 'top_performers' => '/reports', 'my_targets' => '/targets'][$key] ?? null;
        if ($more): ?><a class="btn btn-sm" href="<?= e(url($more)) ?>">View all <?= icon('arrow-up-right', 'sm') ?></a><?php endif; ?></div>
      <div class="card-body" style="padding-top:4px;padding-bottom:4px">
        <?php if (!$w['rows']): ?><div class="empty small" style="padding:28px 10px">Nothing here yet.</div><?php else: ?>
        <ul class="list">
          <?php foreach ($w['rows'] as $r): ?>
            <li>
            <?php if ($key === 'recent_leads'): ?>
              <span class="avatar sm"><?= e(initials($r['full_name'])) ?></span>
              <div style="flex:1;min-width:0"><a href="<?= e(url('/leads/' . $r['id'])) ?>" style="font-weight:550;color:var(--text)"><?= e($r['full_name']) ?></a>
                <div class="xs subtle truncate"><?= e($r['email'] ?: $r['phone']) ?><?= $r['meta_platform'] ? ' · ' . ($r['meta_platform'] === 'ig' ? 'Instagram' : 'Facebook') : '' ?></div></div>
              <?= $r['status'] ? badge($r['status'], $r['status_color']) : '' ?><span class="xs subtle nowrap"><?= e(time_ago($r['created_at'])) ?></span>
            <?php elseif ($key === 'my_tasks'): $overdue = $r['due_at'] && strtotime($r['due_at'] . ' UTC') < time(); ?>
              <?= icon(['call' => 'phone', 'email' => 'mail', 'meeting' => 'users', 'whatsapp' => 'message-circle'][$r['type']] ?? 'check-square', 'sm') ?>
              <div style="flex:1;min-width:0" class="truncate"><a href="<?= e(url('/tasks?task=' . $r['id'])) ?>" style="color:var(--text)"><?= e($r['title']) ?></a></div>
              <span class="badge priority-<?= e($r['priority']) ?>"><?= e(ucfirst($r['priority'])) ?></span>
              <span class="xs nowrap <?= $overdue ? 'text-danger' : 'subtle' ?>"><?= $r['due_at'] ? e(fmt_datetime($r['due_at'])) : 'No due date' ?></span>
            <?php elseif ($key === 'upcoming_followups'): ?>
              <?= icon('calendar-clock', 'sm') ?>
              <div style="flex:1;min-width:0"><a href="<?= e(url('/leads/' . $r['id'])) ?>" style="color:var(--text);font-weight:550"><?= e($r['full_name']) ?></a><div class="xs subtle"><?= e($r['phone']) ?></div></div>
              <span class="xs nowrap"><?= e(fmt_datetime($r['next_follow_up_at'])) ?></span>
            <?php elseif ($key === 'my_targets'): ?>
              <div style="flex:1;min-width:0"><div class="flex between"><strong><?= e($r['label']) ?></strong><span class="small"><?= e($r['achieved']) ?> / <?= e($r['target']) ?></span></div><div class="progress mt-1"><span style="width:<?= min(100, (int) $r['pct']) ?>%"></span></div></div>
              <?= badge($r['pct'] . '% · ' . $r['status'][0], $r['status'][1]) ?>
            <?php elseif ($key === 'top_performers'): $rate = $r['leads'] ? round(100 * $r['won'] / $r['leads']) : 0; ?>
              <span class="avatar sm"><?= e(initials($r['name'])) ?></span>
              <div style="flex:1;min-width:0"><div style="font-weight:550"><?= e($r['name']) ?></div><div class="progress mt-1"><span style="width:<?= (int) $rate ?>%"></span></div></div>
              <span class="small nowrap"><?= (int) $r['won'] ?>/<?= (int) $r['leads'] ?> · <?= (int) $rate ?>%</span>
            <?php endif; ?>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>
      </div>
    </div>
  <?php endif; ?>
<?php endforeach; ?>
</div>
</div>

<aside class="dash-side" aria-label="Shortcuts">
  <?php if ($rowTiles): ?><div class="tile-row">
    <?php foreach ($rowTiles as $t): ?><a class="tile" href="<?= e(url($t['url'])) ?>"><span class="chip-icon"><?= icon($t['icon']) ?></span><span class="t"><?= e($t['label']) ?></span></a><?php endforeach; ?>
  </div><?php endif; ?>
  <?php if ($showPromo): ?>
    <div class="promo">
      <h3>Take your lead capture to the next level</h3>
      <a class="btn" href="<?= e(url('/integrations/meta')) ?>">Connect Facebook Ads <?= icon('arrow-right', 'sm') ?></a>
    </div>
  <?php endif; ?>
  <?php foreach ($sideTiles as $k => $t): ?>
    <a class="tile" href="<?= e(url($t['url'])) ?>">
      <span class="chip-icon"><?= icon($t['icon']) ?></span>
      <span><span class="t"><?= e($t['label']) ?></span><span class="d" style="display:block"><?= e($tileDesc[$k]) ?></span></span>
      <span class="arrow"><?= icon('arrow-up-right') ?></span>
    </a>
  <?php endforeach; ?>
</aside>
</div>

<div class="modal-backdrop" id="widgets-modal">
  <div class="modal">
    <form method="post" action="<?= e(url('/dashboard/widgets')) ?>">
      <?= csrf_field() ?>
      <div class="modal-head"><h2>Customize dashboard</h2><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
      <div class="modal-body">
        <p class="muted small">Tick widgets to show and use the arrows to set their order.</p>
        <ul class="list" id="widget-list">
          <?php $ordered = array_merge($selected, array_diff(array_keys($available), $selected));
          foreach ($ordered as $k): ?>
            <li data-key="<?= e($k) ?>">
              <label class="check" style="flex:1;margin:0"><input type="checkbox" name="widgets[]" value="<?= e($k) ?>" <?= in_array($k, $selected, true) ? 'checked' : '' ?>> <?= e($available[$k]['label']) ?></label>
              <button type="button" class="btn btn-xs btn-ghost" data-move="-1" aria-label="Move up"><?= icon('chevron-up', 'sm') ?></button>
              <button type="button" class="btn btn-xs btn-ghost" data-move="1" aria-label="Move down"><?= icon('chevron-down', 'sm') ?></button>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php if (\App\Core\Auth::isOrgAdmin()): ?>
          <label class="check mt-2"><input type="checkbox" name="org_default" value="1"> Save as the default dashboard for everyone in the organization</label>
        <?php endif; ?>
      </div>
      <div class="modal-foot">
        <button class="btn btn-ghost" type="submit" name="reset" value="1">Reset to default</button>
        <button class="btn btn-primary" type="submit">Save layout</button>
      </div>
    </form>
  </div>
</div>
<?php \App\Core\View::push('scripts'); ?>
<script>
document.getElementById('widget-list').addEventListener('click', function (e) {
  var b = e.target.closest('[data-move]'); if (!b) return;
  var li = b.closest('li'), dir = +b.dataset.move;
  if (dir < 0 && li.previousElementSibling) li.parentNode.insertBefore(li, li.previousElementSibling);
  if (dir > 0 && li.nextElementSibling) li.parentNode.insertBefore(li.nextElementSibling, li);
});
</script>
<?php \App\Core\View::endPush(); ?>
