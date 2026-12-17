<?php
$isEdit = !empty($deal['id']);
$v = function (string $k, $default = '') use ($deal) { $o = old($k, null); return $o !== null ? $o : ($deal[$k] ?? $default); };
$sel = function (string $name, array $opts, string $label) use ($v) { ?>
  <div class="field"><label for="f_<?= e($name) ?>"><?= e($label) ?></label>
    <select id="f_<?= e($name) ?>" name="<?= e($name) ?>"><option value="">—</option><?php foreach ($opts as $id => $l): ?><option value="<?= e($id) ?>" <?= selected($id, $v($name)) ?>><?= e($l) ?></option><?php endforeach; ?></select><?= error_for($name) ?></div>
<?php };
?>
<div class="page-head"><div><div class="breadcrumb"><a href="<?= e(url('/deals')) ?>">Deals</a> / <?= $isEdit ? 'Edit' : 'New' ?></div><h1><?= e($title) ?></h1></div></div>
<form method="post" action="<?= e(url($isEdit ? '/deals/' . $deal['id'] : '/deals')) ?>" novalidate>
  <?= csrf_field() ?>
  <?php if (!empty($deal['lead_id']) && !$isEdit): ?><input type="hidden" name="lead_id" value="<?= (int) $deal['lead_id'] ?>"><?php endif; ?>
  <div class="card"><div class="card-head"><h2>Deal</h2></div><div class="card-body">
    <div class="form-grid">
      <div class="field span-2"><label class="req" for="f_title">Title</label><input id="f_title" name="title" value="<?= e($v('title')) ?>" required maxlength="190"><?= error_for('title') ?></div>
      <div class="field"><label for="f_value">Value</label><div class="input-group"><input id="f_value" type="number" step="any" min="0" name="value" value="<?= e($v('value')) ?>"><input name="currency" value="<?= e($v('currency', 'USD')) ?>" maxlength="3" style="width:80px" aria-label="Currency"></div><?= error_for('value') ?></div>
      <div class="field"><label class="req" for="f_stage">Pipeline stage</label>
        <select id="f_stage" name="stage_id" required>
          <?php foreach ($stageOpts as $pipe => $opts): ?><optgroup label="<?= e($pipe) ?>"><?php foreach ($opts as $id => $l): ?><option value="<?= (int) $id ?>" <?= selected($id, $v('stage_id')) ?>><?= e($l) ?></option><?php endforeach; ?></optgroup><?php endforeach; ?>
        </select><?= error_for('stage_id') ?></div>
      <div class="field"><label for="f_prob">Probability (%)</label><input id="f_prob" type="number" min="0" max="100" name="probability" value="<?= e($v('probability')) ?>" placeholder="From stage"></div>
      <div class="field"><label for="f_close">Expected close date</label><input id="f_close" type="date" name="expected_close_date" value="<?= e($v('expected_close_date')) ?>"></div>
      <?php if (can('deals.assign') || !$isEdit): ?>
        <?php $sel('owner_id', array_column($owners, 'name', 'id'), 'Owner'); ?>
      <?php endif; ?>
      <?php if ($products): $sel('product_id', $products, 'Product / service'); endif; ?>
    </div>
  </div></div>
  <div class="card"><div class="card-head"><h2>Related records</h2></div><div class="card-body"><div class="form-grid">
    <?php if ($contacts): $sel('contact_id', $contacts, 'Contact'); endif; ?>
    <?php if ($companies): $sel('company_id', $companies, 'Company'); endif; ?>
    <?php if ($customers): $sel('customer_id', $customers, 'Customer'); endif; ?>
    <div class="field span-2"><label for="f_desc">Description</label><textarea id="f_desc" name="description"><?= e($v('description')) ?></textarea></div>
  </div></div></div>
  <?php if (\App\Services\CustomFields::for('deal')): ?>
  <div class="card"><div class="card-head"><h2>Additional information</h2></div><div class="card-body"><?= \App\Core\View::partial('partials/custom_fields', ['entity' => 'deal', 'values' => $deal['custom'] ?? []]) ?></div></div>
  <?php endif; ?>
  <div class="form-actions mt-2"><a class="btn" href="<?= e(url($isEdit ? '/deals/' . $deal['id'] : '/deals/board')) ?>">Cancel</a><button class="btn btn-primary" type="submit"><?= $isEdit ? 'Save changes' : 'Create deal' ?></button></div>
</form>
