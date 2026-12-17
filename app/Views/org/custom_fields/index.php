<?php
use App\Services\CustomFields;

$types = CustomFields::TYPES;
$fieldForm = function (?array $f, string $entity) use ($types) { ob_start(); $fid = $f ? (int) $f['id'] : 'new-' . $entity; ?>
  <?= csrf_field() ?>
  <?php if (!$f): ?><input type="hidden" name="entity" value="<?= e($entity) ?>"><?php endif; ?>
  <div class="modal-body">
    <div class="form-grid">
      <div class="field"><label class="req">Label</label><input name="label" value="<?= e($f['label'] ?? '') ?>" required maxlength="120"></div>
      <div class="field"><label>Key</label><?php if ($f): ?><input value="<?= e($f['field_key']) ?>" readonly><div class="field-help">Keys can't change after creation.</div><?php else: ?><input name="field_key" placeholder="auto from label" pattern="[a-z0-9_]*" maxlength="60"><div class="field-help">Used in imports, API & merge tags {{lead.custom.key}}</div><?php endif; ?></div>
      <div class="field"><label class="req">Type</label><select name="type" data-type-select="<?= e($fid) ?>"><?php foreach ($types as $k => $l): ?><option value="<?= $k ?>" <?= selected($k, $f['type'] ?? 'text') ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label>Placeholder</label><input name="placeholder" value="<?= e($f['placeholder'] ?? '') ?>" maxlength="190"></div>
      <div class="field span-2 opt-<?= e($fid) ?>"><label>Options (one per line)</label><textarea name="options" rows="4"><?= e(implode("\n", $f['options'] ?? [])) ?></textarea><div class="field-help">Required for dropdown and multi-select.</div></div>
      <div class="field"><label>Sort order</label><input type="number" name="sort_order" value="<?= (int) ($f['sort_order'] ?? 0) ?>"></div>
      <div class="field"><label class="check" style="margin-top:28px"><input type="hidden" name="is_required" value="0"><input type="checkbox" name="is_required" value="1" <?= checked($f['is_required'] ?? 0) ?>> Required</label>
        <label class="check"><input type="hidden" name="show_in_list" value="0"><input type="checkbox" name="show_in_list" value="1" <?= checked($f['show_in_list'] ?? 0) ?>> Show as list column</label></div>
    </div>
  </div>
<?php return ob_get_clean(); };
?>
<div class="breadcrumb"><a href="<?= e(url('/settings')) ?>">Settings</a> / Custom fields</div>
<div class="page-head"><div><h1>Custom fields</h1><p>Capture industry-specific information on any record without code changes.</p></div></div>
<div>
<nav class="tabs">
  <?php foreach (CustomFields::ENTITIES as $k => $l): ?><button data-tab="cf-<?= $k ?>" class="<?= $k === $entity ? 'active' : '' ?>"><?= e($l) ?> <span class="pill"><?= count($fields[$k] ?? []) ?></span></button><?php endforeach; ?>
</nav>
<?php foreach (CustomFields::ENTITIES as $k => $l): ?>
  <?php $modals = ''; ?><section class="tab-panel <?= $k === $entity ? 'active' : '' ?>" id="cf-<?= $k ?>">
    <div class="card">
      <div class="card-head"><h3><?= e($l) ?> fields</h3><button class="btn btn-sm btn-primary" data-modal-open="cf-new-<?= $k ?>"><?= icon('plus', 'sm') ?> Add field</button></div>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Label</th><th>Key</th><th>Type</th><th>Required</th><th>List column</th><th></th></tr></thead>
        <tbody>
          <?php if (empty($fields[$k])): ?><tr><td colspan="6" class="center subtle" style="padding:28px">No custom fields yet.</td></tr><?php endif; ?>
          <?php foreach ($fields[$k] ?? [] as $f): ?>
            <tr><td style="font-weight:550"><?= e($f['label']) ?><?php if ($f['options']): ?><div class="xs subtle"><?= e(str_limit(implode(', ', $f['options']), 70)) ?></div><?php endif; ?></td>
              <td><code><?= e($f['field_key']) ?></code></td><td><?= e($types[$f['type']] ?? $f['type']) ?></td>
              <td><?= $f['is_required'] ? 'Yes' : '—' ?></td><td><?= $f['show_in_list'] ? 'Yes' : '—' ?></td>
              <td class="actions"><button class="btn btn-sm btn-ghost" data-modal-open="cf-<?= (int) $f['id'] ?>"><?= icon('pencil', 'sm') ?></button>
                <form class="inline-form" method="post" action="<?= e(url('/settings/custom-fields/' . $f['id'] . '/delete')) ?>" data-confirm="Delete the field “<?= e($f['label']) ?>”? Values already saved on records are kept in the database but will no longer be shown."><?= csrf_field() ?><button class="btn btn-sm btn-ghost"><?= icon('trash-2', 'sm') ?></button></form></td></tr>
            <?php ob_start(); ?><div class="modal-backdrop" id="cf-<?= (int) $f['id'] ?>"><div class="modal"><form method="post" action="<?= e(url('/settings/custom-fields/' . $f['id'])) ?>">
              <div class="modal-head"><h2>Edit field</h2><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
              <?= $fieldForm($f, $k) ?>
              <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
            </form></div></div><?php $modals .= ob_get_clean(); ?>
          <?php endforeach; ?>
        </tbody>
      </table></div>
    </div>
    <?= $modals ?>
    <div class="modal-backdrop" id="cf-new-<?= $k ?>"><div class="modal"><form method="post" action="<?= e(url('/settings/custom-fields')) ?>">
      <div class="modal-head"><h2>New <?= e(strtolower(rtrim($l, 's'))) ?> field</h2><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
      <?= $fieldForm(null, $k) ?>
      <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Add field</button></div>
    </form></div></div>
  </section>
<?php endforeach; ?>
</div>
<?php \App\Core\View::push('scripts'); ?>
<script>
document.querySelectorAll('[data-type-select]').forEach(function (s) {
  var sync = function () { document.querySelectorAll('.opt-' + s.dataset.typeSelect).forEach(function (el) { el.style.display = (s.value === 'select' || s.value === 'multiselect') ? '' : 'none'; }); };
  s.addEventListener('change', sync); sync();
});
</script>
<?php \App\Core\View::endPush(); ?>
