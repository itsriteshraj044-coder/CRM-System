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

<div class="grid grid-4 mb-2">
  <div class="card stat"><div class="stat-icon"><?= icon('building') ?></div><div><div class="stat-label">Organizations</div><div class="stat-value"><?= number_format($kpi['orgs']) ?></div><div class="stat-delta subtle"><?= (int) $byStatus['active'] ?> active · <?= (int) $byStatus['trial'] ?> trial</div></div></div>
  <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,#10b981 12%,transparent);color:#10b981"><?= icon('dollar-sign') ?></div><div><div class="stat-label">Est. MRR</div><div class="stat-value"><?= e(money($kpi['mrr'], 'USD')) ?></div><div class="stat-delta subtle"><?= (int) $kpi['open_invoices'] ?> open invoice(s)</div></div></div>
  <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,#0ea5e9 12%,transparent);color:#0ea5e9"><?= icon('users') ?></div><div><div class="stat-label">Users</div><div class="stat-value"><?= number_format($kpi['users']) ?></div><div class="stat-delta subtle">across all workspaces</div></div></div>
  <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,#f59e0b 12%,transparent);color:#f59e0b"><?= icon('users-round') ?></div><div><div class="stat-label">Leads (30 days)</div><div class="stat-value"><?= number_format($kpi['leads_30d']) ?></div><div class="stat-delta subtle"><?= number_format($kpi['leads_today']) ?> today</div></div></div>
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
