<?php
use App\Services\Billing\PlanLimits;
$statusColors = ['trial' => '#6366f1', 'active' => '#10b981', 'suspended' => '#f59e0b', 'cancelled' => '#ef4444'];
$oid = (int) $org['id'];
$base = '/admin/organizations/' . $oid;
?>
<div class="breadcrumb"><a href="<?= e(url('/admin/organizations')) ?>">Organizations</a> / <?= e($org['name']) ?></div>
<div class="page-head">
  <div class="profile-head">
    <?php if ($org['logo_path']): ?><img src="<?= e(url('media/' . $org['logo_path'])) ?>" alt="" style="height:52px;max-width:140px;object-fit:contain">
    <?php else: ?><span class="avatar lg" style="<?= $org['primary_color'] ? 'background:' . e($org['primary_color']) . ';color:#fff' : '' ?>"><?= e(initials($org['name'])) ?></span><?php endif; ?>
    <div>
      <h1><?= e($org['name']) ?> <?= badge(ucfirst($org['status']), $statusColors[$org['status']] ?? '#64748b') ?></h1>
      <p><?= e($org['template_name'] ?? 'Generic CRM') ?> · <?= e($org['plan_name'] ?? 'No plan') ?> · <?= e($org['slug']) ?> · created <?= e(fmt_date($org['created_at'])) ?></p>
      <?php if ($org['status'] === 'suspended' && $org['suspended_reason']): ?><p class="text-warning small"><?= icon('alert-triangle', 'sm') ?> <?= e($org['suspended_reason']) ?></p><?php endif; ?>
    </div>
  </div>
  <div class="page-actions">
    <form method="post" action="<?= e(url($base . '/impersonate')) ?>" class="inline-form" data-confirm="Open this organization's CRM as its owner? The session is recorded in the audit log." data-confirm-style="primary"><?= csrf_field() ?><button class="btn" type="submit"><?= icon('log-in', 'sm') ?> Open CRM as owner</button></form>
    <a class="btn" href="<?= e(url($base . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a>
    <div class="dropdown">
      <button class="btn" data-dropdown><?= icon('more-horizontal', 'sm') ?></button>
      <div class="dropdown-menu">
        <?php if ($org['status'] !== 'active'): ?>
          <form method="post" action="<?= e(url($base . '/status')) ?>"><?= csrf_field() ?><input type="hidden" name="status" value="active"><button><?= icon('play', 'sm') ?> Activate</button></form>
        <?php endif; ?>
        <?php if ($org['status'] !== 'suspended'): ?><button data-modal-open="suspend-modal"><?= icon('pause', 'sm') ?> Suspend</button><?php endif; ?>
        <form method="post" action="<?= e(url($base . '/reset-admin-password')) ?>" data-confirm="Generate a new temporary password for the owner and sign them out everywhere?"><?= csrf_field() ?><button><?= icon('key-round', 'sm') ?> Reset owner password</button></form>
        <div class="sep"></div>
        <button data-modal-open="delete-modal" style="color:var(--danger)"><?= icon('trash-2', 'sm') ?> Delete organization</button>
      </div>
    </div>
  </div>
</div>

<div class="tabs">
  <button class="active" data-tab="overview">Overview</button>
  <button data-tab="users">Users (<?= count($users) ?>)</button>
  <button data-tab="modules">Modules</button>
  <button data-tab="limits">Limits</button>
  <button data-tab="billing">Subscription</button>
  <button data-tab="branding">Branding</button>
  <button data-tab="customize">Customize CRM</button>
  <button data-tab="activity">Activity</button>
</div>

