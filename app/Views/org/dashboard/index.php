<?php
use App\Services\DashboardWidgets;

$me = user();
$hour = (int) fmt_date(now_utc(), 'G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
?>
<div class="page-head">
  <div>
    <h1><?= e($greet) ?>, <?= e(explode(' ', $me['name'])[0]) ?></h1>
    <p>Here's what's happening in <?= e(\App\Core\Tenant::org()['name']) ?> over the last <?= (int) $days ?> days.</p>
  </div>
  <div class="page-actions">
    <div class="seg">
      <?php foreach ([7, 30, 90] as $d): ?><a href="<?= e(url('/dashboard', ['days' => $d])) ?>" class="<?= $days === $d ? 'active' : '' ?>"><?= $d ?>d</a><?php endforeach; ?>
    </div>
    <button class="btn btn-sm" data-modal-open="widgets-modal"><?= icon('layout-grid', 'sm') ?> Customize</button>
  </div>
</div>

<?php if (!$widgets): ?>
  <div class="card"><div class="empty"><?= icon('layout-dashboard') ?><h3>Your dashboard is empty</h3><p>Choose widgets to display.</p><button class="btn btn-primary" data-modal-open="widgets-modal">Customize dashboard</button></div></div>
<?php endif; ?>

<div class="widget-grid">
<?php foreach ($widgets as $key => $w):
    [$label, $width] = DashboardWidgets::WIDGETS[$key];
    if (str_starts_with($key, 'kpi_')): ?>
    <div class="card stat <?= e($width) ?>">
      <div class="stat-icon"><?= icon($w['icon'] ?? 'activity') ?></div>
      <div>
        <div class="stat-label"><?= e($label) ?></div>
        <div class="stat-value"><?= e($w['value']) ?></div>
        <?php if (!empty($w['delta'])): ?><div class="stat-delta <?= e($w['delta'][0]) ?>"><?= e($w['delta'][1]) ?></div><?php endif; ?>
        <?php if (!empty($w['sub'])): ?><div class="stat-delta subtle"><?= e($w['sub']) ?></div><?php endif; ?>
      </div>
    </div>
  <?php elseif (isset($w['chart'])): ?>
    <div class="card <?= e($width) ?>">
      <div class="card-head"><h3><?= e($label) ?></h3></div>
      <div class="card-body">
        <?php if (!empty($w['empty'])): ?><div class="empty small" style="padding:40px 10px">No data for this period yet.</div>
        <?php else: ?><div class="chart-box sm"><canvas data-chart="<?= json_attr($w['chart']) ?>"></canvas></div><?php endif; ?>
      </div>
    </div>
  <?php else: ?>
    <div class="card <?= e($width) ?>">
      <div class="card-head"><h3><?= e($label) ?></h3>
        <?php $more = ['recent_leads' => '/leads', 'my_tasks' => '/tasks', 'upcoming_followups' => '/leads', 'top_performers' => '/reports'][$key] ?? null;
        if ($more): ?><a class="small" href="<?= e(url($more)) ?>">View all</a><?php endif; ?></div>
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
