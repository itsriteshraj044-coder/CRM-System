<?php
/** @var array $cfg @var array $p @var array $columns @var array $filters @var array $owners @var App\Core\Request $request */
$m = $cfg['module'];
$canDelete = can($m . '.delete');
$canEdit = can($m . '.edit');
$bulk = $canDelete || $canEdit;
$sort = $request->str('sort');
$dir = $request->str('dir') === 'asc' ? 'asc' : 'desc';
?>
<div class="page-head">
  <div><h1><?= e($cfg['plural']) ?></h1><p><?= number_format($p['total']) ?> record<?= $p['total'] === 1 ? '' : 's' ?></p></div>
  <div class="page-actions">
    <?php if (can($m . '.export')): ?>
      <div class="dropdown">
        <button class="btn" data-dropdown><?= icon('download', 'sm') ?> Export</button>
        <div class="dropdown-menu">
          <a href="<?= e(url('/' . $m . '/export') . qs(['format' => 'csv', 'page' => null])) ?>"><?= icon('file-text', 'sm') ?> CSV</a>
          <a href="<?= e(url('/' . $m . '/export') . qs(['format' => 'xlsx', 'page' => null])) ?>"><?= icon('sheet', 'sm') ?> Excel</a>
        </div>
      </div>
    <?php endif; ?>
    <?php if ($m === 'contacts' && can('contacts.import')): ?>
      <button class="btn" data-modal-open="import-contacts"><?= icon('upload', 'sm') ?> Import</button>
    <?php endif; ?>
    <?php if (can($m . '.create')): ?>
      <a class="btn btn-primary" href="<?= e(url('/' . $m . '/create')) ?>"><?= icon('plus', 'sm') ?> New <?= e(strtolower($cfg['singular'])) ?></a>
    <?php endif; ?>
  </div>
</div>

<div class="card" data-bulk>
  <form method="get" class="filters">
    <input type="search" name="q" value="<?= e($request->str('q')) ?>" placeholder="Search <?= e(strtolower($cfg['plural'])) ?>…" class="grow">
    <?php foreach ($filters as $name => [$all, $opts]): ?>
      <select name="<?= e($name) ?>" data-autosubmit>
        <option value=""><?= e($all) ?></option>
        <?php foreach ($opts as $v => $l): ?><option value="<?= e($v) ?>" <?= selected($v, $request->str($name)) ?>><?= e($l) ?></option><?php endforeach; ?>
      </select>
    <?php endforeach; ?>
    <?php if (\App\Core\Auth::scope() !== 'own'): ?>
      <select name="owner_id" data-autosubmit>
        <option value="">All owners</option>
        <?php foreach ($owners as $o): ?><option value="<?= (int) $o['id'] ?>" <?= selected($o['id'], $request->str('owner_id')) ?>><?= e($o['name']) ?></option><?php endforeach; ?>
      </select>
    <?php endif; ?>
    <select name="sort" data-autosubmit>
      <?php foreach ($sortable as $s): ?><option value="<?= e($s) ?>" <?= selected($s, $sort ?: 'created') ?>>Sort: <?= e(ucfirst($s)) ?></option><?php endforeach; ?>
    </select>
    <select name="dir" data-autosubmit><option value="desc" <?= selected('desc', $dir) ?>>↓ Desc</option><option value="asc" <?= selected('asc', $dir) ?>>↑ Asc</option></select>
    <button class="btn btn-sm" type="submit"><?= icon('filter', 'sm') ?> Apply</button>
    <?php if ($request->query): ?><a class="btn btn-sm btn-ghost" href="<?= e(url('/' . $m)) ?>">Reset</a><?php endif; ?>
  </form>

  <?php if ($bulk): ?>
  <div class="bulk-bar">
    <strong><span class="bulk-count">0</span> selected</strong>
    <form method="post" action="<?= e(url('/' . $m . '/bulk')) ?>" class="flex flex-wrap" data-confirm="Apply this action to the selected records?">
      <?= csrf_field() ?>
      <select name="action" required>
        <?php if ($canEdit): ?><option value="assign">Change owner</option><?php endif; ?>
        <?php if ($canDelete): ?><option value="delete">Delete</option><?php endif; ?>
      </select>
      <select name="owner_id"><option value="">Owner…</option><?php foreach ($owners as $o): ?><option value="<?= (int) $o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?></select>
      <button class="btn btn-sm btn-primary" type="submit">Apply</button>
    </form>
  </div>
  <?php endif; ?>

  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon($cfg['icon']) ?><h3>No <?= e(strtolower($cfg['plural'])) ?> found</h3><p>Try adjusting your filters<?= can($m . '.create') ? ' or create a new one' : '' ?>.</p></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr>
        <?php if ($bulk): ?><th style="width:36px"><input type="checkbox" data-check-all aria-label="Select all"></th><?php endif; ?>
        <?php foreach (array_keys($columns) as $h): ?><th><?= e($h) ?></th><?php endforeach; ?>
        <th></th>
      </tr></thead>
      <tbody>
        <?php foreach ($p['data'] as $row): ?>
          <tr>
            <?php if ($bulk): ?><td><input type="checkbox" data-check value="<?= (int) $row['id'] ?>" aria-label="Select"></td><?php endif; ?>
            <?php foreach ($columns as $fn): ?><td><?= $fn($row) ?></td><?php endforeach; ?>
            <td class="actions">
              <a class="btn btn-xs btn-ghost" href="<?= e(url('/' . $m . '/' . $row['id'])) ?>">View</a>
              <?php if ($canEdit): ?><a class="btn btn-xs btn-ghost" href="<?= e(url('/' . $m . '/' . $row['id'] . '/edit')) ?>">Edit</a><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>

<?php if ($m === 'contacts' && can('contacts.import')): ?>
<div class="modal-backdrop" id="import-contacts"><div class="modal"><form method="post" action="<?= e(url('/contacts/import')) ?>" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>Import contacts (CSV)</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <p class="small muted">Columns recognised: first_name, last_name, email, phone, mobile, job_title, company, category, city, state, country, postal_code. Existing contacts with the same email are skipped.</p>
    <input type="file" name="file" accept=".csv,text/csv" required>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Import</button></div>
</form></div></div>
<?php endif; ?>
