<?php
/**
 * Campaign builder (create + edit). @var array $campaign @var array $channels @var array $entities @var array $templates
 * @var array $statuses @var array $sources @var array $users
 */
use App\Services\Campaigns;

$c = $campaign;
$isEdit = !empty($c['id']);
$v = fn (string $k, $d = '') => old($k, $c[$k] ?? $d);
$aud = old('audience', $c['audience'] ?? []);
$aud = is_array($aud) ? $aud : [];
$av = fn (string $k) => is_scalar($aud[$k] ?? null) ? (string) $aud[$k] : '';
$entity = isset($entities[$av('entity')]) ? $av('entity') : (string) array_key_first($entities);
$channel = (string) $v('channel', array_key_first($channels));
$action = $isEdit ? url('/campaigns/' . $c['id']) : url('/campaigns');
// WhatsApp approved template (wa_template) vs free text, and the SMS opt-out suffix switch.
$wa = old('wa_template', Campaigns::waTemplateOf($c));
$wa = is_array($wa) ? $wa : [];
$waMode = (string) old('wa_mode', !empty($wa['name']) ? 'template' : 'text');
$waParams = array_values(array_filter(is_array($wa['params'] ?? null) ? $wa['params'] : [], 'is_scalar'));
$smsSuffix = (string) old('sms_optout_suffix', (string) ($c['sms_optout_suffix'] ?? 1)) !== '0';
?>
<style>
  .cmp-ph { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
  .cmp-ph button { border: 1px dashed var(--border-strong); background: var(--surface); color: var(--text-2); border-radius: 999px; padding: 3px 10px; font-size: 12px; font-weight: 600; cursor: pointer; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
  .cmp-ph button:hover { border-color: var(--ink); color: var(--text); }
  .cmp-entities { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 10px; margin-bottom: 16px; }
  .cmp-entities label { display: flex; align-items: center; gap: 10px; padding: 12px 14px; border-radius: var(--radius-sm); background: var(--surface); border: 1.5px solid transparent; cursor: pointer; font-weight: 650; }
  .cmp-entities input { accent-color: var(--ink); }
  .cmp-entities label:has(input:checked) { border-color: var(--ink); }
  .cmp-count { font-size: clamp(38px, 3.4vw, 52px); font-weight: 500; letter-spacing: -.045em; line-height: 1; }
  .cmp-count-rows { display: grid; gap: 6px; margin-top: 14px; font-size: 13px; }
  .cmp-count-rows div { display: flex; justify-content: space-between; gap: 10px; }
  .cmp-count-rows span:last-child { font-weight: 700; }
  .cmp-preview { border-radius: var(--radius-md); background: var(--surface); padding: 16px 18px; }
  .cmp-preview .subj { font-weight: 700; margin-bottom: 8px; }
  .cmp-preview .body { white-space: pre-wrap; word-break: break-word; font-size: 13.5px; line-height: 1.55; }
  .cmp-preview .foot { margin-top: 14px; font-size: 11.5px; color: var(--text-3); }
  .cmp-aside { position: sticky; top: calc(var(--topbar-h) + 12px); }
  [data-entities].hidden { display: none; }
  .wa-modes { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 10px; margin-bottom: 12px; }
  .wa-modes label { display: flex; gap: 10px; align-items: flex-start; padding: 12px 14px; border-radius: var(--radius-sm); background: var(--surface); border: 1.5px solid transparent; cursor: pointer; font-weight: 650; }
  .wa-modes label:has(input:checked) { border-color: var(--ink); }
  .wa-modes small { display: block; font-weight: 500; color: var(--text-3); }
  .wa-param { display: flex; gap: 8px; align-items: center; margin-bottom: 6px; }
  .wa-param span { min-width: 34px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; color: var(--text-3); }
</style>

<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/campaigns')) ?>">Campaigns</a> <?= icon('chevron-right', 'sm') ?> <?= $isEdit ? e($c['name']) : 'New' ?></div>
    <h1><?= $isEdit ? 'Edit campaign' : 'New campaign' ?></h1>
    <?php if ($isEdit && ($c['status'] ?? '') === 'scheduled'): ?><p class="text-warning small">Saving changes moves this scheduled campaign back to draft.</p><?php endif; ?>
  </div>
</div>

<?php if (!$channels): ?>
  <div class="alert alert-warning"><?= icon('alert-triangle') ?><div>No messaging channel (Email, WhatsApp, SMS) is enabled for your organization, so campaigns cannot be sent.</div></div>
<?php endif; ?>

<form method="post" action="<?= e($action) ?>" id="cmp-form" novalidate data-audience-url="<?= e(url('/campaigns/audience')) ?>">
  <?= csrf_field() ?>
  <div class="grid grid-sidebar">
    <div class="stack">
      <div class="card">
        <div class="card-head"><h2>Message</h2></div>
        <div class="card-body">
          <div class="form-grid">
            <div class="field span-2"><label for="name">Campaign name</label><input id="name" name="name" maxlength="190" required value="<?= e($v('name')) ?>" placeholder="e.g. Diwali offer — warm leads" autofocus><?= error_for('name') ?></div>
            <div class="field"><label for="channel">Channel</label>
              <select id="channel" name="channel"><?php foreach ($channels as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $channel) ?>><?= e($label) ?></option><?php endforeach; ?></select><?= error_for('channel') ?></div>
            <div class="field"><label for="template_id">Template</label>
              <select id="template_id" name="template_id"><option value="">— Custom message —</option>
                <?php foreach ($templates as $t): ?><option value="<?= (int) $t['id'] ?>" data-channel="<?= e($t['channel']) ?>" <?= selected($t['id'], $v('template_id')) ?>><?= e($t['name']) ?> (<?= e(Campaigns::CHANNELS[$t['channel']]) ?>)</option><?php endforeach; ?>
              </select><?= error_for('template_id') ?>
              <div class="field-help">Picking a template copies its message below; you can still adjust it.</div></div>
          </div>
          <div class="field" data-channel-only="email"><label for="subject">Subject</label><input id="subject" name="subject" maxlength="255" value="<?= e($v('subject')) ?>" placeholder="Hi {{first_name}}, a special offer for you"><?= error_for('subject') ?></div>
          <div class="field" data-channel-only="whatsapp">
            <label>WhatsApp message type</label>
            <div class="wa-modes" role="radiogroup" aria-label="WhatsApp message type">
              <label><input type="radio" name="wa_mode" value="template" <?= $waMode === 'template' ? 'checked' : '' ?>><span>Approved template<small>Reaches everyone with consent. Must be approved in WhatsApp Manager.</small></span></label>
              <label><input type="radio" name="wa_mode" value="text" <?= $waMode !== 'template' ? 'checked' : '' ?>><span>Free text<small>Only reaches people who messaged you in the last 24h.</small></span></label>
            </div>
            <div id="wa-template-fields" class="<?= $waMode === 'template' ? '' : 'hidden' ?>">
              <div class="form-grid">
                <div class="field"><label for="wa-name">Template name</label><input id="wa-name" name="wa_template[name]" maxlength="512" pattern="[a-z0-9_]+" value="<?= e((string) ($wa['name'] ?? '')) ?>" placeholder="e.g. diwali_offer"></div>
                <div class="field"><label for="wa-lang">Language code</label><input id="wa-lang" name="wa_template[language]" maxlength="10" value="<?= e((string) ($wa['language'] ?? 'en_US')) ?>" placeholder="en_US"></div>
              </div>
              <label>Body parameters <span class="subtle small">({{1}}, {{2}} … in the approved template, in order)</span></label>
              <div id="wa-params">
                <?php foreach ($waParams ?: [''] as $i => $p): ?>
                  <div class="wa-param"><span>{{<?= $i + 1 ?>}}</span><input class="wa-param-input" name="wa_template[params][]" maxlength="1000" value="<?= e((string) $p) ?>" placeholder="{{first_name}} or fixed text" aria-label="Parameter <?= $i + 1 ?>"><button type="button" class="btn btn-sm btn-ghost" data-wa-remove aria-label="Remove parameter"><?= icon('x', 'sm') ?></button></div>
                <?php endforeach; ?>
              </div>
              <button type="button" class="btn btn-sm" id="wa-add"><?= icon('plus', 'sm') ?> Add parameter</button>
              <div class="field-help">Each parameter can be a placeholder such as {{first_name}} (filled per recipient) or fixed text. The message below is kept as an internal note.</div>
              <?= error_for('wa_template') ?>
            </div>
          </div>
          <div class="field" data-channel-only="sms">
            <input type="hidden" name="sms_optout_suffix" value="0">
            <label class="check"><input type="checkbox" name="sms_optout_suffix" value="1" id="sms-suffix" <?= $smsSuffix ? 'checked' : '' ?>> Add “<?= e(Campaigns::SMS_OPTOUT_SUFFIX) ?>” to every SMS</label>
            <div class="field-help">Recommended (and required by many carriers). Replies like STOP are recorded as opt-outs automatically.</div>
          </div>
          <div class="field"><label for="body">Message</label>
            <textarea id="body" name="body" rows="9" maxlength="20000" placeholder="Hello {{first_name}},&#10;&#10;…"><?= e($v('body')) ?></textarea><?= error_for('body') ?>
            <div class="cmp-ph" aria-label="Insert placeholder">
              <?php foreach (array_keys(Campaigns::PLACEHOLDERS) as $ph): ?><button type="button" data-ph="<?= e($ph) ?>">{{<?= e($ph) ?>}}</button><?php endforeach; ?>
            </div>
            <div class="field-help">Plain text. Emails get an unsubscribe link automatically. WhatsApp text messages only reach people who messaged you in the last 24 hours (Meta rule).</div>
          </div>
        </div>
      </div>

      <div class="card">
        <div class="card-head"><h2>Audience</h2><span class="small subtle">Only people who gave marketing consent are included (leads &amp; contacts)</span></div>
        <div class="card-body">
          <?= error_for('audience') ?>
          <div class="cmp-entities" role="radiogroup" aria-label="Send to">
            <?php foreach ($entities as $k => $label): ?>
              <label><input type="radio" name="audience[entity]" value="<?= e($k) ?>" <?= $k === $entity ? 'checked' : '' ?>> <?= e($label) ?></label>
            <?php endforeach; ?>
          </div>
          <div class="form-grid">
            <div class="field" data-entities="lead"><label for="a-status">Lead status</label>
              <select id="a-status" name="audience[status_id]"><option value="">Any status</option><?php foreach ($statuses as $s): ?><option value="<?= (int) $s['id'] ?>" <?= selected($s['id'], $av('status_id')) ?>><?= e($s['name']) ?></option><?php endforeach; ?></select><?= error_for('audience.status_id') ?></div>
            <div class="field" data-entities="lead contact"><label for="a-source">Source</label>
              <select id="a-source" name="audience[source_id]"><option value="">Any source</option><?php foreach ($sources as $s): ?><option value="<?= (int) $s['id'] ?>" <?= selected($s['id'], $av('source_id')) ?>><?= e($s['name']) ?></option><?php endforeach; ?></select><?= error_for('audience.source_id') ?></div>
            <div class="field" data-entities="lead contact customer"><label for="a-owner">Owner</label>
              <select id="a-owner" name="audience[owner_id]"><option value="">Any owner<?= \App\Core\Auth::visibleUserIds() ? ' (in your scope)' : '' ?></option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $av('owner_id')) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select><?= error_for('audience.owner_id') ?></div>
            <div class="field" data-entities="lead contact"><label for="a-city">City</label>
              <input id="a-city" name="audience[city]" maxlength="120" value="<?= e($av('city')) ?>" placeholder="Exact city name"></div>
            <div class="field" data-entities="customer"><label for="a-cstatus">Customer status</label>
              <select id="a-cstatus" name="audience[customer_status]"><option value="">Any status</option><?php foreach (Campaigns::CUSTOMER_STATUSES as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $av('customer_status')) ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
            <div class="field" data-entities="lead"><label for="a-smin">Score range</label>
              <div class="flex"><input type="number" id="a-smin" name="audience[score_min]" value="<?= e($av('score_min')) ?>" placeholder="Min" aria-label="Minimum score"><span class="subtle">–</span><input type="number" name="audience[score_max]" value="<?= e($av('score_max')) ?>" placeholder="Max" aria-label="Maximum score"></div></div>
            <div class="field" data-entities="lead contact customer"><label for="a-from">Created between</label>
              <div class="flex"><input type="date" id="a-from" name="audience[created_from]" value="<?= e($av('created_from')) ?>" aria-label="Created from"><span class="subtle">–</span><input type="date" name="audience[created_to]" value="<?= e($av('created_to')) ?>" aria-label="Created to"></div></div>
            <div class="field" data-entities="lead"><label>&nbsp;</label>
              <label class="check"><input type="checkbox" name="audience[meta_only]" value="1" <?= checked($av('meta_only')) ?>> Only Facebook / Instagram (Meta) leads</label></div>
          </div>
        </div>
      </div>
    </div>

    <aside class="stack">
      <div class="cmp-aside stack">
        <div class="card dark">
          <div class="card-body">
            <div class="small" style="opacity:.75">Will receive this campaign</div>
            <div class="cmp-count mt-1" id="cmp-eligible">—</div>
            <div class="cmp-count-rows" id="cmp-breakdown">
              <div><span>Matching records</span><span data-k="matched">—</span></div>
              <div><span>No marketing consent</span><span data-k="no_consent">—</span></div>
              <div><span>Missing / invalid address</span><span data-k="invalid">—</span></div>
              <div><span>Unsubscribed</span><span data-k="unsubscribed">—</span></div>
            </div>
            <div class="xs mt-2" style="opacity:.7">Counted live within your data scope. The final list is captured when sending starts.</div>
          </div>
        </div>
        <div class="card">
          <div class="card-head"><h2>Preview</h2><span class="xs subtle">Sample data</span></div>
          <div class="card-body">
            <div class="cmp-preview">
              <div class="subj" id="pv-subject" data-channel-only="email"></div>
              <div class="body" id="pv-body"></div>
              <div class="foot" data-channel-only="email">Unsubscribe from marketing emails</div>
            </div>
          </div>
        </div>
        <div class="form-actions">
          <a class="btn" href="<?= e($isEdit ? url('/campaigns/' . $c['id']) : url('/campaigns')) ?>">Cancel</a>
          <button class="btn btn-primary" type="submit"><?= icon('save', 'sm') ?> <?= $isEdit ? 'Save changes' : 'Save draft' ?></button>
        </div>
      </div>
    </aside>
  </div>
</form>

<script>
(function () {
  const form = document.getElementById('cmp-form');
  if (!form) return;
  const TEMPLATES = <?= json_encode(array_column(array_map(fn ($t) => ['id' => (int) $t['id'], 'channel' => $t['channel'], 'subject' => (string) $t['subject'], 'body' => (string) $t['body'], 'wa' => Campaigns::waTemplateOf($t) ?: null], $templates), null, 'id'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?: '{}' ?>;
  const SMS_SUFFIX = <?= json_encode(Campaigns::SMS_OPTOUT_SUFFIX) ?>;
  const SAMPLE = <?= json_encode(['org_name' => (string) (\App\Core\Tenant::org()['name'] ?? '')] + Campaigns::PLACEHOLDERS, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
  const $ = s => form.querySelector(s), $$ = s => Array.from(form.querySelectorAll(s));
  const channel = $('#channel'), tpl = $('#template_id'), subject = $('#subject'), body = $('#body');
  const render = t => String(t || '').replace(/\{\{\s*([a-z_]+)\s*\}\}/g, (m, k) => Object.prototype.hasOwnProperty.call(SAMPLE, k) ? SAMPLE[k] : m);

  const waFields = document.getElementById('wa-template-fields'), waParams = document.getElementById('wa-params');
  const waMode = () => { const r = $('input[name="wa_mode"]:checked'); return r ? r.value : 'text'; };
  function preview() {
    const ch = channel ? channel.value : 'email';
    document.getElementById('pv-subject').textContent = render(subject.value) || '(no subject)';
    let text = render(body.value);
    if (ch === 'whatsapp' && waMode() === 'template') {
      const params = $$('.wa-param-input').map(i => i.value.trim()).filter(Boolean);
      text = 'WhatsApp template: ' + ($('#wa-name').value || '(name)') + ' (' + ($('#wa-lang').value || 'en_US') + ')'
        + params.map((p, i) => '\n{{' + (i + 1) + '}} = ' + (render(p) || '-')).join('');
    } else if (ch === 'sms' && $('#sms-suffix') && $('#sms-suffix').checked && text && !/\bSTOP\b/.test(text)) {
      text = text.replace(/\s+$/, '') + '\n' + SMS_SUFFIX;
    }
    document.getElementById('pv-body').textContent = text || 'Your message preview appears here.';
  }
  function renumber() { $$('#wa-params .wa-param span').forEach((s, i) => { s.textContent = '{{' + (i + 1) + '}}'; }); }
  function addParam(value) {
    const row = waParams.querySelector('.wa-param').cloneNode(true);
    row.querySelector('input').value = value || '';
    waParams.appendChild(row); renumber(); return row.querySelector('input');
  }
  function setParams(list) {
    $$('#wa-params .wa-param').slice(1).forEach(r => r.remove());
    waParams.querySelector('input').value = list[0] || '';
    list.slice(1).forEach(v => addParam(v));
    renumber();
  }
  if (waParams) {
    document.getElementById('wa-add').addEventListener('click', () => { addParam('').focus(); preview(); });
    waParams.addEventListener('click', e => {
      const b = e.target.closest('[data-wa-remove]'); if (!b) return;
      const rows = $$('#wa-params .wa-param');
      if (rows.length > 1) b.closest('.wa-param').remove(); else rows[0].querySelector('input').value = '';
      renumber(); preview();
    });
    $$('input[name="wa_mode"]').forEach(r => r.addEventListener('change', () => { waFields.classList.toggle('hidden', waMode() !== 'template'); preview(); }));
  }
  function applyChannel() {
    const ch = channel ? channel.value : 'email';
    document.querySelectorAll('[data-channel-only]').forEach(el => el.classList.toggle('hidden', el.dataset.channelOnly !== ch));
    if (tpl) Array.from(tpl.options).forEach(o => { if (o.dataset.channel) o.hidden = o.dataset.channel !== ch; });
  }
  function entity() { const r = $('input[name="audience[entity]"]:checked'); return r ? r.value : 'lead'; }
  function applyEntity() {
    const en = entity();
    $$('[data-entities]').forEach(el => {
      const on = el.dataset.entities.split(' ').includes(en);
      el.classList.toggle('hidden', !on);
      el.querySelectorAll('input,select').forEach(i => { i.disabled = !on; });
    });
  }
  let timer = null, seq = 0;
  function count() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
      const params = new URLSearchParams();
      params.set('channel', channel ? channel.value : 'email');
      new FormData(form).forEach((val, key) => { if (key.startsWith('audience[')) params.append(key, val); });
      const mine = ++seq;
      try {
        const res = await fetch(form.dataset.audienceUrl + '?' + params.toString(), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
        const data = await res.json();
        if (mine !== seq) return;
        if (!res.ok) { document.getElementById('cmp-eligible').textContent = '—'; return; }
        document.getElementById('cmp-eligible').textContent = Number(data.eligible).toLocaleString();
        document.querySelectorAll('#cmp-breakdown [data-k]').forEach(el => { el.textContent = Number(data[el.dataset.k] || 0).toLocaleString(); });
      } catch (e) { /* offline: keep the last numbers */ }
    }, 250);
  }

  if (tpl) tpl.addEventListener('change', () => {
    const t = TEMPLATES[tpl.value];
    if (!t) return;
    if (body.value.trim() !== '' && body.value !== t.body && !window.confirm('Replace the current message with this template?')) return;
    body.value = t.body; if (t.subject) subject.value = t.subject;
    if (t.wa && waParams) {
      const r = $('input[name="wa_mode"][value="template"]'); if (r) r.checked = true;
      waFields.classList.remove('hidden');
      $('#wa-name').value = t.wa.name || ''; $('#wa-lang').value = t.wa.language || 'en_US';
      setParams(Array.isArray(t.wa.params) ? t.wa.params : []);
    }
    preview();
  });
  // Placeholder buttons insert into the text box the user was last typing in.
  let lastField = body;
  form.addEventListener('focusin', e => { if (e.target === subject || e.target === body || e.target.classList.contains('wa-param-input')) lastField = e.target; });
  $$('[data-ph]').forEach(b => b.addEventListener('click', () => {
    const target = lastField && lastField.isConnected && !lastField.closest('.hidden') ? lastField : body;
    const token = '{{' + b.dataset.ph + '}}';
    const s = target.selectionStart ?? target.value.length, e = target.selectionEnd ?? target.value.length;
    target.value = target.value.slice(0, s) + token + target.value.slice(e);
    target.focus(); target.selectionStart = target.selectionEnd = s + token.length;
    preview();
  }));
  subject.addEventListener('input', preview); body.addEventListener('input', preview);
  form.addEventListener('input', e => { if (e.target.closest('#wa-template-fields') || e.target.id === 'sms-suffix') preview(); });
  form.addEventListener('change', e => { if (e.target.id === 'sms-suffix') preview(); });
  if (channel) channel.addEventListener('change', () => { applyChannel(); count(); preview(); });
  form.addEventListener('change', e => { if (e.target.name && e.target.name.startsWith('audience[')) { if (e.target.name === 'audience[entity]') applyEntity(); count(); } });
  form.addEventListener('input', e => { if (e.target.name === 'audience[city]' || e.target.type === 'number') count(); });
  applyChannel(); applyEntity(); preview(); count();
})();
</script>
