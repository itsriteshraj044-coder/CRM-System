<?php
/** @var string $entity  @var array $values */
$fields = \App\Services\CustomFields::for($entity);
$values = $values ?? [];
$oldCustom = old('custom', []);
if (!$fields) {
    return;
}
?>
<div class="form-grid">
<?php foreach ($fields as $f):
    $k = $f['field_key'];
    $v = is_array($oldCustom) && array_key_exists($k, $oldCustom) ? $oldCustom[$k] : ($values[$k] ?? '');
    $name = 'custom[' . e($k) . ']';
    $id = 'cf_' . e($k);
    $wide = in_array($f['type'], ['textarea', 'multiselect'], true);
?>
  <div class="field <?= $wide ? 'span-2' : '' ?>">
    <?php if ($f['type'] === 'checkbox'): ?>
      <label class="check" style="margin-top:28px"><input type="hidden" name="<?= $name ?>" value="0"><input type="checkbox" id="<?= $id ?>" name="<?= $name ?>" value="1" <?= checked($v) ?>> <?= e($f['label']) ?></label>
    <?php else: ?>
      <label for="<?= $id ?>" class="<?= $f['is_required'] ? 'req' : '' ?>"><?= e($f['label']) ?></label>
      <?php if ($f['type'] === 'textarea'): ?>
        <textarea id="<?= $id ?>" name="<?= $name ?>" placeholder="<?= e($f['placeholder']) ?>"><?= e(is_array($v) ? '' : $v) ?></textarea>
      <?php elseif ($f['type'] === 'select'): ?>
        <select id="<?= $id ?>" name="<?= $name ?>"><option value="">—</option>
          <?php foreach ($f['options'] as $o): ?><option value="<?= e($o) ?>" <?= selected($o, $v) ?>><?= e($o) ?></option><?php endforeach; ?>
        </select>
      <?php elseif ($f['type'] === 'multiselect'): ?>
        <input type="hidden" name="<?= $name ?>[]" value="">
        <div class="flex flex-wrap gap-sm">
          <?php foreach ($f['options'] as $o): ?>
            <label class="check pill" style="margin:0;padding:5px 10px"><input type="checkbox" name="<?= $name ?>[]" value="<?= e($o) ?>" <?= in_array($o, (array) $v, true) ? 'checked' : '' ?>> <?= e($o) ?></label>
          <?php endforeach; ?>
        </div>
      <?php else:
          $type = ['number' => 'number', 'currency' => 'number', 'email' => 'email', 'phone' => 'tel', 'date' => 'date', 'url' => 'url'][$f['type']] ?? 'text'; ?>
        <input type="<?= $type ?>" id="<?= $id ?>" name="<?= $name ?>" value="<?= e(is_array($v) ? '' : $v) ?>" <?= $type === 'number' ? 'step="any"' : '' ?> placeholder="<?= e($f['placeholder']) ?>">
      <?php endif; ?>
    <?php endif; ?>
    <?= error_for('custom.' . $k) ?>
  </div>
<?php endforeach; ?>
</div>
