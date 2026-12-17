<?php
use App\Core\View;

$isEdit = (bool) $wf['id'];
$boot = [
    'trigger' => $wf['trigger_event'], 'triggerConfig' => $wf['trigger_config'] ?: (object) [], 'conditions' => $wf['conditions'], 'actions' => $wf['actions'],
    'triggers' => $triggers, 'actionTypes' => $actions, 'operators' => $operators, 'leadFields' => $leadFields, 'refs' => $refs, 'warnings' => $warnings,
];
?>
<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/automation')) ?>">Automation</a> <?= icon('chevron-right', 'sm') ?> <?= $isEdit ? 'Edit' : 'New' ?></div>
    <h1><?= $isEdit ? 'Edit workflow' : 'Create workflow' ?></h1>
    <p>When something happens in your CRM, check conditions, then run actions automatically.</p>
  </div>
  <div class="page-actions">
    <?php if ($isEdit): ?><button class="btn" type="button" data-modal-open="wf-test-modal"><?= icon('play', 'sm') ?> Test run</button><?php endif; ?>
    <button class="btn btn-primary" type="submit" form="wf-form"><?= icon('save', 'sm') ?> Save workflow</button>
  </div>
</div>

<form method="post" id="wf-form" action="<?= e(url($isEdit ? '/automation/' . $wf['id'] : '/automation')) ?>" data-no-lock>
  <?= csrf_field() ?>
  <input type="hidden" name="trigger_event" id="f-trigger">
  <input type="hidden" name="trigger_config" id="f-trigger-config">
  <input type="hidden" name="conditions" id="f-conditions">
  <input type="hidden" name="actions" id="f-actions">

  <div class="grid grid-sidebar">
    <div class="wf-canvas w-full">
      <div class="card mb-2"><div class="card-body">
        <div class="form-grid">
          <div class="field"><label class="req" for="wf-name">Workflow name</label><input id="wf-name" name="name" value="<?= e(old('name', $wf['name'])) ?>" required maxlength="190" placeholder="e.g. New Meta lead → call task"><?= error_for('name') ?></div>
          <div class="field"><label>Status</label><label class="switch" style="margin-top:8px"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" <?= checked($wf['is_active']) ?>><span class="track"></span> Active</label></div>
          <div class="field span-2 mb-0"><label for="wf-desc">Description</label><input id="wf-desc" name="description" value="<?= e(old('description', $wf['description'])) ?>" maxlength="500" placeholder="Optional"></div>
        </div>
      </div></div>
      <?php foreach (['actions', 'conditions', 'trigger_config', 'trigger_event'] as $k): if (isset(errors()[$k])): ?><div class="alert alert-error"><?= icon('alert-circle') ?><div><?= e(errors()[$k]) ?></div></div><?php endif; endforeach; ?>
      <div id="wf-warnings"></div>

      <div class="wf-node trigger">
        <div class="wf-node-head"><span class="wf-icon"><?= icon('zap', 'sm') ?></span><div><div class="kind">Trigger</div><strong>When this happens</strong></div></div>
        <div class="wf-node-body">
          <select id="wf-trigger" aria-label="Trigger"></select>
          <div id="wf-trigger-extra" class="mt-1"></div>
        </div>
      </div>
      <div class="wf-connector"></div>
      <div class="wf-node condition">
        <div class="wf-node-head"><span class="wf-icon"><?= icon('filter', 'sm') ?></span><div><div class="kind">Conditions</div><strong>Only if all of these match</strong></div></div>
        <div class="wf-node-body">
          <div id="wf-conditions"></div>
          <button type="button" class="btn btn-sm" id="wf-add-cond"><?= icon('plus', 'sm') ?> Add condition</button>
          <div class="xs subtle mt-1">No conditions = run for every record.</div>
        </div>
      </div>
      <div id="wf-actions"></div>
      <div class="wf-connector"></div>
      <div class="wf-add">
        <select id="wf-new-action" style="max-width:300px" aria-label="Action type"></select>
        <button type="button" class="btn btn-primary" id="wf-add-action"><?= icon('plus', 'sm') ?> Add action</button>
      </div>
    </div>

    <div class="stack">
      <div class="card"><div class="card-head"><h3>Merge tags</h3></div><div class="card-body small">
        <p class="muted">Use these in titles, messages and emails. Click to copy.</p>
        <div class="flex flex-wrap gap-sm">
          <?php foreach ($mergeTags as $tag): ?><button type="button" class="pill mono" data-copy="<?= e($tag) ?>" style="border:0;cursor:pointer"><?= e($tag) ?></button><?php endforeach; ?>
        </div>
      </div></div>
      <div class="card"><div class="card-head"><h3>Tips</h3></div><div class="card-body small muted">
        <p>• Time-based triggers (not contacted, follow-up due, overdue tasks) are checked by the scheduled cron job every few minutes.</p>
        <p>• A <strong>Wait</strong> step pauses the workflow; the following steps run later from cron.</p>
        <p class="mb-0">• Email, WhatsApp and SMS steps need the matching integration to be connected.</p>
      </div></div>
    </div>
  </div>
