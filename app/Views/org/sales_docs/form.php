<?php
/** Create / edit a quotation or invoice. Totals shown here are a live preview; the server recomputes them. */
$isEdit = !empty($doc['id']);
$isInvoice = $type === 'invoice';
$v = function (string $k, $default = '') use ($doc) { $o = old($k, null); return $o !== null ? $o : ($doc[$k] ?? $default); };
$oldItems = old('items', null);
$lines = is_array($oldItems) ? array_values(array_filter($oldItems, 'is_array')) : $items;
$fmtNum = fn ($n, int $dec) => $n === null || $n === '' ? '' : rtrim(rtrim(number_format((float) $n, $dec, '.', ''), '0'), '.');
$back = $isEdit ? '/' . $seg . '/' . $doc['id'] : '/' . $seg;
$lineRow = function (string $i, array $it) use ($products, $fmtNum) { ?>
  <tr>
    <?php if ($products): ?>
    <td class="sd-c-product"><select name="items[<?= e($i) ?>][product_id]" aria-label="Product" data-product>
      <option value="">— Custom —</option>
      <?php foreach ($products as $pr): ?><option value="<?= (int) $pr['id'] ?>" data-price="<?= e($pr['price'] !== null ? $fmtNum($pr['price'], 2) : '') ?>" <?= selected($pr['id'], $it['product_id'] ?? '') ?>><?= e($pr['name'] . ($pr['sku'] ? ' (' . $pr['sku'] . ')' : '')) ?></option><?php endforeach; ?>
    </select></td>
    <?php endif; ?>
    <td class="sd-c-desc"><textarea name="items[<?= e($i) ?>][description]" rows="1" maxlength="1000" placeholder="Description" aria-label="Description"><?= e($it['description'] ?? '') ?></textarea></td>
    <td class="sd-c-num"><input type="number" name="items[<?= e($i) ?>][quantity]" value="<?= e($fmtNum($it['quantity'] ?? 1, 3)) ?>" min="0" step="any" aria-label="Quantity" data-f="quantity"></td>
    <td class="sd-c-price"><input type="number" name="items[<?= e($i) ?>][unit_price]" value="<?= e($fmtNum($it['unit_price'] ?? '', 2)) ?>" min="0" step="any" placeholder="0" aria-label="Unit price" data-f="unit_price"></td>
    <td class="sd-c-num"><input type="number" name="items[<?= e($i) ?>][discount_pct]" value="<?= e($fmtNum($it['discount_pct'] ?? 0, 2)) ?>" min="0" max="100" step="any" aria-label="Discount %" data-f="discount_pct"></td>
    <td class="sd-c-num"><input type="number" name="items[<?= e($i) ?>][tax_pct]" value="<?= e($fmtNum($it['tax_pct'] ?? 0, 2)) ?>" min="0" max="100" step="any" aria-label="Tax %" data-f="tax_pct"></td>
    <td class="sd-c-amt" data-amount>—</td>
    <td class="sd-c-del"><button type="button" class="btn btn-ghost btn-sm btn-icon" data-remove-line aria-label="Remove line"><?= icon('trash-2', 'sm') ?></button></td>
  </tr>
<?php };
$select = function (string $name, string $label, array $opts, callable $text, ?callable $data = null) use ($v) { ?>
  <div class="field"><label for="f_<?= e($name) ?>"><?= e($label) ?></label>
    <select id="f_<?= e($name) ?>" name="<?= e($name) ?>"><option value="">—</option>
      <?php foreach ($opts as $id => $o): ?><option value="<?= (int) $id ?>" <?= $data ? $data($o) : '' ?> <?= selected($id, $v($name)) ?>><?= e($text($o)) ?></option><?php endforeach; ?>
    </select><?= error_for($name) ?></div>
<?php };
$attrs = function (array $o): string {
    $out = '';
    foreach (['customer_id' => 'customer', 'contact_id' => 'contact', 'company_id' => 'company'] as $k => $a) {
        if (!empty($o[$k])) {
            $out .= ' data-' . $a . '="' . (int) $o[$k] . '"';
        }
    }
    return $out;
};
?>
<link rel="stylesheet" href="<?= asset('css/sales-docs.css') ?>">
<div class="page-head">
  <div><div class="breadcrumb"><a href="<?= e(url('/' . $seg)) ?>"><?= e($label) ?>s</a> / <?= $isEdit ? e($doc['number']) : 'New' ?></div><h1><?= e($title) ?></h1></div>
