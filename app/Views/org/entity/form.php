<?php
/** @var array $cfg @var array $fields @var array $record @var string $action */
$isEdit = !empty($record['id']);
$val = function (string $k) use ($record) {
    $o = old($k, null);
    return $o !== null ? $o : ($record[$k] ?? '');
};
$back = $isEdit ? '/' . $cfg['module'] . '/' . $record['id'] : '/' . $cfg['module'];
?>
<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/' . $cfg['module'])) ?>"><?= e($cfg['plural']) ?></a> / <?= $isEdit ? 'Edit' : 'New' ?></div>
    <h1><?= e($title) ?></h1>
  </div>
</div>
<form method="post" action="<?= e(url($action)) ?>" novalidate>
  <?= csrf_field() ?>
  <div class="card">
    <div class="card-head"><h2>Details</h2></div>
    <div class="card-body">
      <div class="form-grid">
        <?php foreach ($fields as $k => $f):
            $type = $f['type'] ?? 'text';
            $req = str_contains($f['rules'] ?? '', 'required'); ?>
          <div class="field <?= ($f['span'] ?? 1) === 2 ? 'span-2' : '' ?>">
            <?php if ($type === 'checkbox'): ?>
              <label class="check"><input type="checkbox" name="<?= e($k) ?>" value="1" <?= checked($val($k)) ?>> <?= e($f['label']) ?></label>
            <?php else: ?>
              <label for="f_<?= e($k) ?>" class="<?= $req ? 'req' : '' ?>"><?= e($f['label']) ?></label>
              <?php if ($type === 'select'): ?>
                <select id="f_<?= e($k) ?>" name="<?= e($k) ?>">
                  <?php if (empty($f['noblank'])): ?><option value="">—</option><?php endif; ?>
                  <?php foreach ($f['options'] ?? [] as $ov => $ol): ?><option value="<?= e($ov) ?>" <?= selected($ov, $val($k)) ?>><?= e($ol) ?></option><?php endforeach; ?>
                </select>
              <?php elseif ($type === 'textarea'): ?>
                <textarea id="f_<?= e($k) ?>" name="<?= e($k) ?>"><?= e($val($k)) ?></textarea>
              <?php else: ?>
                <input type="<?= e($type) ?>" id="f_<?= e($k) ?>" name="<?= e($k) ?>" value="<?= e($val($k)) ?>" <?= $type === 'number' ? 'step="any"' : '' ?> <?= $req ? 'required' : '' ?>>
              <?php endif; ?>
            <?php endif; ?>
            <?php if (!empty($f['help'])): ?><div class="field-help"><?= e($f['help']) ?></div><?php endif; ?>
            <?= error_for($k) ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <?php if (\App\Services\CustomFields::for($cfg['type'])): ?>
  <div class="card">
    <div class="card-head"><h2>Additional information</h2></div>
    <div class="card-body"><?= \App\Core\View::partial('partials/custom_fields', ['entity' => $cfg['type'], 'values' => $record['custom'] ?? []]) ?></div>
  </div>
  <?php endif; ?>
  <div class="form-actions mt-2">
    <a href="<?= e(url($back)) ?>" class="btn">Cancel</a>
    <button type="submit" class="btn btn-primary"><?= $isEdit ? 'Save changes' : 'Create ' . e(strtolower($cfg['singular'])) ?></button>
  </div>
</form>