</form>

<?php if ($isEdit): ?>
<div class="modal-backdrop" id="wf-test-modal"><div class="modal">
  <div class="modal-head"><h3>Test this workflow</h3><button class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <p class="muted small">Runs the saved version of the workflow right now against a real record (actions really execute). Conditions still apply.</p>
    <div class="field"><label for="wf-test-id"><?= e(ucfirst($triggers[$wf['trigger_event']][1] ?? 'lead')) ?> ID</label><input type="number" id="wf-test-id" min="1"></div>
    <pre id="wf-test-out" class="small" style="white-space:pre-wrap;background:var(--surface-2);padding:10px;border-radius:8px;display:none"></pre>
  </div>
  <div class="modal-foot"><button class="btn" data-modal-close>Close</button><button class="btn btn-primary" id="wf-test-run" type="button">Run test</button></div>
</div></div>
<?php endif; ?>

<?php View::push('scripts'); ?>
<script>
(function () {
  const B = <?= json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  const $ = (s, el = document) => el.querySelector(s);
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const opts = (list, val, blank) => (blank ? '<option value="">' + esc(blank) + '</option>' : '') + list.map(o => '<option value="' + esc(o.id) + '"' + (String(o.id) === String(val) ? ' selected' : '') + '>' + esc(o.name) + '</option>').join('');
  const kv = (obj) => Object.entries(obj).map(([id, name]) => ({ id, name }));
  const subjectType = () => (B.triggers[B.trigger] || ['', 'lead'])[1];
  const R = B.refs;
  const priorities = [{ id: 'low', name: 'Low' }, { id: 'medium', name: 'Medium' }, { id: 'high', name: 'High' }, { id: 'urgent', name: 'Urgent' }];

  // ---------- trigger ----------
  const trig = $('#wf-trigger');
  trig.innerHTML = Object.entries(B.triggers).map(([k, v]) => '<option value="' + esc(k) + '"' + (k === B.trigger ? ' selected' : '') + '>' + esc(v[0]) + '</option>').join('');
  function renderTriggerExtra() {
    const box = $('#wf-trigger-extra');
    if (B.trigger === 'lead.not_contacted') {
      box.innerHTML = '<label class="small">Minutes without first contact</label><input type="number" min="1" max="43200" id="wf-minutes" value="' + esc(B.triggerConfig.minutes || 30) + '">';
      $('#wf-minutes').addEventListener('input', e => { B.triggerConfig = { minutes: parseInt(e.target.value || '0', 10) }; });
      B.triggerConfig = { minutes: parseInt(B.triggerConfig.minutes || 30, 10) };
    } else { box.innerHTML = '<div class="xs subtle">Runs on: ' + esc(subjectType()) + ' records</div>'; B.triggerConfig = {}; }
  }
  trig.addEventListener('change', () => { B.trigger = trig.value; renderTriggerExtra(); renderConditions(); renderActions(); });

  // ---------- conditions ----------
  function condFields() {
    if (subjectType() === 'lead') return kv(B.leadFields).concat(R.customFields.map(f => ({ id: f.key, name: f.label })));
    return [{ id: 'stage', name: 'Stage' }, { id: 'pipeline', name: 'Pipeline' }, { id: 'owner', name: 'Owner' }, { id: 'value', name: 'Value' }, { id: 'title', name: 'Title' }, { id: 'status', name: 'Status' }, { id: 'priority', name: 'Priority' }, { id: 'type', name: 'Type' }, { id: 'probability', name: 'Probability' }];
  }
  function valueList(field) {
    const st = subjectType();
    if (st === 'lead') {
      return { status: R.statuses, source: R.sources, product: R.products, owner: R.users, team: R.teams, priority: priorities, platform: [{ id: 'fb', name: 'Facebook' }, { id: 'ig', name: 'Instagram' }] }[field] || null;
    }
    return { stage: R.stages, pipeline: R.pipelines, owner: R.users, priority: priorities }[field] || null;
  }
  function renderConditions() {
    const box = $('#wf-conditions');
    const fields = condFields();
    B.conditions = B.conditions.filter(c => fields.some(f => f.id === c.field));
    box.innerHTML = '';
    B.conditions.forEach((c, i) => {
      const row = document.createElement('div'); row.className = 'cond-row';
      const list = valueList(c.field);
      const noVal = c.operator === 'is_empty' || c.operator === 'not_empty';
      row.innerHTML = '<select data-k="field">' + opts(fields, c.field) + '</select>'
        + '<select data-k="operator">' + opts(kv(B.operators), c.operator) + '</select>'
        + (noVal ? '<span></span>' : (list && ['equals', 'not_equals'].includes(c.operator) ? '<select data-k="value">' + opts(list, c.value, 'Choose…') + '</select>' : '<input data-k="value" value="' + esc(c.value) + '" placeholder="Value">'))
        + '<button type="button" class="btn btn-ghost btn-icon" data-del title="Remove">✕</button>';
      row.addEventListener('change', e => { const k = e.target.dataset.k; if (!k) return; c[k] = e.target.value; if (k !== 'value') { if (k === 'field') c.value = ''; renderConditions(); } });
      row.addEventListener('input', e => { if (e.target.dataset.k === 'value') c.value = e.target.value; });
      $('[data-del]', row).addEventListener('click', () => { B.conditions.splice(i, 1); renderConditions(); });
      box.appendChild(row);
    });
  }
  $('#wf-add-cond').addEventListener('click', () => { const f = condFields()[0]; B.conditions.push({ field: f.id, operator: 'equals', value: '' }); renderConditions(); });

  // ---------- actions ----------
  const AF = {
    assign_lead: [['method', 'select', 'Assign using', [{ id: 'rules', name: 'Lead assignment rules' }, { id: 'user', name: 'A specific employee' }]], ['user_id', 'user', 'Employee', null, a => a.method === 'user']],
    notify_owner: [['title', 'text', 'Notification title'], ['body', 'textarea', 'Message']],
    notify_user: [['user_id', 'user', 'Employee'], ['title', 'text', 'Notification title'], ['body', 'textarea', 'Message']],
    notify_role: [['role', 'role', 'Role'], ['title', 'text', 'Notification title'], ['body', 'textarea', 'Message']],
    send_email: [['to', 'select', 'Send to', [{ id: 'record', name: 'The record (lead / contact email)' }, { id: 'owner', name: 'Record owner' }, { id: 'custom', name: 'Custom address' }]], ['email', 'text', 'Email address', null, a => a.to === 'custom'], ['subject', 'text', 'Subject'], ['body', 'textarea', 'Message']],
    send_whatsapp: [['to', 'select', 'Send to', [{ id: 'record', name: 'The record phone' }, { id: 'owner', name: 'Record owner phone' }]], ['template', 'text', 'Approved template name (optional)'], ['language', 'text', 'Template language (e.g. en_US)', null, a => !!a.template], ['params', 'text', 'Template variables, comma separated (merge tags allowed)', null, a => !!a.template], ['text', 'textarea', 'Message text (used when no template; only within 24h customer window)', null, a => !a.template]],
    send_sms: [['text', 'textarea', 'SMS text']],
    create_task: [['title', 'text', 'Task title'], ['task_type', 'select', 'Type', [{ id: 'todo', name: 'To-do' }, { id: 'call', name: 'Call' }, { id: 'email', name: 'Email' }, { id: 'meeting', name: 'Meeting' }, { id: 'follow_up', name: 'Follow-up' }, { id: 'whatsapp', name: 'WhatsApp' }]], ['priority', 'select', 'Priority', priorities], ['due_minutes', 'number', 'Due in (minutes)'], ['assign_to', 'select', 'Assign to', [{ id: 'owner', name: 'Record owner' }, { id: 'user', name: 'Specific employee' }]], ['user_id', 'user', 'Employee', null, a => a.assign_to === 'user'], ['description', 'textarea', 'Description']],
    update_lead: [['field', 'select', 'Field', [{ id: 'status_id', name: 'Status' }, { id: 'priority', name: 'Priority' }, { id: 'owner_id', name: 'Owner' }, { id: 'product_id', name: 'Product' }, { id: 'next_follow_up_minutes', name: 'Schedule follow-up in (minutes)' }, { id: 'score_add', name: 'Add to score (+/-)' }]], ['value', 'dynamic', 'Value']],
    add_note: [['body', 'textarea', 'Note']],
    convert_lead: [['create_deal', 'checkbox', 'Also create a deal in the default pipeline']],
    webhook: [['url', 'text', 'URL (https://…) – receives a JSON POST']],
    wait: [['days', 'number', 'Days'], ['hours', 'number', 'Hours'], ['minutes', 'number', 'Minutes']],
  };
  const defaults = { assign_lead: { method: 'rules' }, send_email: { to: 'record' }, send_whatsapp: { to: 'record', language: 'en_US' }, create_task: { task_type: 'call', priority: 'medium', due_minutes: 60, assign_to: 'owner' }, update_lead: { field: 'status_id' }, wait: { days: 0, hours: 1, minutes: 0 } };

  function availableActions() { const st = subjectType(); return Object.entries(B.actionTypes).filter(([k, v]) => !v[2] || v[2] === st); }
  function renderNewActionSelect() { $('#wf-new-action').innerHTML = availableActions().map(([k, v]) => '<option value="' + k + '">' + esc(v[0]) + '</option>').join(''); }

  function fieldHtml(a, f) {
    const [key, type, label, list, cond] = f;
    if (cond && !cond(a)) return '';
    const v = a[key] == null ? '' : a[key];
    let input;
    if (type === 'textarea') input = '<textarea data-k="' + key + '" rows="3">' + esc(v) + '</textarea>';
    else if (type === 'select') input = '<select data-k="' + key + '" data-re>' + opts(list, v) + '</select>';
    else if (type === 'user') input = '<select data-k="' + key + '">' + opts(R.users, v, 'Choose employee…') + '</select>';
    else if (type === 'role') input = '<select data-k="' + key + '">' + opts(R.roles, v, 'Choose role…') + '</select>';
    else if (type === 'number') input = '<input type="number" data-k="' + key + '" value="' + esc(v) + '">';
    else if (type === 'checkbox') return '<label class="check"><input type="checkbox" data-k="' + key + '" ' + (v ? 'checked' : '') + '> ' + esc(label) + '</label>';
    else if (type === 'dynamic') {
      const l = { status_id: R.statuses, owner_id: R.users, product_id: R.products, priority: priorities }[a.field];
      input = l ? '<select data-k="value">' + opts(l, v, 'Choose…') + '</select>' : '<input type="number" data-k="value" value="' + esc(v) + '">';
    } else input = '<input data-k="' + key + '" value="' + esc(v) + '">';
    return '<div class="field"><label class="small">' + esc(label) + '</label>' + input + '</div>';
  }

  function renderActions() {
    const box = $('#wf-actions');
    const allowed = availableActions().map(x => x[0]);
    box.innerHTML = '';
    B.actions.forEach((a, i) => {
      const meta = B.actionTypes[a.type] || ['Unknown', 'help-circle'];
      const wrap = document.createElement('div');
      const bad = !allowed.includes(a.type);
      wrap.innerHTML = '<div class="wf-connector"></div><div class="wf-node action"><div class="wf-node-head"><span class="wf-icon"><i data-lucide="' + esc(meta[1]) + '" class="icon sm"></i></span><div style="flex:1"><div class="kind">Step ' + (i + 1) + (a.type === 'wait' ? ' · Delay' : ' · Action') + '</div><strong>' + esc(meta[0]) + '</strong></div>'
        + '<button type="button" class="btn btn-ghost btn-sm btn-icon" data-mv="-1" title="Move up">↑</button><button type="button" class="btn btn-ghost btn-sm btn-icon" data-mv="1" title="Move down">↓</button><button type="button" class="btn btn-ghost btn-sm btn-icon" data-rm title="Remove">✕</button></div>'
        + '<div class="wf-node-body">' + (bad ? '<div class="alert alert-warning">This action does not work with the selected trigger.</div>' : '') + (B.warnings[a.type] ? '<div class="alert alert-warning small">' + esc(B.warnings[a.type]) + '</div>' : '') + (AF[a.type] || []).map(f => fieldHtml(a, f)).join('') + '</div></div>';
      const node = wrap.querySelector('.wf-node');
      node.addEventListener('input', e => { const k = e.target.dataset.k; if (k && e.target.type !== 'checkbox') a[k] = e.target.value; });
      node.addEventListener('change', e => {
        const k = e.target.dataset.k; if (!k) return;
        a[k] = e.target.type === 'checkbox' ? e.target.checked : e.target.value;
        if (e.target.tagName === 'SELECT' && (k === 'field' || k === 'method' || k === 'to' || k === 'assign_to')) { if (k === 'field') a.value = ''; renderActions(); }
      });
      node.querySelector('[data-rm]').addEventListener('click', () => { B.actions.splice(i, 1); renderActions(); });
      node.querySelectorAll('[data-mv]').forEach(b => b.addEventListener('click', () => {
        const j = i + parseInt(b.dataset.mv, 10); if (j < 0 || j >= B.actions.length) return;
        [B.actions[i], B.actions[j]] = [B.actions[j], B.actions[i]]; renderActions();
      }));
      while (wrap.firstChild) box.appendChild(wrap.firstChild);
    });
    renderNewActionSelect();
    const w = Object.keys(B.warnings).filter(k => B.actions.some(a => a.type === k));
    $('#wf-warnings').innerHTML = w.map(k => '<div class="alert alert-warning"><div>' + esc(B.warnings[k]) + ' <a href="<?= e(url('/integrations')) ?>">Open integrations</a></div></div>').join('');
    if (window.lucide) window.lucide.createIcons();
  }
  // template names for whatsapp: field "template" re-render when emptied/filled
  document.addEventListener('change', e => { if (e.target.dataset && e.target.dataset.k === 'template') renderActions(); });
  $('#wf-add-action').addEventListener('click', () => { const t = $('#wf-new-action').value; B.actions.push(Object.assign({ type: t }, defaults[t] || {})); renderActions(); });

  $('#wf-form').addEventListener('submit', () => {
    $('#f-trigger').value = B.trigger;
    $('#f-trigger-config').value = JSON.stringify(B.triggerConfig || {});
    $('#f-conditions').value = JSON.stringify(B.conditions);
    $('#f-actions').value = JSON.stringify(B.actions);
  });

  const runBtn = $('#wf-test-run');
  if (runBtn) runBtn.addEventListener('click', () => {
    const out = $('#wf-test-out'); out.style.display = 'block'; out.textContent = 'Running…';
    CRM.api('<?= e(url('/automation/' . (int) $wf['id'] . '/test')) ?>', { method: 'POST', body: { subject_id: $('#wf-test-id').value } })
      .then(r => { out.textContent = r.message + (r.log ? '\n\n' + (r.log.steps || []).map((s, i) => (i + 1) + '. ' + (s.ok ? '✓ ' : '✗ ') + s.type + ' — ' + s.message).join('\n') : ''); })
      .catch(err => { out.textContent = 'Error: ' + (err.data && err.data.errors ? Object.values(err.data.errors).join(' ') : err.message); });
  });

  renderTriggerExtra(); renderConditions(); renderActions();
})();
</script>
<?php View::endPush(); ?>
