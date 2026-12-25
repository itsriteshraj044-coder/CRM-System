<?php
/** Quotes / invoices list. */
use App\Services\SalesDocs;

$isInvoice = $type === 'invoice';
$current = $request->str('status');
if (!isset($tabs[$current])) {
    $current = '';
}
?>
<link rel="stylesheet" href="<?= asset('css/sales-docs.css') ?>">
<div class="page-head">
  <div><h1><?= e($label) ?>s</h1><p><?= $isInvoice ? 'Bill clients, record payments and keep track of what is outstanding.' : 'Send quotations, get them accepted online and turn them into invoices.' ?></p></div>
  <div class="page-actions">
    <?php if (can('settings.manage')): ?><button class="icon-btn" data-modal-open="sd-settings" title="Quotation & invoice settings" aria-label="Quotation & invoice settings"><?= icon('settings-2') ?></button><?php endif; ?>
    <?php if (can($seg . '.create')): ?><a class="btn btn-primary" href="<?= e(url('/' . $seg . '/create')) ?>"><?= icon('plus', 'sm') ?> New <?= e(strtolower($label)) ?></a><?php endif; ?>
  </div>
</div>

<div class="grid grid-3 sd-stats">
  <?php foreach ($stats as [$sLabel, $sIcon, $sValue, $sSub, $sStyle]): ?>
    <div class="card stat <?= e($sStyle) ?>">
      <div class="stat-top"><span class="stat-icon"><?= icon($sIcon) ?></span><span class="stat-label"><?= e($sLabel) ?></span></div>
      <div><div class="stat-value"><?= e($sValue) ?></div><div class="stat-delta mt-1"><?= e($sSub) ?></div></div>
    </div>
  <?php endforeach; ?>
</div>

<nav class="tabs" aria-label="Filter by status">
  <?php foreach ($tabs as $k => $tLabel): ?>
    <a href="<?= e(qs(['status' => $k, 'page' => null])) ?>" class="<?= $current === (string) $k ? 'active' : '' ?>"><?= e($tLabel) ?><span class="sd-count"><?= number_format($counts[$k] ?? 0) ?></span></a>
  <?php endforeach; ?>
</nav>

