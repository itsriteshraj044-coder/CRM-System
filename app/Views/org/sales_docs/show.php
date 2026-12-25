<?php
/** Quotation / invoice page: the document, its actions, share link, payments and history. */
use App\Services\SalesDocs;

$isInvoice = $type === 'invoice';
$canEdit = can($seg . '.edit');
$base = '/' . $seg . '/' . $doc['id'];
$client = $doc['customer_name'] ?: ($doc['company_name'] ?: ($doc['contact_name'] ?: ''));
$balance = SalesDocs::balance($doc);
$canPay = $isInvoice && $canEdit && in_array($doc['status'], ['draft', 'sent', 'partially_paid'], true) && $balance > 0;
$canConvert = !$isInvoice && $canEdit && can('invoices.create') && in_array($doc['status'], ['draft', 'sent', 'accepted'], true) && !$doc['converted_invoice_id'];
$statusBtn = [
    'sent' => ['Mark as sent', 'send', ''], 'accepted' => ['Mark accepted', 'check-circle-2', 'btn-lime'], 'declined' => ['Mark declined', 'x-circle', ''],
    'void' => ['Void', 'ban', 'btn-ghost'], 'draft' => ['Restore as draft', 'rotate-ccw', ''],
];
$link = function (?int $id, ?string $name, string $seg, string $perm): string {
    if (!$id || $name === null || $name === '') {
        return '—';
    }
    return can($perm) ? '<a href="' . e(url('/' . $seg . '/' . $id)) . '">' . e($name) . '</a>' : e($name);
};
$defaultMessage = "Hello" . ($billTo['attn'] !== '' ? ' ' . $billTo['attn'] : ($billTo['name'] !== '' ? ' ' . $billTo['name'] : '')) . ",\n\n"
    . ($isInvoice ? 'Please find invoice ' . $doc['number'] . ' for ' . money($balance > 0 ? $balance : $doc['total'], $doc['currency']) . ' below.' . ($doc['due_date'] ? ' Payment is due by ' . SalesDocs::date($doc['due_date']) . '.' : '')
        : 'Please find our quotation ' . $doc['number'] . ' below. You can review it and accept it online.')
    . "\n\nKind regards,\n" . (user()['name'] ?? '');
?>
<link rel="stylesheet" href="<?= asset('css/sales-docs.css') ?>">
<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/' . $seg)) ?>"><?= e($label) ?>s</a> / <?= e($doc['number']) ?></div>
    <h1><?= e($doc['number']) ?> <?= SalesDocs::badge($doc) ?></h1>
    <p><?= $client !== '' ? e($client) . ' · ' : '' ?><?= e(money($doc['total'], $doc['currency'])) ?><?= $isInvoice && $doc['status'] !== 'void' && (float) $doc['amount_paid'] > 0 ? ' · balance ' . e(money($balance, $doc['currency'])) : '' ?></p>
  </div>
  <div class="page-actions">
    <button type="button" class="btn" onclick="window.print()"><?= icon('printer', 'sm') ?> Print</button>
    <a class="btn" href="<?= e(url($base . '/pdf')) ?>" download><?= icon('download', 'sm') ?> Download PDF</a>
    <?php if (can($seg . '.send') && $doc['status'] !== 'void'): ?><button type="button" class="btn" data-modal-open="send-modal"><?= icon('mail', 'sm') ?> Send</button><?php endif; ?>
    <?php if ($canEdit && $editable): ?><a class="btn" href="<?= e(url($base . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a><?php endif; ?>
    <?php if ($canPay): ?><button type="button" class="btn btn-lime" data-modal-open="payment-modal"><?= icon('wallet', 'sm') ?> Record payment</button><?php endif; ?>
    <?php if ($canConvert): ?>
      <form method="post" action="<?= e(url($base . '/convert')) ?>" class="inline-form" data-confirm="Create an invoice from <?= e($doc['number']) ?>? The quotation will be marked as invoiced." data-confirm-style="primary"><?= csrf_field() ?><button class="btn btn-primary" type="submit"><?= icon('receipt', 'sm') ?> Convert to invoice</button></form>
    <?php endif; ?>
    <?php if ($canEdit): foreach ($transitions as $to): [$tLabel, $tIcon, $tClass] = $statusBtn[$to]; ?>
      <form method="post" action="<?= e(url($base . '/status')) ?>" class="inline-form"<?= $to === 'void' ? ' data-confirm="Void ' . e($doc['number']) . '? It stays on record but can no longer be sent, accepted or paid."' : '' ?>>
        <?= csrf_field() ?><input type="hidden" name="status" value="<?= e($to) ?>"><button class="btn <?= e($tClass) ?>" type="submit"><?= icon($tIcon, 'sm') ?> <?= e($tLabel) ?></button>
      </form>
    <?php endforeach; endif; ?>
    <?php if (can($seg . '.delete')): ?>
      <form method="post" action="<?= e(url($base . '/delete')) ?>" class="inline-form" data-confirm="Delete <?= e($doc['number']) ?>? This cannot be undone."><?= csrf_field() ?><button class="btn btn-ghost text-danger btn-icon" type="submit" aria-label="Delete"><?= icon('trash-2', 'sm') ?></button></form>
    <?php endif; ?>
  </div>
