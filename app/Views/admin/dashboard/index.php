<?php
$statusColors = ['trial' => '#6366f1', 'active' => '#10b981', 'suspended' => '#f59e0b', 'cancelled' => '#ef4444'];
?>
<div class="page-head">
  <div><h1>Platform overview</h1><p>Every organization, subscription and integration at a glance.</p></div>
  <div class="page-actions">
    <a class="btn" href="<?= e(url('/admin/integration-health')) ?>"><?= icon('activity', 'sm') ?> Integration health</a>
    <a class="btn btn-primary" href="<?= e(url('/admin/organizations/create')) ?>"><?= icon('plus', 'sm') ?> New organization</a>
  </div>
</div>

<?php if ($migration): ?><div class="alert alert-<?= e($migration[0]) ?>"><?= icon($migration[0] === 'success' ? 'check-circle' : 'alert-circle', 'sm') ?> <?= e($migration[1]) ?></div><?php endif; ?>
<?php if ($pendingMigrations): ?><div class="alert alert-warning"><?= icon('database', 'sm') ?> <?= (int) $pendingMigrations ?> database migration(s) are waiting for the upload to finish. <a href="<?= e(url('/admin/system')) ?>">Open System Status</a></div><?php endif; ?>

<div class="grid grid-4 mb-2">
  <div class="card stat"><div class="stat-top"><span class="stat-icon"><?= icon('building') ?></span><span class="stat-label">Organizations</span></div><div><div class="stat-value"><?= number_format($kpi['orgs']) ?></div><div class="stat-delta mt-1"><?= (int) $byStatus['active'] ?> active · <?= (int) $byStatus['trial'] ?> trial</div></div></div>
  <div class="card stat lime"><div class="stat-top"><span class="stat-icon"><?= icon('dollar-sign') ?></span><span class="stat-label">Est. MRR</span></div><div><div class="stat-value"><?= e(money($kpi['mrr'], 'USD')) ?></div><div class="stat-delta mt-1"><?= (int) $kpi['open_invoices'] ?> open invoice(s)</div></div></div>
  <div class="card stat dark"><div class="stat-top"><span class="stat-icon"><?= icon('users') ?></span><span class="stat-label">Users</span></div><div><div class="stat-value"><?= number_format($kpi['users']) ?></div><div class="stat-delta mt-1">across all workspaces</div></div></div>
  <div class="card stat"><div class="stat-top"><span class="stat-icon"><?= icon('users-round') ?></span><span class="stat-label">Leads (30 days)</span></div><div><div class="stat-value"><?= number_format($kpi['leads_30d']) ?></div><div class="stat-delta mt-1"><?= number_format($kpi['leads_today']) ?> today</div></div></div>
</div>

<div class="card mb-2">
  <div class="card-head"><h2><span class="chip-icon"><?= icon('sparkles', 'sm') ?></span>What's new in every workspace</h2>
    <div class="dropdown">
      <button class="btn btn-lime btn-sm" data-dropdown><?= icon('sparkles', 'sm') ?> Create demo workspace</button>
      <div class="dropdown-menu">
        <div class="head">A new organization filled with sample data for all modules</div>
        <?php foreach ($profiles as $pKey => $profile): ?>
          <form method="post" action="<?= e(url('/admin/organizations/demo')) ?>" data-confirm="Create the <?= e($profile['label']) ?> demo organization?" data-confirm-style="primary">
            <?= csrf_field() ?><input type="hidden" name="industry" value="<?= e($pKey) ?>">
            <button type="submit"><?= icon($pKey === 'travel' ? 'plane' : 'building-2', 'sm') ?> <?= e($profile['label']) ?> demo</button>
          </form>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <div class="card-body">
    <p class="muted small" style="margin-top:0">These modules live inside each organization's CRM (not in this super admin panel). Open a workspace with <strong>Sign in as</strong> to use them, or switch modules per organization under Organizations → Modules and per plan under Plans.</p>
    <div class="feature-list">
      <?php foreach ($whatsNew as $f): ?>
        <div class="feature-item" style="align-items:flex-start;justify-content:flex-start"><span class="chip-icon" style="width:40px;height:40px"><?= icon($f['icon'], 'sm') ?></span><div><strong><?= e($f['label']) ?></strong><div class="xs subtle"><?= e($f['desc']) ?></div><code class="xs"><?= e($f['path']) ?></code></div></div>
      <?php endforeach; ?>
    </div>
    <?php if ($demos): ?>
      <h3 class="mt-3 mb-1">Demo workspaces</h3>
      <div class="flex flex-wrap">
        <?php foreach ($demos as $d): ?>
          <div class="pill" style="padding:6px 6px 6px 14px;gap:10px">
            <a href="<?= e(url('/admin/organizations/' . $d['id'])) ?>"><?= e($d['name']) ?></a>
            <form method="post" action="<?= e(url('/admin/organizations/' . $d['id'] . '/impersonate')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn-xs btn-primary"><?= icon('log-in', 'sm') ?> Sign in as</button></form>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="grid grid-sidebar mb-2">
  <div class="card">
    <div class="card-head"><h2>Leads captured platform-wide</h2><span class="subtle small">Last 30 days</span></div>
    <div class="card-body"><div class="chart-box"><canvas data-chart='<?= json_attr(['type' => 'line', 'labels' => array_map(fn ($d) => date('M j', strtotime($d)), array_keys($days)), 'datasets' => [['label' => 'Leads', 'data' => array_values($days)]]]) ?>'></canvas></div></div>
  </div>
  <div class="card">
    <div class="card-head"><h2>Organizations by status</h2></div>
    <div class="card-body"><div class="chart-box sm"><canvas data-chart='<?= json_attr(['type' => 'doughnut', 'labels' => array_map('ucfirst', array_keys($byStatus)), 'datasets' => [['data' => array_values($byStatus), 'colors' => array_values($statusColors)]]]) ?>'></canvas></div></div>
  </div>
