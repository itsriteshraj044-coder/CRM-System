<?php
/** Document templates list with one-click starter templates. @var array $templates @var array $existing */
use App\Services\Documents;

$starters = array_filter(Documents::STARTERS, fn ($s) => !in_array(mb_strtolower($s[0]), $existing, true));
?>
<link rel="stylesheet" href="<?= asset('css/documents.css') ?>">
<div class="page-head">
  <div><div class="breadcrumb"><a href="<?= e(url('/documents')) ?>">Documents</a> / Templates</div><h1>Document templates</h1><p>Reusable text with placeholders such as {{client_name}} and {{deal_value}}.</p></div>
  <div class="page-actions"><a class="btn btn-primary" href="<?= e(url('/documents/templates/create')) ?>"><?= icon('plus', 'sm') ?> New template</a></div>
</div>

<div class="card">
  <?php if ($templates || $request->str('q') !== ''): ?>
  <form method="get" class="filters">
    <input type="search" name="q" value="<?= e($request->str('q')) ?>" placeholder="Search templates…" class="grow" aria-label="Search">
    <button class="btn btn-sm" type="submit">Search</button>
  </form>
  <?php endif; ?>
  <?php if (!$templates): ?>
    <div class="empty"><?= icon('layout-template') ?><h3><?= $request->str('q') !== '' ? 'No templates found' : 'No templates yet' ?></h3>
      <p>Add a ready-made starter below with one click, then adjust it to your business.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Name</th><th>Category</th><th>Created by</th><th>Updated</th><th class="right">Actions</th></tr></thead>
    <tbody>
    <?php foreach ($templates as $t): ?>
      <tr>
        <td><a href="<?= e(url('/documents/templates/' . $t['id'] . '/edit')) ?>"><strong><?= e($t['name']) ?></strong></a></td>
        <td><?= e($t['category'] ?: '—') ?></td>
        <td><?= e($t['creator_name'] ?? '—') ?></td>
        <td class="nowrap"><?= e(time_ago($t['updated_at'])) ?></td>
        <td class="right nowrap">
          <?php if (can('documents.create')): ?><a class="btn btn-sm" href="<?= e(url('/documents/create', ['template_id' => $t['id']])) ?>"><?= icon('file-plus', 'sm') ?> Use</a><?php endif; ?>
          <a class="btn btn-sm btn-ghost" href="<?= e(url('/documents/templates/' . $t['id'] . '/edit')) ?>"><?= icon('pencil', 'sm') ?></a>
          <form method="post" action="<?= e(url('/documents/templates/' . $t['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete template &quot;<?= e($t['name']) ?>&quot;? Documents created from it are not affected."><?= csrf_field() ?><button class="btn btn-sm btn-ghost text-danger btn-icon" type="submit" aria-label="Delete"><?= icon('trash-2', 'sm') ?></button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php if ($starters): ?>
<div class="card"><div class="card-head"><h2>Starter templates</h2></div><div class="card-body">
  <div class="doc-starters" style="margin-top:0">
    <?php foreach ($starters as $key => [$sName, $sCat]): ?>
      <div class="doc-starter">
        <h4><?= e($sName) ?></h4>
        <p><?= e($sCat) ?></p>
        <form method="post" action="<?= e(url('/documents/templates/starter')) ?>"><?= csrf_field() ?><input type="hidden" name="key" value="<?= e($key) ?>"><button class="btn btn-sm" type="submit"><?= icon('plus', 'sm') ?> Add template</button></form>
      </div>
    <?php endforeach; ?>
  </div>
</div></div>
<?php endif; ?>
