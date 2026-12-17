<?php
$isNew = $role === null;
$labels = config('modules.action_labels');
$allActions = [];
foreach ($matrix as [, $acts]) { foreach ($acts as $a) { $allActions[$a] = true; } }
$allActions = array_keys($allActions);
$granted = array_flip($granted);
?>
<div class="breadcrumb"><a href="<?= e(url('/roles')) ?>">Roles</a> / <?= $isNew ? 'New' : e($role['name']) ?></div>
<div class="page-head"><h1><?= $isNew ? 'New role' : 'Edit role: ' . e($role['name']) ?></h1></div>
<form method="post" action="<?= e(url($isNew ? '/roles' : '/roles/' . $role['id'])) ?>">
  <?= csrf_field() ?>
  <div class="card mb-2"><div class="card-body">
    <div class="form-grid">
      <div class="field"><label class="req" for="name">Role name</label><input id="name" name="name" value="<?= e(old('name', $role['name'] ?? '')) ?>" required maxlength="120"><?= error_for('name') ?></div>
      <div class="field"><label for="data_scope">Record visibility</label>
        <select id="data_scope" name="data_scope">
          <?php foreach (['own' => 'Own records only (assigned to them)', 'team' => 'Their team\'s records', 'all' => 'All records in the organization'] as $k => $l): ?>
            <option value="<?= $k ?>" <?= selected($k, old('data_scope', $role['data_scope'] ?? 'own')) ?>><?= e($l) ?></option>
          <?php endforeach; ?>
        </select></div>
      <div class="field span-2"><label for="description">Description</label><input id="description" name="description" value="<?= e(old('description', $role['description'] ?? '')) ?>" maxlength="255"></div>
    </div>
  </div></div>
  <div class="card">
    <div class="card-head"><h3>Permissions</h3><span class="small subtle">Modules not enabled for your plan are hidden.</span></div>
    <div class="table-wrap"><table class="table perm-table" id="perm-matrix">
      <thead><tr><th>Module</th>
        <?php foreach ($allActions as $a): ?><th><label class="check" style="justify-content:center;margin:0"><input type="checkbox" data-col="<?= e($a) ?>" aria-label="Select all <?= e($a) ?>"> <?= e($labels[$a] ?? ucfirst($a)) ?></label></th><?php endforeach; ?>
        <th>All</th></tr></thead>
      <tbody>
      <?php foreach ($matrix as $module => [$label, $acts]): ?>
        <tr data-row="<?= e($module) ?>"><td style="font-weight:550"><?= e($label) ?></td>
          <?php foreach ($allActions as $a): ?>
            <td><?php if (in_array($a, $acts, true)): $k = "$module.$a"; ?><input type="checkbox" name="permissions[]" value="<?= e($k) ?>" data-a="<?= e($a) ?>" <?= isset($granted[$k]) ? 'checked' : '' ?> aria-label="<?= e($labels[$a] ?? $a) ?> <?= e($label) ?>"><?php else: ?><span class="subtle">—</span><?php endif; ?></td>
          <?php endforeach; ?>
          <td><input type="checkbox" data-rowall aria-label="All <?= e($label) ?>"></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="card-foot form-actions"><a class="btn" href="<?= e(url('/roles')) ?>">Cancel</a><button class="btn btn-primary" type="submit"><?= $isNew ? 'Create role' : 'Save role' ?></button></div>
  </div>
</form>
<?php \App\Core\View::push('scripts'); ?>
<script>
(function () {
  var t = document.getElementById('perm-matrix');
  t.addEventListener('change', function (e) {
    if (e.target.dataset.col) t.querySelectorAll('input[data-a="' + e.target.dataset.col + '"]').forEach(function (c) { c.checked = e.target.checked; });
    if (e.target.hasAttribute('data-rowall')) e.target.closest('tr').querySelectorAll('input[name="permissions[]"]').forEach(function (c) { c.checked = e.target.checked; });
  });
})();
</script>
<?php \App\Core\View::endPush(); ?>