<div class="tab-panel active" id="overview">
  <div class="grid grid-4 mb-2">
    <div class="card stat"><div class="stat-icon"><?= icon('users-round') ?></div><div><div class="stat-label">Leads</div><div class="stat-value"><?= number_format($stats['leads']) ?></div><div class="stat-delta subtle"><?= number_format($stats['leads_30d']) ?> in 30 days</div></div></div>
    <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,#10b981 12%,transparent);color:#10b981"><?= icon('trending-up') ?></div><div><div class="stat-label">Conversion</div><div class="stat-value"><?= $stats['conversion'] ?>%</div><div class="stat-delta subtle"><?= number_format($stats['converted']) ?> converted</div></div></div>
    <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,#f59e0b 12%,transparent);color:#f59e0b"><?= icon('handshake') ?></div><div><div class="stat-label">Open pipeline</div><div class="stat-value"><?= e(money($stats['deals_open'], $org['currency'])) ?></div></div></div>
    <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,#1877f2 12%,transparent);color:#1877f2"><?= icon('facebook') ?></div><div><div class="stat-label">Meta leads</div><div class="stat-value"><?= number_format($stats['meta_leads']) ?></div><div class="stat-delta subtle"><?= $stats['meta_pages'] ?> page(s) connected</div></div></div>
  </div>
  <div class="grid grid-sidebar">
    <div class="card"><div class="card-head"><h2>Leads (30 days)</h2></div><div class="card-body"><div class="chart-box"><canvas data-chart='<?= json_attr(['type' => 'bar', 'labels' => array_map(fn ($d) => date('M j', strtotime($d)), array_keys($days)), 'datasets' => [['label' => 'Leads', 'data' => array_values($days)]]]) ?>'></canvas></div></div></div>
    <div class="card"><div class="card-head"><h2>Leads by source</h2></div><div class="card-body">
      <?php if ($bySource): ?><div class="chart-box sm"><canvas data-chart='<?= json_attr(['type' => 'doughnut', 'labels' => array_column($bySource, 'name'), 'datasets' => [['data' => array_map('intval', array_column($bySource, 'c')), 'colors' => array_column($bySource, 'color')]]]) ?>'></canvas></div>
      <?php else: ?><div class="empty small">No leads yet</div><?php endif; ?>
    </div></div>
  </div>
  <div class="grid grid-2 mt-2">
    <div class="card"><div class="card-head"><h2>Plan usage</h2></div><div class="card-body">
      <?php foreach ($usage as $k => $u): $pct = $u['limit'] ? min(100, round($u['used'] / max(1, $u['limit']) * 100)) : 0; ?>
        <div class="mb-2"><div class="flex between small"><span><?= e(ucfirst(PlanLimits::LABELS[$k])) ?></span><strong><?= number_format($u['used']) ?> / <?= $u['limit'] === null ? '∞' : number_format($u['limit']) ?></strong></div>
          <div class="progress mt-1 <?= $pct >= 100 ? 'danger' : ($pct >= 80 ? 'warn' : '') ?>"><span style="width:<?= $u['limit'] === null ? 4 : $pct ?>%"></span></div></div>
      <?php endforeach; ?>
    </div></div>
    <div class="card"><div class="card-head"><h2>Profile</h2><a class="small" href="<?= e(url($base . '/edit')) ?>">Edit</a></div><div class="card-body">
      <dl class="kv">
        <dt>Owner</dt><dd><?= $owner ? e($owner['name']) . ' <span class="subtle">' . e($owner['email']) . '</span>' : '—' ?></dd>
        <dt>Email</dt><dd><?= e($org['email'] ?: '—') ?></dd>
        <dt>Phone</dt><dd><?= e($org['phone'] ?: '—') ?></dd>
        <dt>Country</dt><dd><?= e($org['country'] ?: '—') ?></dd>
        <dt>Timezone</dt><dd><?= e($org['timezone']) ?></dd>
        <dt>Currency</dt><dd><?= e($org['currency']) ?></dd>
        <dt>Trial ends</dt><dd><?= e(fmt_date($org['trial_ends_at'])) ?></dd>
        <dt>Branded login</dt><dd><a href="<?= e(url('/o/' . $org['slug'] . '/login')) ?>" target="_blank" rel="noopener"><?= e(url('/o/' . $org['slug'] . '/login')) ?></a></dd>
      </dl>
    </div></div>
  </div>
</div>