</div>

<div class="grid grid-sidebar sd-layout">
  <div><?= \App\Core\View::partial('org/sales_docs/_document', ['doc' => $doc, 'items' => $items, 'billTo' => $billTo, 'org' => $org]) ?></div>

  <aside class="stack sd-aside">
    <?php if ($doc['status'] !== 'void'): ?>
    <div class="card"><div class="card-head"><h3>Client link</h3></div><div class="card-body">
      <p class="small muted"><?= $isInvoice ? 'Anyone with this link can view the invoice.' : 'Anyone with this link can view the quotation and accept or decline it.' ?></p>
      <div class="copy-field"><input id="share-link" value="<?= e($shareUrl) ?>" readonly aria-label="Share link"><button type="button" class="btn btn-sm" data-copy="share-link"><?= icon('copy', 'sm') ?></button></div>
      <div class="mt-1"><a class="small" href="<?= e($shareUrl) ?>" target="_blank" rel="noopener">Open client view</a><?= $doc['viewed_at'] ? ' <span class="xs subtle">· first viewed ' . e(time_ago($doc['viewed_at'])) . '</span>' : '' ?></div>
    </div></div>
    <?php endif; ?>

    <?php if ($isInvoice): ?>
    <div class="card"><div class="card-head"><h3>Payments</h3><?php if ($canPay): ?><button type="button" class="btn btn-sm" data-modal-open="payment-modal"><?= icon('plus', 'sm') ?> Add</button><?php endif; ?></div><div class="card-body">
      <div class="sd-paybar" aria-hidden="true"><span style="width:<?= (float) $doc['total'] > 0 ? (int) min(100, round((float) $doc['amount_paid'] / (float) $doc['total'] * 100)) : 0 ?>%"></span></div>
      <div class="flex between small mt-1"><span>Paid <strong><?= e(money($doc['amount_paid'], $doc['currency'])) ?></strong></span><span>Due <strong><?= e(money($balance, $doc['currency'])) ?></strong></span></div>
      <?php if (!$payments): ?>
        <div class="small subtle mt-2">No payments recorded yet.</div>
      <?php else: ?>
      <ul class="list mt-1">
        <?php foreach ($payments as $pm): ?>
        <li>
          <?= icon('banknote', 'sm') ?>
          <div style="min-width:0;flex:1">
            <div><strong><?= e(money($pm['amount'], $doc['currency'])) ?></strong> <span class="xs subtle">· <?= e(SalesDocs::date($pm['paid_at'])) ?></span></div>
            <div class="xs subtle truncate"><?= e(implode(' · ', array_filter([SalesDocs::METHODS[$pm['method']] ?? $pm['method'], $pm['reference'], $pm['user_name']]))) ?></div>
            <?php if ($pm['notes']): ?><div class="xs muted"><?= e($pm['notes']) ?></div><?php endif; ?>
          </div>
          <?php if ($canEdit && $doc['status'] !== 'void'): ?>
            <form method="post" action="<?= e(url($base . '/payments/' . $pm['id'] . '/delete')) ?>" class="inline-form" data-confirm="Remove this payment of <?= e(money($pm['amount'], $doc['currency'])) ?>?"><?= csrf_field() ?><button class="btn btn-ghost btn-xs btn-icon" type="submit" aria-label="Remove payment"><?= icon('x', 'sm') ?></button></form>
          <?php endif; ?>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div></div>
    <?php endif; ?>

    <div class="card"><div class="card-head"><h3>Details</h3></div><div class="card-body"><dl class="kv">
      <dt>Owner</dt><dd><?= e($doc['owner_name'] ?? 'Unassigned') ?></dd>
      <?php if ($doc['customer_id']): ?><dt>Customer</dt><dd><?= $link((int) $doc['customer_id'], $doc['customer_name'], 'customers', 'customers.view') ?></dd><?php endif; ?>
      <?php if ($doc['company_id']): ?><dt>Company</dt><dd><?= $link((int) $doc['company_id'], $doc['company_name'], 'companies', 'companies.view') ?></dd><?php endif; ?>
      <?php if ($doc['contact_id']): ?><dt>Contact</dt><dd><?= $link((int) $doc['contact_id'], $doc['contact_name'], 'contacts', 'contacts.view') ?></dd><?php endif; ?>
      <?php if ($doc['deal_id']): ?><dt>Deal</dt><dd><?= $link((int) $doc['deal_id'], $doc['deal_title'], 'deals', 'deals.view') ?></dd><?php endif; ?>
      <?php foreach (['converted_from_id' => 'From quotation', 'converted_invoice_id' => 'Invoice'] as $col => $lLabel): if (!isset($linked[$col])) continue; ?>
        <dt><?= e($lLabel) ?></dt><dd><?= $linked[$col]['url'] ? '<a href="' . e(url($linked[$col]['url'])) . '">' . e($linked[$col]['number']) . '</a>' : e($linked[$col]['number']) ?></dd>
      <?php endforeach; ?>
      <?php if ($doc['sent_at']): ?><dt>Sent</dt><dd><?= e(fmt_datetime($doc['sent_at'])) ?></dd><?php endif; ?>
      <?php if ($doc['accepted_at']): ?><dt>Accepted</dt><dd><?= e(fmt_datetime($doc['accepted_at'])) ?></dd><?php endif; ?>
      <?php if ($doc['declined_at']): ?><dt>Declined</dt><dd><?= e(fmt_datetime($doc['declined_at'])) ?></dd><?php endif; ?>
      <?php if ($doc['response_note']): ?><dt>Client note</dt><dd><?= e($doc['response_note']) ?></dd><?php endif; ?>
      <dt>Created</dt><dd><?= e(fmt_datetime($doc['created_at'])) ?></dd>
    </dl></div></div>

    <?php if ($history): ?>
    <div class="card"><div class="card-head"><h3>History</h3></div><div class="card-body" style="padding-top:4px">
      <ul class="list">
        <?php foreach ($history as $h): ?>
          <li><?= icon('history', 'sm') ?><div style="min-width:0"><div class="small"><?= e($h['description'] ?: $h['action']) ?></div><div class="xs subtle"><?= e($h['actor_name'] ?: 'System') ?> · <?= e(time_ago($h['created_at'])) ?></div></div></li>
        <?php endforeach; ?>
      </ul>
    </div></div>
    <?php endif; ?>
  </aside>
