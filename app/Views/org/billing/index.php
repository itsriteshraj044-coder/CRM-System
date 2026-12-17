<?php
use App\Services\Billing\PlanLimits;
$subColors = ['trialing' => '#6366f1', 'active' => '#10b981', 'past_due' => '#f59e0b', 'expired' => '#ef4444', 'cancelled' => '#64748b'];
$invColors = ['paid' => '#10b981', 'open' => '#f59e0b', 'void' => '#64748b'];
$canRequest = \App\Core\Auth::isOrgAdmin();
?>
<div class="page-head"><div><h1>Billing & plan</h1><p>Your subscription, usage and invoices.</p></div>
  <?php if ($canRequest): ?><div class="page-actions"><button class="btn btn-primary" data-modal-open="plan-modal"><?= icon('sparkles', 'sm') ?> Change plan</button></div><?php endif; ?></div>

<?php if (in_array($org['status'], ['suspended', 'cancelled'], true)): ?>
  <div class="alert alert-error"><?= icon('alert-triangle') ?><div>Your workspace is <strong><?= e($org['status']) ?></strong><?= $org['suspended_reason'] ? ': ' . e($org['suspended_reason']) : '' ?>. Pay any open invoice or contact support to restore access.</div></div>
<?php endif; ?>
<?php if ($pendingRequest): ?><div class="alert alert-info"><?= icon('clock') ?><div>Plan change requested <?= e(time_ago($pendingRequest['created_at'])) ?>: <?= e($pendingRequest['description']) ?></div></div><?php endif; ?>

<div class="grid grid-sidebar mb-2">
  <div class="card"><div class="card-head"><h2>Usage</h2></div><div class="card-body">
    <?php foreach ($usage as $k => $u): $pct = $u['limit'] ? min(100, round($u['used'] / max(1, $u['limit']) * 100)) : 0; ?>
      <div class="mb-2"><div class="flex between small"><span><?= e(ucfirst(PlanLimits::LABELS[$k])) ?></span><strong><?= number_format($u['used']) ?> / <?= $u['limit'] === null ? 'Unlimited' : number_format($u['limit']) ?></strong></div>
        <div class="progress mt-1 <?= $pct >= 100 ? 'danger' : ($pct >= 80 ? 'warn' : '') ?>"><span style="width:<?= $u['limit'] === null ? 3 : $pct ?>%"></span></div></div>
    <?php endforeach; ?>
  </div></div>
  <div class="card"><div class="card-head"><h2>Current plan</h2></div><div class="card-body">
    <?php if ($plan): ?>
      <h2><?= e($plan['name']) ?></h2>
      <div class="plan-price mt-1"><?= e(money($subscription['amount'] ?? $plan['price_monthly'], $subscription['currency'] ?? $plan['currency'])) ?><span class="small subtle" style="font-weight:500"> / <?= e(($subscription['billing_cycle'] ?? 'monthly') === 'yearly' ? 'year' : 'month') ?></span></div>
      <?php if ($subscription): ?>
        <p class="small mt-1"><?= badge(ucfirst(str_replace('_', ' ', $subscription['status'])), $subColors[$subscription['status']] ?? '#64748b') ?></p>
        <dl class="kv small"><dt><?= $subscription['status'] === 'trialing' ? 'Trial ends' : 'Renews' ?></dt><dd><?= e(fmt_date($subscription['trial_ends_at'] ?: $subscription['current_period_end'])) ?></dd></dl>
      <?php endif; ?>
    <?php else: ?><p class="muted">No plan assigned — your workspace is managed directly by the platform team.</p><?php endif; ?>
  </div></div>
</div>

<div class="grid grid-2">
  <div class="card"><div class="card-head"><h2>Invoices</h2></div><div class="table-wrap"><table class="table">
    <thead><tr><th>Number</th><th>Date</th><th class="right">Total</th><th>Status</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($invoices as $i): ?>
      <tr><td><?= e($i['number']) ?></td><td class="small"><?= e(fmt_date($i['created_at'])) ?></td><td class="right"><?= e(money($i['total'], $i['currency'])) ?></td>
        <td><?= badge(ucfirst($i['status']), $invColors[$i['status']] ?? '#64748b') ?></td><td class="actions"><a class="btn btn-xs" href="<?= e(url('/billing/invoices/' . $i['id'])) ?>">View</a></td></tr>
    <?php endforeach; ?>
    <?php if (!$invoices): ?><tr><td colspan="5" class="center subtle">No invoices yet.</td></tr><?php endif; ?>
    </tbody></table></div></div>
  <div class="card"><div class="card-head"><h2>Subscription history</h2></div><div class="table-wrap"><table class="table">
    <thead><tr><th>Plan</th><th>Cycle</th><th>Status</th><th>Period</th></tr></thead>
    <tbody>
    <?php foreach ($history as $h): ?>
      <tr><td><?= e($h['plan_name'] ?? '—') ?></td><td><?= e(ucfirst($h['billing_cycle'])) ?></td><td><?= badge(ucfirst(str_replace('_', ' ', $h['status'])), $subColors[$h['status']] ?? '#64748b') ?></td>
        <td class="small"><?= e(fmt_date($h['current_period_start'])) ?> – <?= e(fmt_date($h['current_period_end'])) ?></td></tr>
    <?php endforeach; ?>
    <?php if (!$history): ?><tr><td colspan="4" class="center subtle">No subscription history.</td></tr><?php endif; ?>
    </tbody></table></div></div>
</div>

<?php if ($canRequest): ?>
<div class="modal-backdrop" id="plan-modal"><form method="post" action="<?= e(url('/billing/request')) ?>" class="modal lg">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>Choose a plan</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <div class="grid grid-3">
      <?php foreach ($plans as $pl): $mods = json_decode((string) $pl['modules'], true) ?: []; $feat = json_decode((string) $pl['features'], true) ?: []; ?>
        <label class="plan-card <?= (int) $pl['id'] === (int) $org['plan_id'] ? 'current' : '' ?>" style="cursor:pointer;display:block">
          <div class="flex between"><strong><?= e($pl['name']) ?></strong><input type="radio" name="plan_id" value="<?= (int) $pl['id'] ?>" <?= checked((int) $pl['id'] === (int) $org['plan_id']) ?>></div>
          <div class="plan-price" style="font-size:24px"><?= e(money($pl['price_monthly'], $pl['currency'])) ?><span class="xs subtle">/mo</span></div>
          <div class="xs subtle"><?= e(money($pl['price_yearly'], $pl['currency'])) ?>/yr</div>
          <ul class="xs" style="padding-left:16px;margin:8px 0 0">
            <li><?= $pl['max_users'] === null ? 'Unlimited' : (int) $pl['max_users'] ?> users</li>
            <li><?= $pl['max_leads'] === null ? 'Unlimited' : number_format((int) $pl['max_leads']) ?> leads</li>
            <li><?= count($mods) ?> modules</li>
            <?php foreach (array_slice($feat, 0, 3) as $f): ?><li><?= e($f) ?></li><?php endforeach; ?>
          </ul>
        </label>
      <?php endforeach; ?>
    </div>
    <div class="form-grid mt-2">
      <div class="field"><label>Billing cycle</label><select name="billing_cycle"><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></div>
      <div class="field"><label>Message (optional)</label><input name="message" placeholder="Anything we should know?"></div>
    </div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Send request</button></div>
</form></div>
<?php endif; ?>