<div class="tab-panel" id="users">
  <div class="card"><div class="table-wrap"><table class="table">
    <thead><tr><th>Name</th><th>Role</th><th>Status</th><th>Last login</th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): ?>
      <tr><td><div class="cell-main"><span class="avatar sm"><?= e(initials($u['name'])) ?></span><div><strong><?= e($u['name']) ?></strong> <?= $u['is_owner'] ? '<span class="pill">Owner</span>' : '' ?><div class="sub"><?= e($u['email']) ?></div></div></div></td>
        <td><?= e($u['role_name'] ?? '—') ?></td><td><?= badge(ucfirst($u['status']), $u['status'] === 'active' ? '#10b981' : '#64748b') ?></td><td class="small subtle"><?= e(fmt_datetime($u['last_login_at'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div></div>
</div>

<div class="tab-panel" id="modules">
  <form method="post" action="<?= e(url($base . '/modules')) ?>" class="card">
    <?= csrf_field() ?>
    <div class="card-head"><h2>Feature modules</h2><span class="subtle small">“Plan default” follows the plan; “Custom” overrides it for this organization only</span></div>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Module</th><th>Plan includes</th><th>Setting</th><th>Enabled</th></tr></thead>
      <tbody>
      <?php
      $planMods = [];
      if ($org['plan_id']) { $pm = \App\Core\DB::value('SELECT modules FROM plans WHERE id = ?', [$org['plan_id']]); $planMods = $pm ? (json_decode($pm, true) ?: []) : []; }
      foreach ($features as $key => [$label, $desc, $core]):
          $hasOverride = array_key_exists($key, $overrides);
          $isOn = in_array($key, $enabled, true);
      ?>
        <tr>
          <td><strong><?= e($label) ?></strong><div class="xs subtle"><?= e($desc) ?></div></td>
          <td><?= $core ? '<span class="pill">Core</span>' : (!$org['plan_id'] || in_array($key, $planMods, true) ? icon('check', 'sm text-success') : icon('x', 'sm subtle')) ?></td>
          <td><?php if (!$core): ?><select name="mode[<?= e($key) ?>]" style="width:auto;height:32px"><option value="plan">Plan default</option><option value="custom" <?= $hasOverride ? 'selected' : '' ?>>Custom</option></select><?php endif; ?></td>
          <td><?php if ($core): ?><span class="subtle small">Always on</span><?php else: ?><label class="switch"><input type="checkbox" name="modules[<?= e($key) ?>]" value="1" <?= checked($isOn) ?>><span class="track"></span></label><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Save modules</button></div>
  </form>
</div>

<div class="tab-panel" id="limits">
  <form method="post" action="<?= e(url($base . '/limits')) ?>" class="card" style="max-width:760px">
    <?= csrf_field() ?>
    <div class="card-head"><h2>Limit overrides</h2><span class="subtle small">Blank = use plan limit · -1 = unlimited</span></div>
    <div class="card-body">
      <div class="form-grid">
      <?php foreach (PlanLimits::LABELS as $k => $label): ?>
        <div class="field"><label>Max <?= e($label) ?></label>
          <input type="number" name="limits[<?= e($k) ?>]" value="<?= e($limitOverrides[$k] ?? '') ?>" placeholder="Plan: <?= $usage[$k]['limit'] === null && ($limitOverrides[$k] ?? null) === null ? 'unlimited' : 'default' ?>" step="1" min="-1">
          <div class="field-help">Currently using <?= number_format($usage[$k]['used']) ?></div><?= error_for("limits.$k") ?></div>
      <?php endforeach; ?>
      </div>
    </div>
    <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Save limits</button></div>
  </form>
</div>

<div class="tab-panel" id="billing">
  <div class="grid grid-sidebar">
    <div class="card"><div class="card-head"><h2>Invoices</h2><a class="small" href="<?= e(url('/admin/billing?org=' . $oid)) ?>">Billing centre</a></div>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Number</th><th>Total</th><th>Status</th><th>Due</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($invoices as $inv): ?>
          <tr><td><?= e($inv['number']) ?></td><td><?= e(money($inv['total'], $inv['currency'])) ?></td>
            <td><?= badge(ucfirst($inv['status']), ['paid' => '#10b981', 'open' => '#f59e0b', 'void' => '#64748b', 'draft' => '#64748b'][$inv['status']]) ?></td>
            <td class="small"><?= e(fmt_date($inv['due_at'])) ?></td><td class="actions"><a class="btn btn-xs" href="<?= e(url('/admin/billing/invoices/' . $inv['id'])) ?>">View</a></td></tr>
        <?php endforeach; ?>
        <?php if (!$invoices): ?><tr><td colspan="5" class="subtle center">No invoices yet.</td></tr><?php endif; ?>
        </tbody></table></div>
      <div class="card-foot">
        <form method="post" action="<?= e(url('/admin/billing/invoices')) ?>" class="flex flex-wrap">
          <?= csrf_field() ?><input type="hidden" name="organization_id" value="<?= $oid ?>">
          <input name="description" placeholder="Description (optional)" style="flex:1;min-width:160px">
          <input type="number" step="0.01" name="amount" placeholder="Amount (blank = plan price)" style="width:200px">
          <button class="btn btn-sm" type="submit"><?= icon('file-plus', 'sm') ?> Create invoice</button>
        </form>
      </div>
    </div>
    <form method="post" action="<?= e(url($base . '/subscription')) ?>" class="card">
      <?= csrf_field() ?>
      <div class="card-head"><h2>Subscription</h2></div>
      <div class="card-body">
        <?php if ($subscription): ?><p class="small muted">Current: <strong><?= e($subscription['plan_name'] ?? '—') ?></strong> · <?= e($subscription['billing_cycle']) ?> · <?= e($subscription['status']) ?> · renews <?= e(fmt_date($subscription['current_period_end'])) ?></p><?php endif; ?>
        <div class="field"><label>Plan</label><select name="plan_id"><?php foreach ($plans as $pl): ?><option value="<?= (int) $pl['id'] ?>" <?= selected($pl['id'], $org['plan_id']) ?>><?= e($pl['name']) ?> (<?= e(money($pl['price_monthly'], $pl['currency'])) ?>/mo)</option><?php endforeach; ?></select></div>
        <div class="field"><label>Billing cycle</label><select name="billing_cycle"><option value="monthly">Monthly</option><option value="yearly" <?= selected('yearly', $subscription['billing_cycle'] ?? '') ?>>Yearly</option></select></div>
        <div class="field"><label>Status</label><select name="status"><?php foreach (['trialing', 'active', 'past_due', 'expired', 'cancelled'] as $st): ?><option value="<?= $st ?>" <?= selected($st, $subscription['status'] ?? 'active') ?>><?= ucfirst(str_replace('_', ' ', $st)) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Current period ends</label><input type="date" name="current_period_end" value="<?= e($subscription ? substr((string) $subscription['current_period_end'], 0, 10) : '') ?>"></div>
        <div class="field"><label>Custom price</label><input type="number" step="0.01" name="amount" placeholder="Blank = plan price"></div>
      </div>
      <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Update subscription</button></div>
    </form>
  </div>
</div>

<div class="tab-panel" id="branding">
  <form method="post" action="<?= e(url($base . '/branding')) ?>" enctype="multipart/form-data" class="card" style="max-width:760px">
    <?= csrf_field() ?>
    <div class="card-head"><h2>White-label branding</h2><span class="subtle small">Applies to this organization's CRM & branded login page</span></div>
    <div class="card-body">
      <div class="form-grid">
        <div class="field"><label>CRM display name</label><input name="custom_crm_name" value="<?= e($org['custom_crm_name']) ?>" placeholder="<?= e($org['name']) ?>"></div>
        <div class="field"><label>Primary colour</label><div class="flex"><input type="color" name="primary_color" value="<?= e($org['primary_color'] ?: '#4f46e5') ?>"><span class="small subtle">Leave unchanged to keep the platform colour</span></div><?= error_for('primary_color') ?></div>
        <div class="field"><label>Logo</label><input type="file" name="logo" accept=".png,.jpg,.jpeg,.webp">
          <?php if ($org['logo_path']): ?><div class="flex mt-1"><img src="<?= e(url('media/' . $org['logo_path'])) ?>" alt="" style="height:32px;background:#0f1222;padding:4px;border-radius:6px"><label class="check small" style="margin:0"><input type="checkbox" name="remove_logo" value="1"> Remove</label></div><?php endif; ?></div>
        <div class="field"><label>Favicon</label><input type="file" name="favicon" accept=".png,.ico,.jpg,.jpeg,.webp">
          <?php if ($org['favicon_path']): ?><div class="flex mt-1"><img src="<?= e(url('media/' . $org['favicon_path'])) ?>" alt="" style="height:24px"><label class="check small" style="margin:0"><input type="checkbox" name="remove_favicon" value="1"> Remove</label></div><?php endif; ?></div>
      </div>
    </div>
    <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Save branding</button></div>
  </form>
</div>

<div class="tab-panel" id="customize">
  <div class="grid grid-2">
    <form method="post" action="<?= e(url($base . '/menu')) ?>" class="card">
      <?= csrf_field() ?>
      <div class="card-head"><h2>Sidebar menu</h2><span class="subtle small">Show/hide, rename & reorder</span></div>
      <div class="table-wrap"><table class="table table-compact">
        <thead><tr><th>Show</th><th>Item</th><th>Custom label</th><th style="width:80px">Order</th></tr></thead>
        <tbody>
        <?php
        $orderIdx = array_flip($menuOrder);
        $i = 0;
        foreach ($navItems as $key => $item): $i++; $locked = in_array($key, ['dashboard', 'settings'], true); ?>
          <tr>
            <td><label class="switch"><input type="checkbox" name="visible[<?= e($key) ?>]" value="1" <?= checked($locked || !in_array($key, $menuHidden, true)) ?> <?= $locked ? 'disabled' : '' ?>><span class="track"></span></label></td>
            <td class="small"><?= icon($item[1], 'sm') ?> <?= e($item[0]) ?></td>
            <td><input name="labels[<?= e($key) ?>]" value="<?= e($menuLabels[$key] ?? '') ?>" placeholder="<?= e($item[0]) ?>" style="height:32px"></td>
            <td><input type="number" name="order[<?= e($key) ?>]" value="<?= isset($orderIdx[$key]) ? $orderIdx[$key] + 1 : $i ?>" style="height:32px"></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Save menu</button></div>
    </form>
    <div class="stack">
      <form method="post" action="<?= e(url($base . '/widgets')) ?>" class="card">
        <?= csrf_field() ?>
        <div class="card-head"><h2>Dashboard widgets</h2></div>
        <div class="card-body">
          <?php foreach ($widgets as $k => $label): ?>
            <label class="check"><input type="checkbox" name="widgets[<?= e($k) ?>]" value="1" <?= checked(in_array($k, $activeWidgets, true)) ?>> <?= e(is_array($label) ? $label[0] : $label) ?></label>
          <?php endforeach; ?>
        </div>
        <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Save widgets</button></div>
      </form>
      <form method="post" action="<?= e(url($base . '/template')) ?>" class="card" data-confirm="Apply this template? It adds missing statuses, sources, pipelines, custom fields, products and workflows. Existing data is not removed." data-confirm-style="primary">
        <?= csrf_field() ?>
        <div class="card-head"><h2>Industry template</h2></div>
        <div class="card-body">
          <p class="small muted">Current: <strong><?= e($org['template_name'] ?? 'Generic') ?></strong>. Applying is additive and safe to repeat.</p>
          <select name="template_id"><?php foreach ($templates as $t): ?><option value="<?= (int) $t['id'] ?>" <?= selected($t['id'], $org['industry_template_id']) ?>><?= e($t['name']) ?></option><?php endforeach; ?></select>
        </div>
        <div class="card-foot form-actions"><button class="btn btn-primary" type="submit">Apply template</button></div>
      </form>
      <div class="card"><div class="card-body small muted"><?= icon('info', 'sm') ?> Custom fields, pipelines, statuses, roles and automation for this client can be configured from inside their CRM using <strong>Open CRM as owner</strong> (Settings, Pipelines, Automation).</div></div>
    </div>
  </div>
</div>

<div class="tab-panel" id="activity">
  <div class="card"><div class="table-wrap"><table class="table">
    <thead><tr><th>When</th><th>Actor</th><th>Action</th><th>Description</th></tr></thead>
    <tbody>
    <?php foreach ($audit as $a): ?>
      <tr><td class="nowrap small subtle"><?= e(fmt_datetime($a['created_at'])) ?></td><td class="small"><?= e($a['actor_name']) ?> <span class="pill"><?= e($a['actor_type']) ?></span></td><td><code><?= e($a['action']) ?></code></td><td class="small"><?= e($a['description']) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$audit): ?><tr><td colspan="4" class="center subtle">No activity yet.</td></tr><?php endif; ?>
    </tbody></table></div>
    <div class="card-foot small"><a href="<?= e(url('/admin/audit-log?org=' . $oid)) ?>">Full audit log →</a></div>
  </div>
</div>

<div class="modal-backdrop" id="suspend-modal"><form method="post" action="<?= e(url($base . '/status')) ?>" class="modal sm">
  <?= csrf_field() ?><input type="hidden" name="status" value="suspended">
  <div class="modal-head"><h3>Suspend organization</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body"><p class="small muted">Users will be blocked from the CRM (they can still view billing). Meta leads continue to be stored.</p>
    <div class="field"><label>Reason (shown to the organization)</label><input name="reason" placeholder="e.g. Payment overdue"></div></div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-danger" type="submit">Suspend</button></div>
</form></div>

<div class="modal-backdrop" id="delete-modal"><form method="post" action="<?= e(url($base . '/delete')) ?>" class="modal sm">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>Delete organization</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body"><p class="small muted">The organization is deactivated immediately: users can no longer sign in and Meta pages are disconnected. Type <code><?= e($org['slug']) ?></code> to confirm.</p>
    <input name="confirm_slug" autocomplete="off" required></div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-danger" type="submit">Delete organization</button></div>
</form></div>
