<?php
$isEdit = !empty($tpl['id']);
$cfgText = old('config', $json);
$preview = json_decode((string) $cfgText, true) ?: [];
?>
<div class="breadcrumb"><a href="<?= e(url('/admin/templates')) ?>">Industry templates</a> / <?= $isEdit ? e($tpl['name']) : 'New' ?></div>
<div class="page-head"><div><h1><?= $isEdit ? 'Edit template' : 'New template' ?></h1><?php if (!empty($tpl['is_system'])): ?><p>Built-in template — edits apply the next time it is applied to an organization.</p><?php endif; ?></div></div>
<form method="post" action="<?= e(url($isEdit ? '/admin/templates/' . $tpl['id'] : '/admin/templates')) ?>">
  <?= csrf_field() ?>
  <div class="grid grid-sidebar">
    <div class="stack">
      <div class="card"><div class="card-body">
        <div class="form-grid">
          <div class="field"><label class="req">Name</label><input name="name" value="<?= e(old('name', $tpl['name'])) ?>" required><?= error_for('name') ?></div>
          <div class="field"><label class="req">Slug</label><input name="slug" value="<?= e(old('slug', $tpl['slug'])) ?>" required><?= error_for('slug') ?></div>
          <div class="field span-2"><label>Description</label><input name="description" value="<?= e(old('description', $tpl['description'])) ?>"></div>
          <div class="field"><label>Icon (Lucide name)</label><input name="icon" value="<?= e(old('icon', $tpl['icon'])) ?>" placeholder="building-2"><?= error_for('icon') ?></div>
          <div class="field"><label>&nbsp;</label><label class="switch"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" <?= checked(old('is_active', $tpl['is_active'] ?? 1)) ?>><span class="track"></span> Active</label></div>
        </div>
      </div></div>
      <div class="card">
        <div class="card-head"><h2>Configuration (JSON)</h2><button type="button" class="btn btn-sm" id="fmt-json"><?= icon('wand-2', 'sm') ?> Format & check</button></div>
        <div class="card-body">
          <textarea name="config" id="config" spellcheck="false" style="min-height:520px;font-family:ui-monospace,Consolas,monospace;font-size:12.5px;line-height:1.45;tab-size:2"><?= e($cfgText) ?></textarea>
          <div id="json-status" class="field-help"></div>
          <?= error_for('config') ?>
        </div>
      </div>
    </div>
    <div class="stack">
      <div class="card"><div class="card-head"><h2>Structure reference</h2></div><div class="card-body small">
        <dl class="kv" style="grid-template-columns:110px 1fr">
          <dt>statuses</dt><dd><code>["Name","#hex",{"default":true}]</code> flags: default / won / lost</dd>
          <dt>sources</dt><dd><code>["Website","Referral"]</code></dd>
          <dt>pipelines</dt><dd><code>{"name":"Sales","stages":[["Lead",10],["Won",100,"won"]]}</code></dd>
          <dt>custom_fields</dt><dd><code>{"lead":[["Budget","budget","currency"]]}</code> entities: lead, contact, company, customer, deal; types: <?= e(implode(', ', array_keys(\App\Services\CustomFields::TYPES))) ?></dd>
          <dt>products</dt><dd><code>[["SEO","Services"]]</code></dd>
          <dt>widgets</dt><dd><?= e(implode(', ', array_keys(\App\Services\DashboardWidgets::WIDGETS))) ?></dd>
          <dt>workflows</dt><dd><code>{"name","trigger","trigger_config","conditions","actions":[{"type":...}]}</code>. Use <code>status:won</code> / <code>status:&lt;slug&gt;</code> to reference statuses.</dd>
        </dl>
      </div></div>
      <div class="card"><div class="card-head"><h2>Preview</h2></div><div class="card-body small">
        <?php if (!empty($preview['statuses'])): ?><div class="mb-1"><strong>Statuses</strong><div class="flex flex-wrap gap-sm mt-1"><?php foreach ($preview['statuses'] as $s): if (is_array($s)): ?><?= badge((string) ($s[0] ?? ''), (string) ($s[1] ?? '#64748b')) ?><?php endif; endforeach; ?></div></div><?php endif; ?>
        <?php foreach ((array) ($preview['pipelines'] ?? []) as $p): if (!is_array($p)) continue; ?>
          <div class="mb-1"><strong><?= e($p['name'] ?? 'Pipeline') ?></strong><div class="subtle"><?= e(implode(' → ', array_map(fn ($s) => is_array($s) ? ($s[0] ?? '') . ' (' . ($s[1] ?? 0) . '%)' : '', (array) ($p['stages'] ?? [])))) ?></div></div>
        <?php endforeach; ?>
        <?php foreach ((array) ($preview['custom_fields'] ?? []) as $ent => $fs): ?>
          <div class="mb-1"><strong><?= e(ucfirst((string) $ent)) ?> fields</strong><div class="subtle"><?= e(implode(', ', array_map(fn ($f) => is_array($f) ? ($f[0] ?? '') . ' [' . ($f[2] ?? '') . ']' : '', (array) $fs))) ?: '—' ?></div></div>
        <?php endforeach; ?>
        <?php if (!empty($preview['workflows'])): ?><div><strong>Workflows</strong><ul style="padding-left:18px;margin:4px 0 0"><?php foreach ($preview['workflows'] as $w): ?><li><?= e(is_array($w) ? ($w['name'] ?? '') : '') ?></li><?php endforeach; ?></ul></div><?php endif; ?>
      </div></div>
      <button class="btn btn-primary w-full btn-lg" type="submit"><?= $isEdit ? 'Save template' : 'Create template' ?></button>
    </div>
  </div>
</form>
<?php \App\Core\View::push('scripts'); ?>
<script>
(function () {
  var ta = document.getElementById('config'), st = document.getElementById('json-status');
  function check(format) {
    try { var o = JSON.parse(ta.value); if (format) ta.value = JSON.stringify(o, null, 2); st.textContent = '✓ Valid JSON'; st.style.color = 'var(--success)'; }
    catch (e) { st.textContent = '✗ ' + e.message; st.style.color = 'var(--danger)'; }
  }
  document.getElementById('fmt-json').addEventListener('click', function () { check(true); });
  ta.addEventListener('input', function () { check(false); });
  ta.addEventListener('keydown', function (e) { if (e.key === 'Tab') { e.preventDefault(); var s = ta.selectionStart; ta.value = ta.value.slice(0, s) + '  ' + ta.value.slice(ta.selectionEnd); ta.selectionStart = ta.selectionEnd = s + 2; } });
})();
</script>
<?php \App\Core\View::endPush(); ?>