</div>

<?php if (can($seg . '.send') && $doc['status'] !== 'void'): ?>
<div class="modal-backdrop" id="send-modal"><div class="modal"><form method="post" action="<?= e(url($base . '/send')) ?>">
  <?= csrf_field() ?>
  <div class="modal-head"><h2>Send <?= e(strtolower($label)) ?> by email</h2><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
  <div class="modal-body">
    <div class="field"><label class="req" for="send-to">To</label><input id="send-to" type="email" name="to" value="<?= e($billTo['email']) ?>" required maxlength="190" placeholder="client@example.com"></div>
    <div class="field"><label for="send-msg">Message</label><textarea id="send-msg" name="message" rows="7" maxlength="5000"><?= e($defaultMessage) ?></textarea>
      <div class="field-help">The email includes the amount and a button to the client link.<?= $doc['status'] === 'draft' ? ' The ' . e(strtolower($label)) . ' will be marked as sent.' : '' ?></div></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit"><?= icon('send', 'sm') ?> Send email</button></div>
</form></div></div>
<?php endif; ?>

<?php if ($canPay): ?>
<div class="modal-backdrop" id="payment-modal"><div class="modal sm"><form method="post" action="<?= e(url($base . '/payments')) ?>">
  <?= csrf_field() ?>
  <div class="modal-head"><h2>Record payment</h2><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
  <div class="modal-body">
    <div class="field"><label class="req" for="pay-amount">Amount (<?= e($doc['currency']) ?>)</label><input id="pay-amount" type="number" name="amount" step="0.01" min="0.01" max="<?= e(number_format($balance, 2, '.', '')) ?>" value="<?= e(number_format($balance, 2, '.', '')) ?>" required><div class="field-help">Balance due: <?= e(money($balance, $doc['currency'])) ?></div></div>
    <div class="field"><label class="req" for="pay-date">Payment date</label><input id="pay-date" type="date" name="paid_at" value="<?= e(SalesDocs::today()) ?>" required></div>
    <div class="field"><label for="pay-method">Method</label><select id="pay-method" name="method"><?php foreach (SalesDocs::METHODS as $k => $m): ?><option value="<?= e($k) ?>"><?= e($m) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="pay-ref">Reference</label><input id="pay-ref" name="reference" maxlength="190" placeholder="Transaction ID, cheque no…"></div>
    <div class="field"><label for="pay-notes">Notes</label><input id="pay-notes" name="notes" maxlength="1000"></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Save payment</button></div>
</form></div></div>
<?php endif; ?>