<div class="card">
  <form method="get" class="filters">
    <?php if ($current !== ''): ?><input type="hidden" name="status" value="<?= e($current) ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= e($request->str('q')) ?>" placeholder="Search number, customer, company, contact, deal…" class="grow" aria-label="Search">
    <?php if ($customers): ?>
      <select name="customer_id" data-autosubmit aria-label="Customer"><option value="">All customers</option><?php foreach ($customers as $id => $name): ?><option value="<?= (int) $id ?>" <?= selected($id, $request->str('customer_id')) ?>><?= e($name) ?></option><?php endforeach; ?></select>
    <?php endif; ?>
    <?php if (\App\Core\Auth::scope() !== 'own'): ?>
      <select name="owner_id" data-autosubmit aria-label="Owner"><option value="">All owners</option><?php foreach ($owners as $id => $name): ?><option value="<?= (int) $id ?>" <?= selected($id, $request->str('owner_id')) ?>><?= e($name) ?></option><?php endforeach; ?></select>
    <?php endif; ?>
    <select name="sort" data-autosubmit aria-label="Sort"><?php foreach (['date' => 'Issue date', 'number' => 'Number', 'total' => 'Amount', 'due' => $isInvoice ? 'Due date' : 'Valid until'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($k, $request->str('sort', 'date')) ?>>Sort: <?= e($l) ?></option><?php endforeach; ?></select>
    <button class="btn btn-sm" type="submit">Apply</button>
  </form>
  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon($isInvoice ? 'receipt' : 'file-text') ?><h3>No <?= e(strtolower($label)) ?>s found</h3>
      <p><?= $request->str('q') !== '' || $current !== '' ? 'Try another search or status.' : ($isInvoice ? 'Create an invoice, or convert an accepted quotation.' : 'Create your first quotation for a customer or a deal.') ?></p>
      <?php if (can($seg . '.create')): ?><a class="btn btn-primary" href="<?= e(url('/' . $seg . '/create')) ?>"><?= icon('plus', 'sm') ?> New <?= e(strtolower($label)) ?></a><?php endif; ?>
    </div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr>
      <th>Number</th><th>Client</th><th>Issued</th><th><?= $isInvoice ? 'Due' : 'Valid until' ?></th><th class="right">Total</th>
      <?php if ($isInvoice): ?><th class="right">Balance</th><?php endif; ?>
      <th>Owner</th><th>Status</th>
    </tr></thead>
    <tbody>
    <?php foreach ($p['data'] as $d):
        $client = $d['customer_name'] ?: ($d['company_name'] ?: ($d['contact_name'] ?: ''));
        $sub = array_filter([$d['customer_name'] && $d['contact_name'] ? $d['contact_name'] : null, $d['deal_title'] ? 'Deal: ' . $d['deal_title'] : null]);
        $late = in_array(SalesDocs::displayStatus($d), ['overdue', 'expired'], true);
    ?>
      <tr>
        <td><div class="cell-main"><a href="<?= e(url('/' . $seg . '/' . $d['id'])) ?>" class="mono"><?= e($d['number']) ?></a></div></td>
        <td><div class="cell-main"><div><?= $client !== '' ? e($client) : '<span class="subtle">No client</span>' ?><?php if ($sub): ?><div class="sub"><?= e(implode(' · ', $sub)) ?></div><?php endif; ?></div></div></td>
        <td class="nowrap"><?= e(SalesDocs::date($d['issue_date'])) ?></td>
        <td class="nowrap <?= $late ? 'text-danger' : '' ?>"><?= e(SalesDocs::date($d[$dateCol])) ?></td>
        <td class="right nowrap"><strong><?= e(money($d['total'], $d['currency'])) ?></strong></td>
        <?php if ($isInvoice): ?><td class="right nowrap"><?= $d['status'] === 'void' ? '—' : e(money(SalesDocs::balance($d), $d['currency'])) ?></td><?php endif; ?>
        <td><?= e($d['owner_name'] ?? 'Unassigned') ?></td>
        <td><?= SalesDocs::badge($d) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>

<?php if (can('settings.manage')): ?>
<div class="modal-backdrop" id="sd-settings">
  <div class="modal">
    <form method="post" action="<?= e(url('/sales-docs/settings')) ?>">
      <?= csrf_field() ?>
      <div class="modal-head"><h2>Quotation &amp; invoice settings</h2><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
      <div class="modal-body">
        <div class="form-grid">
          <div class="field"><label for="sd-qp">Quotation number prefix</label><input id="sd-qp" name="quote_prefix" value="<?= e(SalesDocs::prefix('quote')) ?>" maxlength="12" required></div>
          <div class="field"><label for="sd-ip">Invoice number prefix</label><input id="sd-ip" name="invoice_prefix" value="<?= e(SalesDocs::prefix('invoice')) ?>" maxlength="12" required></div>
          <div class="field"><label for="sd-pd">Payment due after (days)</label><input id="sd-pd" type="number" min="0" max="365" name="payment_days" value="<?= (int) SalesDocs::paymentDays() ?>" required></div>
        </div>
        <div class="field"><label for="sd-qt">Default quotation terms</label><textarea id="sd-qt" name="quote_terms" rows="3"><?= e(SalesDocs::defaultTerms('quote')) ?></textarea></div>
        <div class="field"><label for="sd-it">Default invoice terms</label><textarea id="sd-it" name="invoice_terms" rows="3"><?= e(SalesDocs::defaultTerms('invoice')) ?></textarea></div>
      </div>
      <div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close>Cancel</button><button class="btn btn-primary">Save settings</button></div>
    </form>
  </div>
</div>
<?php endif; ?>
