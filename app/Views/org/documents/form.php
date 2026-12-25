<?php
/** Create / edit a draft document. @var array $doc @var array $templates @var array $customers ... */
use App\Services\Documents;

$isEdit = !empty($doc['id']);
$v = function (string $k, $default = '') use ($doc) { $o = old($k, null); return $o !== null ? $o : ($doc[$k] ?? $default); };
$back = $isEdit ? '/documents/' . $doc['id'] : '/documents';
$select = function (string $name, string $label, array $opts, callable $text) use ($v) { ?>
  <div class="field"><label for="f_<?= e($name) ?>"><?= e($label) ?></label>
    <select id="f_<?= e($name) ?>" name="<?= e($name) ?>"><option value="">—</option>
      <?php foreach ($opts as $id => $o): ?><option value="<?= (int) $id ?>" <?= selected($id, $v($name)) ?>><?= e($text($o)) ?></option><?php endforeach; ?>
    </select><?= error_for($name) ?></div>
<?php };
?>
<link rel="stylesheet" href="<?= asset('css/documents.css') ?>">
<div class="page-head">
  <div><div class="breadcrumb"><a href="<?= e(url('/documents')) ?>">Documents</a> / <?= $isEdit ? e($doc['number']) : 'New' ?></div><h1><?= e($title) ?></h1></div>
</div>

<?php if (!$isEdit && $templates): ?>
<form method="get" action="<?= e(url('/documents/create')) ?>" class="card"><div class="card-body flex flex-wrap" style="align-items:flex-end;gap:12px">
  <?php foreach (['customer_id', 'contact_id', 'company_id', 'deal_id'] as $k): if (!empty($doc[$k])): ?><input type="hidden" name="<?= $k ?>" value="<?= (int) $doc[$k] ?>"><?php endif; endforeach; ?>
  <div class="field" style="flex:1;min-width:220px;margin:0"><label for="tpl-pick">Start from a template</label>
    <select id="tpl-pick" name="template_id" data-autosubmit>
      <option value="">— Blank document —</option>
      <?php foreach ($templates as $t): ?><option value="<?= (int) $t['id'] ?>" <?= selected($t['id'], $doc['template_id'] ?? '') ?>><?= e($t['name'] . ($t['category'] ? ' · ' . $t['category'] : '')) ?></option><?php endforeach; ?>
    </select></div>
  <button class="btn" type="submit">Load template</button>
  <span class="xs subtle">Loading a template replaces the text below.</span>
</div></form>
<?php endif; ?>

<form method="post" action="<?= e(url($isEdit ? '/documents/' . $doc['id'] : '/documents')) ?>" novalidate>
  <?= csrf_field() ?>
  <?php if (!$isEdit && !empty($doc['template_id'])): ?><input type="hidden" name="template_id" value="<?= (int) $doc['template_id'] ?>"><?php endif; ?>

  <div class="card"><div class="card-head"><h2>Document</h2></div><div class="card-body">
    <div class="field"><label class="req" for="f_title">Title</label><input id="f_title" name="title" value="<?= e($v('title')) ?>" maxlength="190" required placeholder="e.g. Service Agreement"><?= error_for('title') ?></div>
    <div class="field">
      <label class="req" for="doc-body">Text</label>
      <div class="doc-chips" role="group" aria-label="Insert placeholder">
        <?php foreach (Documents::PLACEHOLDERS as $ph => $desc): ?><button type="button" class="doc-chip" data-insert="{{<?= e($ph) ?>}}" data-target="doc-body" title="<?= e($desc) ?>">{{<?= e($ph) ?>}}</button><?php endforeach; ?>
      </div>
      <textarea id="doc-body" name="body" class="doc-editor" maxlength="<?= Documents::MAX_BODY ?>" required><?= e($v('body')) ?></textarea><?= error_for('body') ?>
      <div class="doc-help mt-1">Formatting: <code># Heading</code> <code>## Section</code> <code>**bold**</code> <code>*italic*</code> <code>- bullet</code> <code>1. numbered</code> <code>---</code> line. HTML is shown as plain text. Placeholders are filled in from the client, deal and owner when you send, and the text is then locked.</div>
    </div>
  </div></div>

  <div class="card"><div class="card-head"><h2>Client &amp; signer</h2></div><div class="card-body">
    <div class="form-grid">
      <?php if ($customers): $select('customer_id', 'Customer', $customers, fn ($o) => $o['name']); endif; ?>
      <?php if ($contacts): $select('contact_id', 'Contact', $contacts, fn ($o) => $o['name']); endif; ?>
      <?php if ($companies): $select('company_id', 'Company', $companies, fn ($o) => $o['name']); endif; ?>
      <?php if ($deals): $select('deal_id', 'Deal', $deals, fn ($o) => $o['title']); endif; ?>
      <div class="field"><label for="f_signer_name">Signer name</label><input id="f_signer_name" name="signer_name" value="<?= e($v('signer_name')) ?>" maxlength="120" placeholder="Defaults to the contact / customer"><?= error_for('signer_name') ?></div>
      <div class="field"><label for="f_signer_email">Signer email</label><input id="f_signer_email" type="email" name="signer_email" value="<?= e($v('signer_email')) ?>" maxlength="190" placeholder="Defaults to the contact / customer email"><?= error_for('signer_email') ?></div>
      <?php if ($canPickOwner): ?>
      <div class="field"><label for="f_owner_id">Owner</label>
        <select id="f_owner_id" name="owner_id"><?php foreach ($owners as $id => $name): ?><option value="<?= (int) $id ?>" <?= selected($id, $v('owner_id')) ?>><?= e($name) ?></option><?php endforeach; ?></select><?= error_for('owner_id') ?></div>
      <?php endif; ?>
    </div>
  </div></div>

  <div class="flex" style="justify-content:flex-end;gap:10px">
    <a class="btn" href="<?= e(url($back)) ?>">Cancel</a>
    <button class="btn btn-primary" type="submit"><?= icon('save', 'sm') ?> <?= $isEdit ? 'Save changes' : 'Create draft' ?></button>
  </div>
</form>
<script src="<?= asset('js/documents.js') ?>"></script>
