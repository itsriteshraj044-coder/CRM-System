<?php
/** Create / edit a document template. @var array $tpl @var ?string $preview */
use App\Services\Documents;

$isEdit = !empty($tpl['id']);
$v = function (string $k) use ($tpl) { $o = old($k, null); return $o !== null ? $o : ($tpl[$k] ?? ''); };
?>
<link rel="stylesheet" href="<?= asset('css/documents.css') ?>">
<div class="page-head">
  <div><div class="breadcrumb"><a href="<?= e(url('/documents')) ?>">Documents</a> / <a href="<?= e(url('/documents/templates')) ?>">Templates</a> / <?= $isEdit ? e($tpl['name']) : 'New' ?></div><h1><?= e($title) ?></h1></div>
</div>
<form method="post" action="<?= e(url($isEdit ? '/documents/templates/' . $tpl['id'] : '/documents/templates')) ?>" novalidate>
  <?= csrf_field() ?>
  <div class="card"><div class="card-body">
    <div class="form-grid">
      <div class="field"><label class="req" for="t_name">Name</label><input id="t_name" name="name" value="<?= e($v('name')) ?>" maxlength="190" required><?= error_for('name') ?></div>
      <div class="field"><label for="t_cat">Category</label><input id="t_cat" name="category" value="<?= e($v('category')) ?>" maxlength="80" placeholder="Contract, Legal, Confirmation…"><?= error_for('category') ?></div>
    </div>
    <div class="field">
      <label class="req" for="tpl-body">Text</label>
      <div class="doc-chips" role="group" aria-label="Insert placeholder">
        <?php foreach (Documents::PLACEHOLDERS as $ph => $desc): ?><button type="button" class="doc-chip" data-insert="{{<?= e($ph) ?>}}" data-target="tpl-body" title="<?= e($desc) ?>">{{<?= e($ph) ?>}}</button><?php endforeach; ?>
      </div>
      <textarea id="tpl-body" name="body" class="doc-editor" maxlength="<?= Documents::MAX_BODY ?>" required><?= e($v('body')) ?></textarea><?= error_for('body') ?>
      <div class="doc-help mt-1">Formatting: <code># Heading</code> <code>## Section</code> <code>**bold**</code> <code>*italic*</code> <code>- bullet</code> <code>1. numbered</code> <code>---</code> line. HTML is shown as plain text.</div>
    </div>
  </div></div>
  <div class="flex" style="justify-content:flex-end;gap:10px">
    <a class="btn" href="<?= e(url('/documents/templates')) ?>">Cancel</a>
    <button class="btn btn-primary" type="submit"><?= icon('save', 'sm') ?> <?= $isEdit ? 'Save template' : 'Create template' ?></button>
  </div>
</form>

<?php if (!empty($preview)): ?>
<div class="card"><div class="card-head"><h2>Preview (saved version)</h2></div><div class="card-body">
  <div class="doc-paper" style="box-shadow:none;padding:24px"><div class="doc-body"><?= $preview /* escaped by DocMarkdown::render */ ?></div></div>
</div></div>
<?php endif; ?>
<script src="<?= asset('js/documents.js') ?>"></script>
