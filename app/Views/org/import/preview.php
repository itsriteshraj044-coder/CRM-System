<div class="page-head">
  <div><div class="breadcrumb"><a href="<?= e(url('/leads')) ?>">Leads</a> / <a href="<?= e(url('/leads/import')) ?>">Import</a> / Mapping</div>
    <h1>Map columns</h1><p><?= number_format($total) ?> row(s) found<?= $remaining !== null ? ' · your plan allows ' . number_format($remaining) . ' more lead(s)' : '' ?>.</p></div>
</div>
<form method="post" action="<?= e(url('/leads/import')) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="token" value="<?= e($token) ?>">
  <div class="card">
    <div class="card-head"><h2>Column mapping</h2><span class="small subtle">Preview of the first <?= count($sample) ?> rows</span></div>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><?php foreach ($headers as $i => $h): ?>
        <th style="min-width:170px;text-transform:none;letter-spacing:0">
          <div style="margin-bottom:6px;color:var(--text)"><?= e($h) ?></div>
          <select name="mapping[<?= $i ?>]" style="height:32px">
            <option value="">— Ignore —</option>
            <optgroup label="Lead fields"><?php foreach ($fields as $k => $l): ?><option value="<?= e($k) ?>" <?= selected($k, $mapping[$i]) ?>><?= e($l) ?></option><?php endforeach; ?></optgroup>
            <?php if ($custom): ?><optgroup label="Custom fields"><?php foreach ($custom as $k => $l): ?><option value="custom.<?= e($k) ?>" <?= selected('custom.' . $k, $mapping[$i]) ?>><?= e($l) ?></option><?php endforeach; ?></optgroup><?php endif; ?>
          </select>
        </th><?php endforeach; ?></tr></thead>
      <tbody><?php foreach ($sample as $row): ?><tr><?php foreach ($headers as $i => $h): ?><td class="small"><?= e(str_limit((string) ($row[$i] ?? ''), 40)) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
    </table></div>
  </div>
  <div class="card"><div class="card-head"><h2>Options</h2></div><div class="card-body"><div class="form-grid">
    <div class="field"><label>When a lead with the same email or phone exists</label>
      <select name="dedupe"><option value="skip">Skip the row</option><option value="update">Update the existing lead</option><option value="create">Create anyway (allow duplicates)</option></select></div>
    <div class="field"><label>Default source</label><select name="source_id"><?php foreach ($sources as $id => $n): ?><option value="<?= (int) $id ?>" <?= selected($id, $defaultSource) ?>><?= e($n) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Default status</label><select name="status_id"><?php foreach ($statuses as $id => $n): ?><option value="<?= (int) $id ?>" <?= selected($id, $defaultStatus) ?>><?= e($n) ?></option><?php endforeach; ?></select></div>
    <?php if (can('leads.assign')): ?>
    <div class="field"><label class="check" style="margin-top:28px"><input type="checkbox" name="auto_assign" value="1"> Auto-assign imported leads using assignment rules</label></div>
    <?php endif; ?>
  </div></div></div>
  <div class="form-actions mt-2"><a class="btn" href="<?= e(url('/leads/import')) ?>">Start over</a><button class="btn btn-primary" type="submit"><?= icon('upload', 'sm') ?> Import <?= number_format($total) ?> row(s)</button></div>
</form>