</div>
<form method="post" action="<?= e(url($isEdit ? '/' . $seg . '/' . $doc['id'] : '/' . $seg)) ?>" novalidate data-sd-form>
  <?= csrf_field() ?>
  <div class="card"><div class="card-head"><h2>Client</h2></div><div class="card-body">
    <div class="form-grid">
      <?php if ($customers): $select('customer_id', 'Customer', $customers, fn ($o) => $o['name'], $attrs); endif; ?>
      <?php if ($companies): $select('company_id', 'Company', $companies, fn ($o) => $o['name']); endif; ?>
      <?php if ($contacts): $select('contact_id', 'Contact', $contacts, fn ($o) => $o['name'], $attrs); endif; ?>
      <?php if ($deals): $select('deal_id', 'Deal', $deals, fn ($o) => $o['title'], $attrs); endif; ?>
      <?php if (!$customers && !$companies && !$contacts && !$deals): ?><p class="muted span-2">You do not have access to customers, companies, contacts or deals; the document will have no client.</p><?php endif; ?>
    </div>
  </div></div>

  <div class="card"><div class="card-head"><h2>Details</h2></div><div class="card-body">
    <div class="form-grid-3">
      <div class="field"><label class="req" for="f_issue">Issue date</label><input id="f_issue" type="date" name="issue_date" value="<?= e($v('issue_date')) ?>" required><?= error_for('issue_date') ?></div>
      <div class="field"><label for="f_date2"><?= $isInvoice ? 'Due date' : 'Valid until' ?></label><input id="f_date2" type="date" name="<?= e($dateCol) ?>" value="<?= e($v($dateCol)) ?>"><?= error_for($dateCol) ?></div>
      <div class="field"><label for="f_currency">Currency</label><input id="f_currency" name="currency" value="<?= e($v('currency', 'USD')) ?>" maxlength="3" style="text-transform:uppercase" data-currency><?= error_for('currency') ?></div>
      <?php if ($canPickOwner): ?>
        <div class="field"><label for="f_owner">Owner</label><select id="f_owner" name="owner_id"><?php foreach ($owners as $id => $name): ?><option value="<?= (int) $id ?>" <?= selected($id, $v('owner_id')) ?>><?= e($name) ?></option><?php endforeach; ?></select><?= error_for('owner_id') ?></div>
      <?php endif; ?>
    </div>
  </div></div>

  <div class="card"><div class="card-head"><h2>Line items</h2><button type="button" class="btn btn-sm" data-add-line><?= icon('plus', 'sm') ?> Add line</button></div><div class="card-body">
    <?= error_for('items') ?>
    <div class="sd-lines-wrap">
      <table class="sd-lines">
        <thead><tr>
          <?php if ($products): ?><th class="sd-c-product">Product</th><?php endif; ?>
          <th>Description</th><th class="sd-c-num">Qty</th><th class="sd-c-price">Unit price</th><th class="sd-c-num">Disc. %</th><th class="sd-c-num">Tax %</th><th class="sd-c-amt">Amount</th><th class="sd-c-del"><span class="sr-only">Remove</span></th>
        </tr></thead>
        <tbody data-lines>
          <?php foreach ($lines as $i => $it) { $lineRow((string) $i, $it); } ?>
        </tbody>
      </table>
    </div>
    <template id="sd-line-tpl"><?php $lineRow('__i__', []); ?></template>
    <div class="sd-totals" aria-live="polite">
      <div class="sd-trow"><span>Subtotal</span><span data-total="subtotal">—</span></div>
      <div class="sd-trow"><span>Discount</span><span data-total="discount">—</span></div>
      <div class="sd-trow"><span>Tax</span><span data-total="tax">—</span></div>
      <div class="sd-trow sd-tgrand"><span>Total</span><span data-total="total">—</span></div>
      <div class="xs subtle">Amounts are recalculated by the server when you save.</div>
    </div>
  </div></div>

  <div class="card"><div class="card-head"><h2>Notes &amp; terms</h2></div><div class="card-body"><div class="form-grid">
    <div class="field"><label for="f_notes">Notes to the client</label><textarea id="f_notes" name="notes" maxlength="5000" placeholder="e.g. Thank you for your business!"><?= e($v('notes')) ?></textarea><?= error_for('notes') ?></div>
    <div class="field"><label for="f_terms">Terms &amp; conditions</label><textarea id="f_terms" name="terms" maxlength="5000" placeholder="<?= $isInvoice ? 'e.g. Payment within 14 days by bank transfer.' : 'e.g. Prices valid for 30 days. 50% advance on acceptance.' ?>"><?= e($v('terms')) ?></textarea><?= error_for('terms') ?></div>
  </div></div></div>

  <div class="form-actions mt-2"><a class="btn" href="<?= e(url($back)) ?>">Cancel</a><button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save changes' : 'Create ' . e(strtolower($label)) ?></button></div>
</form>
<?php \App\Core\View::push('scripts'); ?>
<script src="<?= asset('js/sales-docs.js') ?>"></script>
<?php \App\Core\View::endPush(); ?>
