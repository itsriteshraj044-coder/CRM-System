<?php
/**
 * Client view of a shared quotation / invoice (no login). Rendered inside the document's organization context.
 * @var array $doc @var array $items @var array $billTo @var array $org @var bool $canRespond @var array $payGateways
 */
use App\Core\View;
use App\Services\SalesDocs;

$brandName = $org['custom_crm_name'] ?: $org['name'];
$isQuote = $doc['type'] === 'quote';
echo View::partial('partials/head', [
    'title' => SalesDocs::title($doc), 'brandName' => $org['name'],
    'primary' => $org['primary_color'] ?: (string) \App\Core\Settings::platform('branding.primary_color', '#4f46e5'),
    'favicon' => $org['favicon_path'] ?: null,
]);
?>
<body>
<link rel="stylesheet" href="<?= asset('css/sales-docs.css') ?>">
<main class="sd-public">
  <div class="sd-public-bar">
    <div class="small muted"><?= e(SalesDocs::title($doc)) ?> from <strong><?= e($org['name']) ?></strong></div>
    <div class="sd-public-actions">
      <button type="button" class="btn btn-sm" onclick="window.print()"><?= icon('printer', 'sm') ?> Print</button>
      <a class="btn btn-sm" href="<?= e(url('/q/' . $doc['public_token'] . '/pdf')) ?>" download><?= icon('download', 'sm') ?> Download PDF</a>
    </div>
  </div>
  <?= View::partial('partials/alerts') ?>

  <?php if ($canRespond): ?>
  <section class="card sd-respond">
    <div class="card-body">
      <h2>Ready to go ahead?</h2>
      <p class="muted small">Accept this quotation for <?= e(money($doc['total'], $doc['currency'])) ?><?= $doc['valid_until'] ? ' (valid until ' . e(SalesDocs::date($doc['valid_until'])) . ')' : '' ?>, or let us know if it is not right for you.</p>
      <div class="sd-respond-forms">
        <form method="post" action="<?= e(url('/q/' . $doc['public_token'] . '/respond')) ?>" class="sd-accept" data-no-lock>
          <?= csrf_field() ?><input type="hidden" name="decision" value="accept">
          <label for="acc-name">Your name</label>
          <div class="flex flex-wrap"><input id="acc-name" name="name" maxlength="120" placeholder="Full name" style="flex:1;min-width:180px"><button class="btn btn-lime" type="submit"><?= icon('check', 'sm') ?> Accept quotation</button></div>
        </form>
        <details class="sd-decline">
          <summary>Decline</summary>
          <form method="post" action="<?= e(url('/q/' . $doc['public_token'] . '/respond')) ?>">
            <?= csrf_field() ?><input type="hidden" name="decision" value="decline">
            <label for="dec-note">Reason (optional)</label>
            <textarea id="dec-note" name="note" maxlength="800" rows="3" placeholder="Tell us why, so we can do better"></textarea>
            <div class="mt-1"><button class="btn" type="submit"><?= icon('x', 'sm') ?> Decline quotation</button></div>
          </form>
        </details>
      </div>
    </div>
  </section>
  <?php elseif ($isQuote && in_array($doc['status'], ['accepted', 'converted'], true)): ?>
    <div class="alert alert-success sd-no-print"><?= icon('check-circle-2') ?><div>This quotation was accepted on <?= e(fmt_date($doc['accepted_at'])) ?>. Thank you!</div></div>
  <?php elseif ($isQuote && $doc['status'] === 'declined'): ?>
    <div class="alert alert-info sd-no-print"><?= icon('info') ?><div>This quotation was declined. Contact us if you would like a revised offer.</div></div>
  <?php elseif (!$isQuote && $doc['status'] === 'paid'): ?>
    <div class="alert alert-success sd-no-print"><?= icon('check-circle-2') ?><div>This invoice has been paid in full. Thank you!</div></div>
  <?php endif; ?>

  <?php if (!empty($payGateways)): // Online Payments module ?>
    <?= View::partial('payments/pay_now', ['doc' => $doc, 'gateways' => $payGateways, 'org' => $org]) ?>
  <?php endif; ?>

  <?= View::partial('org/sales_docs/_document', ['doc' => $doc, 'items' => $items, 'billTo' => $billTo, 'org' => $org]) ?>
  <p class="sd-powered xs subtle center"><?= e($brandName) ?><?= !empty($org['email']) ? ' · ' . e($org['email']) : '' ?><?= !empty($org['phone']) ? ' · ' . e($org['phone']) : '' ?></p>
</main>
<script src="<?= asset('vendor/lucide.min.js') ?>"></script>
<script>if (window.lucide) window.lucide.createIcons();</script>
</body>
</html>
