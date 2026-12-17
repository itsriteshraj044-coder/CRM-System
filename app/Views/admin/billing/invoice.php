<?php
$invColors = ['paid' => '#10b981', 'open' => '#f59e0b', 'void' => '#64748b', 'draft' => '#64748b'];
$isAdmin = $isAdmin ?? false;
$back = $isAdmin ? '/admin/billing' : '/billing';
?>
<div class="breadcrumb no-print"><a href="<?= e(url($back)) ?>">Billing</a> / <?= e($inv['number']) ?></div>
<div class="page-head">
  <div><h1>Invoice <?= e($inv['number']) ?> <?= badge(ucfirst($inv['status']), $invColors[$inv['status']] ?? '#64748b') ?></h1></div>
  <div class="page-actions">
    <button class="btn" onclick="window.print()"><?= icon('printer', 'sm') ?> Print / PDF</button>
    <?php if ($isAdmin && $inv['status'] === 'open'): ?>
      <button class="btn btn-success" data-modal-open="paid-modal"><?= icon('check', 'sm') ?> Record payment</button>
      <form method="post" action="<?= e(url('/admin/billing/invoices/' . $inv['id'] . '/void')) ?>" class="inline-form" data-confirm="Void this invoice?"><?= csrf_field() ?><button class="btn" type="submit">Void</button></form>
    <?php endif; ?>
  </div>
</div>
<div class="card" style="max-width:820px">
  <div class="card-body" style="padding:36px">
    <div class="flex between" style="align-items:flex-start">
      <div><div class="brand-mark" style="width:42px;height:42px;font-size:16px"><?= e(initials(platform_name())) ?></div><h2 class="mt-1"><?= e(platform_name()) ?></h2></div>
      <div class="right"><div class="xs subtle">INVOICE</div><div style="font-size:20px;font-weight:700"><?= e($inv['number']) ?></div>
        <div class="small muted">Issued <?= e(fmt_date($inv['created_at'])) ?></div><div class="small muted">Due <?= e(fmt_date($inv['due_at'])) ?></div></div>
    </div>
    <hr>
    <div class="grid grid-2">
      <div><div class="xs subtle">BILLED TO</div><strong><?= e($inv['org_name']) ?></strong><div class="small muted"><?= e($inv['org_email']) ?><br><?= e($inv['org_address']) ?> <?= e($inv['org_country']) ?></div></div>
      <div class="right"><div class="xs subtle">SERVICE PERIOD</div><div class="small"><?= e(fmt_date($inv['period_start'])) ?> – <?= e(fmt_date($inv['period_end'])) ?></div></div>
    </div>
    <table class="table mt-3">
      <thead><tr><th>Description</th><th class="right">Amount</th></tr></thead>
      <tbody>
        <tr><td><?= e($inv['description']) ?></td><td class="right"><?= e(money($inv['amount'], $inv['currency'])) ?></td></tr>
        <tr><td class="right muted">Tax</td><td class="right"><?= e(money($inv['tax'], $inv['currency'])) ?></td></tr>
        <tr><td class="right"><strong>Total</strong></td><td class="right"><strong style="font-size:18px"><?= e(money($inv['total'], $inv['currency'])) ?> <?= e($inv['currency']) ?></strong></td></tr>
      </tbody>
    </table>
    <?php if ($inv['status'] === 'paid'): ?>
      <div class="alert alert-success mt-2"><?= icon('check-circle-2') ?><div>Paid on <?= e(fmt_date($inv['paid_at'])) ?> via <?= e($inv['payment_method']) ?><?= $inv['payment_reference'] ? ' (ref ' . e($inv['payment_reference']) . ')' : '' ?>.</div></div>
    <?php endif; ?>
  </div>
</div>
<?php if ($isAdmin): ?>
<div class="modal-backdrop" id="paid-modal"><form method="post" action="<?= e(url('/admin/billing/invoices/' . $inv['id'] . '/paid')) ?>" class="modal sm">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>Record payment</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <div class="field"><label class="req">Payment method</label><select name="payment_method"><?php foreach (['Bank transfer', 'Card', 'UPI', 'PayPal', 'Stripe', 'Razorpay', 'Cash', 'Cheque', 'Other'] as $m): ?><option><?= $m ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Reference / transaction ID</label><input name="payment_reference"></div>
    <p class="small subtle">The subscription will be extended by one billing cycle and the organization re-activated.</p>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-success" type="submit">Mark as paid</button></div>
</form></div>
<?php endif; ?>
<style>@media print{.no-print,.breadcrumb,.page-actions{display:none!important}.card{border:0;box-shadow:none}}</style>