</div>

<div class="grid grid-3 mb-2">
  <div class="card">
    <div class="card-head"><h2>New organizations</h2><span class="subtle small">6 months</span></div>
    <div class="card-body"><div class="chart-box sm"><canvas data-chart='<?= json_attr(['type' => 'bar', 'labels' => array_map(fn ($m) => date('M', strtotime($m . '-01')), array_keys($months)), 'datasets' => [['label' => 'Organizations', 'data' => array_values($months)]]]) ?>'></canvas></div></div>
  </div>
  <div class="card">
    <div class="card-head"><h2>Organizations by plan</h2></div>
    <div class="card-body">
      <?php if (!$byPlan): ?><p class="subtle">No organizations yet.</p><?php endif; ?>
      <ul class="list">
        <?php $total = max(1, $kpi['orgs']); foreach ($byPlan as $p): ?>
          <li style="display:block"><div class="flex between small"><strong><?= e($p['name']) ?></strong><span><?= (int) $p['c'] ?></span></div><div class="progress mt-1"><span style="width:<?= round($p['c'] / $total * 100) ?>%"></span></div></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2>Meta integration (24h)</h2><a class="small" href="<?= e(url('/admin/integration-health')) ?>">Details</a></div>
    <div class="card-body">
      <ul class="list small">
        <li><span class="status-dot ok"></span> Webhook events processed <strong style="margin-left:auto"><?= (int) $webhooks['processed'] ?></strong></li>
        <li><span class="status-dot warn"></span> Pending / processing <strong style="margin-left:auto"><?= (int) $webhooks['pending'] + (int) $webhooks['processing'] ?></strong></li>
        <li><span class="status-dot off"></span> Duplicates / ignored <strong style="margin-left:auto"><?= (int) $webhooks['duplicate'] + (int) $webhooks['ignored'] ?></strong></li>
        <li><span class="status-dot err"></span> Failed <strong style="margin-left:auto"><?= (int) $webhooks['failed'] ?></strong></li>
        <li><?= icon('facebook', 'sm platform-fb') ?> Connected Meta accounts <strong style="margin-left:auto"><?= (int) $metaAccounts['ok'] ?><?= (int) $metaAccounts['bad'] ? ' <span class="text-danger">(' . (int) $metaAccounts['bad'] . ' need attention)</span>' : '' ?></strong></li>
      </ul>
    </div>
  </div>
</div>

<div class="grid grid-sidebar">
  <div class="card">
    <div class="card-head"><h2>Recently created organizations</h2><a class="small" href="<?= e(url('/admin/organizations')) ?>">View all</a></div>
    <div class="table-wrap">
      <table class="table">
        <thead><tr><th>Organization</th><th>Plan</th><th>Status</th><th class="right">Users</th><th class="right">Leads</th><th>Created</th></tr></thead>
        <tbody>
          <?php foreach ($recent as $o): ?>
            <tr>
              <td><div class="cell-main"><span class="avatar sm"><?= e(initials($o['name'])) ?></span><div><a href="<?= e(url('/admin/organizations/' . $o['id'])) ?>"><?= e($o['name']) ?></a><div class="sub"><?= e($o['template_name'] ?? 'Generic CRM') ?></div></div></div></td>
              <td><?= e($o['plan_name'] ?? '—') ?></td>
              <td><?= badge(ucfirst($o['status']), $statusColors[$o['status']] ?? '#64748b') ?></td>
              <td class="right"><?= (int) $o['users_count'] ?></td>
              <td class="right"><?= number_format((int) $o['leads_count']) ?></td>
              <td class="nowrap subtle"><?= e(fmt_date($o['created_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
          <?php if (!$recent): ?><tr><td colspan="6"><div class="empty"><?= icon('building') ?><h3>No organizations yet</h3><p>Create the first client workspace to get started.</p></div></td></tr><?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2>Most active (30 days)</h2></div>
    <div class="card-body">
      <?php if (!$topOrgs): ?><p class="subtle small">No leads captured in the last 30 days.</p><?php endif; ?>
      <ul class="list">
        <?php foreach ($topOrgs as $t): ?>
          <li><span class="avatar sm"><?= e(initials($t['name'])) ?></span><a href="<?= e(url('/admin/organizations/' . $t['id'])) ?>"><?= e($t['name']) ?></a><strong style="margin-left:auto"><?= number_format((int) $t['c']) ?></strong></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
</div>
