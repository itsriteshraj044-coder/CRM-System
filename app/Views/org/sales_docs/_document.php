<?php
/**
 * The printable quotation / invoice itself. Shared by the CRM show page and the public share page.
 * @var array $doc @var array $items @var array $billTo @var array $org
 */
use App\Services\SalesDocs;

$isInvoice = $doc['type'] === 'invoice';
$cur = $doc['currency'];
$showDisc = (bool) array_filter($items, fn ($i) => (float) $i['discount_pct'] > 0);
$showTax = (bool) array_filter($items, fn ($i) => (float) $i['tax_pct'] > 0);
$qty = fn ($q) => rtrim(rtrim(number_format((float) $q, 3, '.', ','), '0'), '.');
$pct = fn ($p) => rtrim(rtrim(number_format((float) $p, 2), '0'), '.') . '%';
$amount = fn ($v) => money($v, $cur);
$fromLines = array_filter([$org['address'] ?? null, $org['phone'] ?? null, $org['email'] ?? null, $org['website'] ?? null]);
?>
<article class="sd-doc" aria-label="<?= e(SalesDocs::title($doc)) ?>">
  <header class="sd-doc-head">
    <div class="sd-brand">
      <?php if (!empty($org['logo_path'])): ?>
        <img src="<?= e(url('media/' . $org['logo_path'])) ?>" alt="<?= e($org['name']) ?>">
      <?php else: ?>
        <span class="sd-mark"><?= e(initials($org['name'])) ?></span>
      <?php endif; ?>
      <div class="sd-org-name"><?= e($org['name']) ?></div>
      <?php foreach ($fromLines as $l): ?><div class="sd-line"><?= e($l) ?></div><?php endforeach; ?>
    </div>
    <div class="sd-title">
      <h2><?= e(SalesDocs::LABEL[$doc['type']]) ?></h2>
      <div class="sd-number"><?= e($doc['number']) ?></div>
      <div class="sd-status"><?= SalesDocs::badge($doc) ?></div>
    </div>
  </header>

  <section class="sd-parties">
    <div>
      <div class="sd-label"><?= $isInvoice ? 'Bill to' : 'Prepared for' ?></div>
      <?php if ($billTo['name'] !== ''): ?>
        <div class="sd-party-name"><?= e($billTo['name']) ?></div>
        <?php if ($billTo['attn'] !== ''): ?><div class="sd-line">Attn: <?= e($billTo['attn']) ?></div><?php endif; ?>
        <?php foreach ($billTo['lines'] as $l): ?><div class="sd-line"><?= e($l) ?></div><?php endforeach; ?>
      <?php else: ?>
        <div class="sd-line">—</div>
      <?php endif; ?>
    </div>
    <dl class="sd-meta">
      <dt>Issue date</dt><dd><?= e(SalesDocs::date($doc['issue_date'])) ?></dd>
      <?php if ($isInvoice): ?>
        <dt>Due date</dt><dd><?= e(SalesDocs::date($doc['due_date'])) ?></dd>
      <?php else: ?>
        <dt>Valid until</dt><dd><?= e(SalesDocs::date($doc['valid_until'])) ?></dd>
      <?php endif; ?>
      <dt>Currency</dt><dd><?= e($cur) ?></dd>
      <?php if ($isInvoice): ?><dt>Balance due</dt><dd><strong><?= e($amount(SalesDocs::balance($doc))) ?></strong></dd><?php else: ?><dt>Total</dt><dd><strong><?= e($amount($doc['total'])) ?></strong></dd><?php endif; ?>
    </dl>
  </section>

  <div class="sd-items-wrap">
  <table class="sd-items">
    <thead><tr>
      <th class="sd-col-n">#</th><th>Description</th><th class="r">Qty</th><th class="r">Unit price</th>
      <?php if ($showDisc): ?><th class="r">Discount</th><?php endif; ?>
      <?php if ($showTax): ?><th class="r">Tax</th><?php endif; ?>
      <th class="r">Amount</th>
    </tr></thead>
    <tbody>
    <?php foreach ($items as $n => $it): ?>
      <tr>
        <td class="sd-col-n"><?= $n + 1 ?></td>
        <td class="sd-desc"><?= nl2br(e($it['description'])) ?></td>
        <td class="r"><?= e($qty($it['quantity'])) ?></td>
        <td class="r"><?= e($amount($it['unit_price'])) ?></td>
        <?php if ($showDisc): ?><td class="r"><?= (float) $it['discount_pct'] > 0 ? e($pct($it['discount_pct'])) : '—' ?></td><?php endif; ?>
        <?php if ($showTax): ?><td class="r"><?= (float) $it['tax_pct'] > 0 ? e($pct($it['tax_pct'])) : '—' ?></td><?php endif; ?>
        <td class="r"><?= e($amount($it['line_total'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  </div>

  <div class="sd-sum">
    <table>
      <tr><th>Subtotal</th><td><?= e($amount($doc['subtotal'])) ?></td></tr>
      <?php if ((float) $doc['discount_total'] > 0): ?><tr><th>Discount</th><td>−<?= e($amount($doc['discount_total'])) ?></td></tr><?php endif; ?>
      <?php if ((float) $doc['tax_total'] > 0 || $showTax): ?><tr><th>Tax</th><td><?= e($amount($doc['tax_total'])) ?></td></tr><?php endif; ?>
      <tr class="sd-grand"><th>Total</th><td><?= e($amount($doc['total'])) ?></td></tr>
      <?php if ($isInvoice && (float) $doc['amount_paid'] > 0): ?>
        <tr><th>Paid</th><td>−<?= e($amount($doc['amount_paid'])) ?></td></tr>
        <tr class="sd-grand"><th>Balance due</th><td><?= e($amount(SalesDocs::balance($doc))) ?></td></tr>
      <?php endif; ?>
    </table>
  </div>

  <?php if (trim((string) $doc['notes']) !== '' || trim((string) $doc['terms']) !== ''): ?>
  <section class="sd-notes">
    <?php if (trim((string) $doc['notes']) !== ''): ?><div><div class="sd-label">Notes</div><div class="sd-pre"><?= e($doc['notes']) ?></div></div><?php endif; ?>
    <?php if (trim((string) $doc['terms']) !== ''): ?><div><div class="sd-label">Terms &amp; conditions</div><div class="sd-pre"><?= e($doc['terms']) ?></div></div><?php endif; ?>
  </section>
  <?php endif; ?>

  <?php if (!$isInvoice && in_array($doc['status'], ['accepted', 'declined', 'converted'], true) && ($doc['accepted_at'] || $doc['declined_at'])): ?>
  <footer class="sd-foot">
    <?= $doc['status'] === 'declined' ? 'Declined on ' . e(fmt_date($doc['declined_at'])) : 'Accepted on ' . e(fmt_date($doc['accepted_at'])) ?>
    <?php if (!empty($doc['response_note'])): ?> · <?= e($doc['response_note']) ?><?php endif; ?>
  </footer>
  <?php endif; ?>
</article>
