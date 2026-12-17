<?php
$form = function (array $p, string $id) { ?>
<div class="modal-backdrop" id="<?= e($id) ?>"><div class="modal"><form method="post" action="<?= e(url(!empty($p['id']) ? '/products/' . $p['id'] : '/products')) ?>">
  <?= csrf_field() ?>
  <div class="modal-head"><h3><?= !empty($p['id']) ? 'Edit product' : 'New product / service' ?></h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body"><div class="form-grid">
    <div class="field span-2"><label class="req">Name</label><input name="name" value="<?= e($p['name'] ?? '') ?>" required maxlength="190"></div>
    <div class="field"><label>SKU / code</label><input name="sku" value="<?= e($p['sku'] ?? '') ?>" maxlength="80"></div>
    <div class="field"><label>Category</label><input name="category" value="<?= e($p['category'] ?? '') ?>" maxlength="120" list="prod-cats"></div>
    <div class="field"><label>Price</label><input type="number" step="any" min="0" name="price" value="<?= e($p['price'] ?? '') ?>"></div>
    <div class="field"><label class="switch" style="margin-top:28px"><input type="checkbox" name="is_active" value="1" <?= checked($p['is_active'] ?? 1) ?>><span class="track"></span> Active</label></div>
    <div class="field span-2"><label>Description</label><textarea name="description"><?= e($p['description'] ?? '') ?></textarea></div>
  </div></div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Save</button></div>
</form></div></div>
<?php }; ?>
<div class="page-head">
  <div><h1>Products &amp; Services</h1><p>Your catalogue — used for lead interest, assignment rules and deals.</p></div>
  <div class="page-actions"><?php if (can('products.create')): ?><button class="btn btn-primary" data-modal-open="product-new"><?= icon('plus', 'sm') ?> New product</button><?php endif; ?></div>
</div>
<datalist id="prod-cats"><?php foreach ($cats as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>
<div class="card">
  <form method="get" class="filters">
    <input type="search" name="q" value="<?= e($request->str('q')) ?>" placeholder="Search products…" class="grow">
    <select name="category" data-autosubmit><option value="">All categories</option><?php foreach ($cats as $c): ?><option value="<?= e($c) ?>" <?= selected($c, $request->str('category')) ?>><?= e($c) ?></option><?php endforeach; ?></select>
    <select name="status" data-autosubmit><option value="">Any status</option><option value="active" <?= selected('active', $request->str('status')) ?>>Active</option><option value="inactive" <?= selected('inactive', $request->str('status')) ?>>Inactive</option></select>
  </form>
  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('package') ?><h3>No products yet</h3><p>Add the products or services you sell.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Name</th><th>SKU</th><th>Category</th><th>Price</th><th>Leads</th><th>Won deals</th><th>Status</th><th></th></tr></thead>
    <tbody><?php foreach ($p['data'] as $row): ?>
      <tr>
        <td><strong><?= e($row['name']) ?></strong><?php if ($row['description']): ?><div class="xs subtle"><?= e(str_limit($row['description'], 70)) ?></div><?php endif; ?></td>
        <td class="mono"><?= e($row['sku'] ?: '—') ?></td>
        <td><?= e($row['category'] ?: '—') ?></td>
        <td><?= $row['price'] !== null ? e(money($row['price'])) : '—' ?></td>
        <td><?= (int) $row['leads_count'] ?></td>
        <td><?= (int) $row['won_count'] ?></td>
        <td><?= $row['is_active'] ? badge('Active', '#10b981') : badge('Inactive', '#64748b') ?></td>
        <td class="actions">
          <?php if (can('products.edit')): ?><button class="btn btn-xs btn-ghost" data-modal-open="product-<?= (int) $row['id'] ?>">Edit</button><?php endif; ?>
          <?php if (can('products.delete')): ?><form method="post" action="<?= e(url('/products/' . $row['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this product?"><?= csrf_field() ?><button class="btn btn-xs btn-ghost text-danger">Delete</button></form><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?></tbody>
  </table></div>
  <?php endif; ?>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>
<?php if (can('products.create')) { $form([], 'product-new'); } ?>
<?php if (can('products.edit')) { foreach ($p['data'] as $row) { $form($row, 'product-' . $row['id']); } } ?>
