<?php
use App\Controllers\Admin\PlanController as PC;
$isEdit = !empty($plan['id']);
$mods = json_decode((string) ($plan['modules'] ?? '[]'), true) ?: [];
$feat = json_decode((string) ($plan['features'] ?? '[]'), true) ?: [];
$v = fn ($k, $d = '') => old($k, $plan[$k] ?? $d);
?>
<div class="breadcrumb"><a href="<?= e(url('/admin/plans')) ?>">Plans</a> / <?= $isEdit ? e($plan['name']) : 'New' ?></div>
<div class="page-head"><div><h1><?= $isEdit ? 'Edit plan' : 'New plan' ?></h1></div></div>
<form method="post" action="<?= e(url($isEdit ? '/admin/plans/' . $plan['id'] : '/admin/plans')) ?>">
  <?= csrf_field() ?>
  <div class="grid grid-sidebar">
    <div class="stack">
      <div class="card"><div class="card-head"><h2>Details & pricing</h2></div><div class="card-body">
        <div class="form-grid">
          <div class="field"><label class="req">Name</label><input name="name" value="<?= e($v('name')) ?>" required><?= error_for('name') ?></div>
          <div class="field"><label class="req">Slug</label><input name="slug" value="<?= e($v('slug')) ?>" required><?= error_for('slug') ?></div>
          <div class="field span-2"><label>Description</label><input name="description" value="<?= e($v('description')) ?>"></div>
          <div class="field"><label class="req">Monthly price</label><input type="number" step="0.01" min="0" name="price_monthly" value="<?= e($v('price_monthly', '0')) ?>"><?= error_for('price_monthly') ?></div>
          <div class="field"><label class="req">Yearly price</label><input type="number" step="0.01" min="0" name="price_yearly" value="<?= e($v('price_yearly', '0')) ?>"><?= error_for('price_yearly') ?></div>
          <div class="field"><label class="req">Currency</label><input name="currency" maxlength="3" value="<?= e($v('currency', 'USD')) ?>"><?= error_for('currency') ?></div>
          <div class="field"><label class="req">Trial days</label><input type="number" min="0" max="365" name="trial_days" value="<?= e($v('trial_days', '14')) ?>"><?= error_for('trial_days') ?></div>
          <div class="field"><label>Sort order</label><input type="number" name="sort_order" value="<?= e($v('sort_order', '0')) ?>"></div>
        </div>
      </div></div>
      <div class="card"><div class="card-head"><h2>Limits</h2><span class="subtle small">Leave blank for unlimited</span></div><div class="card-body">
        <div class="form-grid-3">
          <?php foreach (PC::LIMITS as $k => $label): ?>
            <div class="field"><label><?= e($label) ?></label><input type="number" min="0" name="<?= $k ?>" value="<?= e($v($k)) ?>" placeholder="Unlimited"><?= error_for($k) ?></div>
          <?php endforeach; ?>
        </div>
      </div></div>
      <div class="card"><div class="card-head"><h2>Included modules</h2></div><div class="card-body">
        <div class="feature-list">
          <?php foreach ($features as $key => [$label, $desc, $core]): ?>
            <label class="feature-item" style="cursor:pointer"><span><strong><?= e($label) ?></strong><br><span class="xs subtle"><?= e($desc) ?></span></span>
              <?php if ($core): ?><span class="pill">Core</span><?php else: ?><span class="switch"><input type="checkbox" name="modules[<?= e($key) ?>]" value="1" <?= checked(in_array($key, $mods, true) || (!$isEdit && !old('name'))) ?>><span class="track"></span></span><?php endif; ?></label>
          <?php endforeach; ?>
        </div>
      </div></div>
    </div>
    <div class="card"><div class="card-head"><h2>Visibility</h2></div><div class="card-body">
      <label class="switch mb-2"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" <?= checked($v('is_active', 1)) ?>><span class="track"></span> Active (can be assigned)</label><br>
      <label class="switch mb-2"><input type="hidden" name="is_public" value="0"><input type="checkbox" name="is_public" value="1" <?= checked($v('is_public', 1)) ?>><span class="track"></span> Public (shown to organizations)</label>
      <div class="field mt-2"><label>Marketing bullet points</label><textarea name="features_text" placeholder="One per line"><?= e(implode("\n", $feat)) ?></textarea></div>
      <button class="btn btn-primary w-full" type="submit"><?= $isEdit ? 'Save plan' : 'Create plan' ?></button>
    </div></div>
  </div>
</form>
