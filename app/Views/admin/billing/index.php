<?php
$subColors = ['trialing' => '#6366f1', 'active' => '#10b981', 'past_due' => '#f59e0b', 'expired' => '#ef4444', 'cancelled' => '#64748b'];
$invColors = ['paid' => '#10b981', 'open' => '#f59e0b', 'void' => '#64748b', 'draft' => '#64748b'];
?>
<div class="page-head">
  <div><h1>Subscriptions & invoices</h1><p>Track renewals, issue invoices and record offline payments.</p></div>
  <div class="page-actions"><button class="btn btn-primary" data-modal-open="invoice-modal"><?= icon('file-plus', 'sm') ?> New invoice</button></div>
</div>
<div class="grid grid-3 mb-2">
  <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,#10b981 12%,transparent);color:#10b981"><?= icon('badge-dollar-sign') ?></div><div><div class="stat-label">Collected (30 days)</div><div class="stat-value"><?= e(money($totals['paid_30d'], 'USD')) ?></div></div></div>
  <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,#f59e0b 12%,transparent);color:#f59e0b"><?= icon('clock') ?></div><div><div class="stat-label">Outstanding</div><div class="stat-value"><?= e(money($totals['outstanding'], 'USD')) ?></div></div></div>
  <div class="card stat"><div class="stat-icon"><?= icon('receipt') ?></div><div><div class="stat-label">Collected (all time)</div><div class="stat-value"><?= e(money($totals['paid'], 'USD')) ?></div></div></div>
</div>
<div class="tabs"><button class="active" data-tab="subs">Subscriptions</button><button data-tab="invoices">Invoices</button></div>
<div class="tab-panel active" id="subs">
  <div class="card">
    <form class="filters" method="get"><select name="sub_status" data-autosubmit><option value="">All statuses</option>
      <?php foreach ($subColors as $s => $c): ?><option value="<?= $s ?>" <?= selected($s, $filters['sub_status'] ?? '') ?>><?= ucfirst(str_replace('_', ' ', $s)) ?></option><?php endforeach; ?></select></form>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Organization</th><th>Plan</th><th>Cycle</th><th class="right">Amount</th><th>Status</th><th>Period ends</th></tr></thead>
      <tbody>
      <?php foreach ($subs as $s): $soon = $s['current_period_end'] && strtotime($s['current_period_end'] . ' UTC') < time() + 7 * 86400; ?>
        <tr><td><a href="<?= e(url('/admin/organizations/' . $s['organization_id'] . '#billing')) ?>"><?= e($s['org_name']) ?></a></td><td><?= e($s['plan_name'] ?? '—') ?></td>
          <td><?= e(ucfirst($s['billing_cycle'])) ?></td><td class="right"><?= e(money($s['amount'], $s['currency'])) ?></td>
          <td><?= badge(ucfirst(str_replace('_', ' ', $s['status'])), $subColors[$s['status']] ?? '#64748b') ?></td>
          <td class="<?= $soon ? 'text-warning' : '' ?> small"><?= e(fmt_date($s['current_period_end'])) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$subs): ?><tr><td colspan="6" class="center subtle">No subscriptions.</td></tr><?php endif; ?>
      </tbody></table></div>
  </div>
</div>
<div class="tab-panel" id="invoices">
  <div class="card">
    <form class="filters" method="get">
      <select name="org" data-autosubmit><option value="">All organizations</option><?php foreach ($orgs as $o): ?><option value="<?= (int) $o['id'] ?>" <?= selected($o['id'], $filters['org'] ?? '') ?>><?= e($o['name']) ?></option><?php endforeach; ?></select>
      <select name="status" data-autosubmit><option value="">All statuses</option><?php foreach ($invColors as $s => $c): ?><option value="<?= $s ?>" <?= selected($s, $filters['status'] ?? '') ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select>
      <input type="hidden" name="tab" value="invoices">
    </form>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Number</th><th>Organization</th><th>Description</th><th class="right">Total</th><th>Status</th><th>Due</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($p['data'] as $i): ?>
        <tr><td><a href="<?= e(url('/admin/billing/invoices/' . $i['id'])) ?>"><?= e($i['number']) ?></a></td><td><?= e($i['org_name']) ?></td><td class="small"><?= e($i['description']) ?></td>
          <td class="right"><?= e(money($i['total'], $i['currency'])) ?></td><td><?= badge(ucfirst($i['status']), $invColors[$i['status']]) ?></td>
          <td class="small"><?= e(fmt_date($i['due_at'])) ?></td><td class="actions"><a class="btn btn-xs" href="<?= e(url('/admin/billing/invoices/' . $i['id'])) ?>">Open</a></td></tr>
      <?php endforeach; ?>
      <?php if (!$p['data']): ?><tr><td colspan="7"><div class="empty"><?= icon('receipt') ?><h3>No invoices</h3></div></td></tr><?php endif; ?>
      </tbody></table></div>
    <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
  </div>
</div>
<div class="modal-backdrop" id="invoice-modal"><form method="post" action="<?= e(url('/admin/billing/invoices')) ?>" class="modal">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>New invoice</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <div class="field"><label class="req">Organization</label><select name="organization_id" required><?php foreach ($orgs as $o): ?><option value="<?= (int) $o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?></select></div>
    <div class="form-grid">
      <div class="field"><label>Amount (before tax)</label><input type="number" step="0.01" min="0" name="amount" placeholder="Blank = subscription price"></div>
      <div class="field"><label>Due in (days)</label><input type="number" min="0" name="due_days" value="7"></div>
    </div>
    <div class="field"><label>Description</label><input name="description" placeholder="Defaults to plan & billing cycle"></div>
    <p class="small subtle">Tax: <?= e((string) \App\Core\Settings::platform('billing.tax_percent', 0)) ?>% (Platform Settings → General).</p>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Create invoice</button></div>
</form></div>
<?php if (($GLOBALS['request']->query['tab'] ?? '') === 'invoices' || !empty($filters['status']) || !empty($filters['org'])): \App\Core\View::push('scripts'); ?>
<script>document.addEventListener('DOMContentLoaded',function(){var t=document.querySelector('[data-tab="invoices"]');if(t)t.click();});</script>
<?php \App\Core\View::endPush(); endif; ?>
