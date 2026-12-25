<?php
/** @var array $t template (empty for new) @var string $orgName */
use App\Services\Campaigns;

$isEdit = !empty($t['id']);
$v = fn (string $k, $d = '') => old($k, $t[$k] ?? $d);
$channel = (string) $v('channel', 'email');
$wa = old('wa_template', Campaigns::waTemplateOf($t));
$wa = is_array($wa) ? $wa : [];
$waParams = $wa['params'] ?? [];
$waParams = is_string($waParams) ? (preg_split('/\r?\n/', $waParams) ?: []) : array_filter((array) $waParams, 'is_scalar');
?>
<style>
  .cmp-ph { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
  .cmp-ph button { border: 1px dashed var(--border-strong); background: var(--surface); color: var(--text-2); border-radius: 999px; padding: 3px 10px; font-size: 12px; font-weight: 600; cursor: pointer; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
  .cmp-ph button:hover { border-color: var(--ink); color: var(--text); }
  .cmp-preview { border-radius: var(--radius-md); background: var(--surface); padding: 16px 18px; }
  .cmp-preview .subj { font-weight: 700; margin-bottom: 8px; }
  .cmp-preview .body { white-space: pre-wrap; word-break: break-word; font-size: 13.5px; line-height: 1.55; }
  .cmp-preview .foot { margin-top: 14px; font-size: 11.5px; color: var(--text-3); }
</style>

<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/campaigns/templates')) ?>">Message templates</a> <?= icon('chevron-right', 'sm') ?> <?= $isEdit ? e($t['name']) : 'New' ?></div>
    <h1><?= $isEdit ? 'Edit template' : 'New template' ?></h1>
  </div>
</div>

<form method="post" action="<?= e($isEdit ? url('/campaigns/templates/' . $t['id']) : url('/campaigns/templates')) ?>" id="tpl-form" novalidate>
  <?= csrf_field() ?>
  <div class="grid grid-sidebar">
    <div class="card">
      <div class="card-head"><h2>Template</h2></div>
      <div class="card-body">
        <div class="form-grid">
          <div class="field"><label for="name">Name</label><input id="name" name="name" maxlength="190" required value="<?= e($v('name')) ?>" placeholder="e.g. Welcome offer" autofocus><?= error_for('name') ?></div>
          <div class="field"><label for="channel">Channel</label>
            <select id="channel" name="channel"><?php foreach (Campaigns::CHANNELS as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $channel) ?>><?= e($label) ?></option><?php endforeach; ?></select><?= error_for('channel') ?></div>
        </div>
        <div class="field" data-channel-only="email"><label for="subject">Subject</label><input id="subject" name="subject" maxlength="255" value="<?= e($v('subject')) ?>" placeholder="Hi {{first_name}}, …"><?= error_for('subject') ?></div>
        <div data-channel-only="whatsapp">
          <div class="form-grid">
            <div class="field"><label for="wa-name">Approved WhatsApp template <span class="subtle small">(optional)</span></label><input id="wa-name" name="wa_template[name]" maxlength="512" pattern="[a-z0-9_]+" value="<?= e((string) ($wa['name'] ?? '')) ?>" placeholder="e.g. follow_up_reminder"></div>
            <div class="field"><label for="wa-lang">Language code</label><input id="wa-lang" name="wa_template[language]" maxlength="10" value="<?= e((string) ($wa['language'] ?? 'en_US')) ?>" placeholder="en_US"></div>
          </div>
          <div class="field"><label for="wa-params">Body parameters, one per line ({{1}}, {{2}} … in order)</label>
            <textarea id="wa-params" name="wa_template[params]" rows="3" maxlength="20000" placeholder="{{first_name}}&#10;20% off"><?= e(implode("\n", $waParams)) ?></textarea>
            <div class="field-help">When a template name is set, campaigns using this template send the approved WhatsApp template (reaches people outside the 24h window); the message below is then optional.</div>
            <?= error_for('wa_template') ?>
          </div>
        </div>
        <div class="field"><label for="body">Message</label>
          <textarea id="body" name="body" rows="12" maxlength="20000"><?= e($v('body')) ?></textarea><?= error_for('body') ?>
          <div class="cmp-ph" aria-label="Insert placeholder">
            <?php foreach (array_keys(Campaigns::PLACEHOLDERS) as $ph): ?><button type="button" data-ph="<?= e($ph) ?>">{{<?= e($ph) ?>}}</button><?php endforeach; ?>
          </div>
          <div class="field-help">Plain text. Placeholders are replaced per recipient; empty values (e.g. no city) become blank.</div>
        </div>
        <div class="form-actions">
          <a class="btn" href="<?= e(url('/campaigns/templates')) ?>">Cancel</a>
          <button class="btn btn-primary" type="submit"><?= icon('save', 'sm') ?> <?= $isEdit ? 'Save changes' : 'Save template' ?></button>
        </div>
      </div>
    </div>
    <aside class="stack">
      <div class="card">
        <div class="card-head"><h2>Live preview</h2><span class="xs subtle">Sample data</span></div>
        <div class="card-body">
          <div class="cmp-preview">
            <div class="subj" id="pv-subject" data-channel-only="email"></div>
            <div class="body" id="pv-body"></div>
            <div class="foot" data-channel-only="email">Unsubscribe from marketing emails</div>
          </div>
          <dl class="kv mt-2 small">
            <?php foreach (['org_name' => $orgName] + Campaigns::PLACEHOLDERS as $k => $sample): ?><dt>{{<?= e($k) ?>}}</dt><dd><?= e($sample) ?></dd><?php endforeach; ?>
          </dl>
        </div>
      </div>
    </aside>
  </div>
</form>

<script>
(function () {
  const form = document.getElementById('tpl-form');
  if (!form) return;
  const SAMPLE = <?= json_encode(['org_name' => $orgName] + Campaigns::PLACEHOLDERS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  const channel = form.querySelector('#channel'), subject = form.querySelector('#subject'), body = form.querySelector('#body');
  const render = t => String(t || '').replace(/\{\{\s*([a-z_]+)\s*\}\}/g, (m, k) => Object.prototype.hasOwnProperty.call(SAMPLE, k) ? SAMPLE[k] : m);
  function preview() {
    document.getElementById('pv-subject').textContent = render(subject.value) || '(no subject)';
    document.getElementById('pv-body').textContent = render(body.value) || 'Your message preview appears here.';
  }
  function applyChannel() {
    document.querySelectorAll('[data-channel-only]').forEach(el => el.classList.toggle('hidden', el.dataset.channelOnly !== channel.value));
  }
  let lastField = body;
  subject.addEventListener('focus', () => { lastField = subject; });
  body.addEventListener('focus', () => { lastField = body; });
  form.querySelectorAll('[data-ph]').forEach(b => b.addEventListener('click', () => {
    const target = lastField === subject && channel.value === 'email' ? subject : body;
    const token = '{{' + b.dataset.ph + '}}';
    const s = target.selectionStart ?? target.value.length, e = target.selectionEnd ?? target.value.length;
    target.value = target.value.slice(0, s) + token + target.value.slice(e);
    target.focus(); target.selectionStart = target.selectionEnd = s + token.length;
    preview();
  }));
  subject.addEventListener('input', preview); body.addEventListener('input', preview);
  channel.addEventListener('change', applyChannel);
  applyChannel(); preview();
})();
</script>
