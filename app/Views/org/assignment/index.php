<?php
use App\Core\View;

$summary = function (array $r) use ($fields, $operators, $refs) {
    if (!$r['conditions']) {
        return 'All leads';
    }
    $parts = [];
    foreach ($r['conditions'] as $c) {
        $val = $c['value'];
        foreach ($refs[$c['field']] ?? [] as $o) {
            if ((string) $o['id'] === (string) $val) {
                $val = $o['name'];
            }
        }
        $parts[] = ($fields[$c['field']] ?? $c['field']) . ' ' . ($operators[$c['operator']] ?? $c['operator']) . (in_array($c['operator'], ['is_empty', 'not_empty'], true) ? '' : ' “' . $val . '”');
    }
    return implode(' AND ', $parts);
};
?>
<div class="page-head">
  <div><h1>Lead assignment</h1><p>Rules run top to bottom for every new lead (Meta, import, API, web forms). The first matching rule decides the owner.</p></div>
  <div class="page-actions">
    <button class="btn" data-modal-open="rule-test-modal"><?= icon('flask-conical', 'sm') ?> Test rules</button>
    <button class="btn btn-primary" data-modal-open="rule-modal" data-rule-new><?= icon('plus', 'sm') ?> New rule</button>
  </div>
</div>

<div class="grid grid-sidebar">
  <div class="card">
    <?php if (!$rules): ?>
      <div class="empty"><?= icon('shuffle') ?><h3>No assignment rules</h3><p>Create a round-robin rule so every new lead instantly reaches a sales executive.</p></div>
    <?php else: ?>
    <div class="table-wrap"><table class="table" id="rules-table">
      <thead><tr><th style="width:70px">Order</th><th>Rule</th><th>Method</th><th>Assigns to</th><th class="right">Assigned</th><th>Active</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rules as $i => $r):
          $targets = $r['method'] === 'team_round_robin' ? ($r['team_name'] ? 'Team: ' . $r['team_name'] : '—') : implode(', ', array_map(fn ($id) => $userNames[$id] ?? '(inactive #' . $id . ')', $r['user_ids']));
          $edit = ['id' => $r['id'], 'name' => $r['name'], 'method' => $r['method'], 'user_ids' => $r['user_ids'], 'team_id' => $r['team_id'], 'conditions' => $r['conditions'], 'is_active' => (int) $r['is_active']];
      ?>
        <tr data-id="<?= (int) $r['id'] ?>">
          <td class="nowrap"><button class="btn btn-ghost btn-xs" data-move="-1" <?= $i === 0 ? 'disabled' : '' ?>>↑</button><button class="btn btn-ghost btn-xs" data-move="1" <?= $i === count($rules) - 1 ? 'disabled' : '' ?>>↓</button></td>
          <td><strong><?= e($r['name']) ?></strong><div class="xs subtle"><?= e($summary($r)) ?></div></td>
          <td class="small"><?= e($methods[$r['method']] ?? $r['method']) ?></td>
          <td class="small"><?= e($r['method'] === 'manual' ? 'Unassigned (manual)' : ($targets ?: '—')) ?></td>
          <td class="right"><?= number_format((int) $r['assigned_count']) ?></td>
          <td><form method="post" action="<?= e(url('/assignment-rules/' . $r['id'] . '/toggle')) ?>"><?= csrf_field() ?><label class="switch"><input type="checkbox" <?= checked($r['is_active']) ?> onchange="this.form.submit()"><span class="track"></span></label></form></td>
          <td class="actions">
            <button class="btn btn-ghost btn-sm btn-icon" data-rule-edit="<?= json_attr($edit) ?>" title="Edit"><?= icon('pencil', 'sm') ?></button>
            <form method="post" action="<?= e(url('/assignment-rules/' . $r['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this rule?"><?= csrf_field() ?><button class="btn btn-ghost btn-sm btn-icon" title="Delete"><?= icon('trash-2', 'sm') ?></button></form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <div class="stack">
    <div class="card"><div class="card-head"><h3>Fallback owner</h3></div><div class="card-body">
      <p class="small muted">Used when no rule matches. Leave empty to keep such leads unassigned.</p>
      <form method="post" action="<?= e(url('/assignment-rules/test')) ?>"><?= csrf_field() ?>
        <select name="fallback_owner" class="mb-1"><option value="">— Leave unassigned —</option>
          <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($fallback, $u['id']) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select>
        <button class="btn btn-sm">Save</button>
      </form>
    </div></div>
    <div class="card"><div class="card-head"><h3>How it works</h3></div><div class="card-body small muted">
      <p>• <strong>Round-robin</strong> rotates through the selected employees, skipping deactivated ones.</p>
      <p>• <strong>Least loaded</strong> picks whoever has the fewest open leads.</p>
      <p>• Route by Meta campaign, form, page or platform, by city/state/country, by product or by source.</p>
      <p class="mb-0">• A Meta lead form can force a specific rule (Meta Lead Ads → form settings).</p>
    </div></div>
  </div>
</div>

<div class="modal-backdrop" id="rule-modal"><div class="modal lg">
  <form method="post" id="rule-form" action="<?= e(url('/assignment-rules')) ?>" data-no-lock>
    <?= csrf_field() ?><input type="hidden" name="conditions" id="rf-conditions">
    <div class="modal-head"><h3 id="rf-title">New assignment rule</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
    <div class="modal-body">
      <div class="form-grid">
        <div class="field"><label class="req">Rule name</label><input name="name" required maxlength="120" placeholder="e.g. Instagram leads → Mumbai team"></div>
        <div class="field"><label>Method</label><select name="method" id="rf-method"><?php foreach ($methods as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
      </div>
      <div class="field" id="rf-users-wrap"><label>Employees</label>
        <div class="flex flex-wrap gap-sm"><?php foreach ($users as $u): ?><label class="check pill" style="margin:0;padding:5px 10px"><input type="checkbox" name="user_ids[]" value="<?= (int) $u['id'] ?>"> <?= e($u['name']) ?></label><?php endforeach; ?></div>
      </div>
      <div class="field" id="rf-team-wrap"><label>Team</label><select name="team_id"><option value="">Choose team…</option><?php foreach ($teams as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?></select></div>
      <label>Conditions <span class="subtle small">(all must match; none = every lead)</span></label>
      <div id="rf-conds"></div>
      <button type="button" class="btn btn-sm" id="rf-add-cond"><?= icon('plus', 'sm') ?> Add condition</button>
    </div>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Save rule</button></div>
  </form>
</div></div>

<div class="modal-backdrop" id="rule-test-modal"><div class="modal">
  <div class="modal-head"><h3>Test assignment</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <p class="small muted">Enter sample lead values. Nothing is saved and round-robin positions are not advanced.</p>
    <div id="rt-fields"></div>
    <button type="button" class="btn btn-sm" id="rt-add"><?= icon('plus', 'sm') ?> Add value</button>
    <div id="rt-out" class="alert alert-info mt-2 hidden"></div>
  </div>
  <div class="modal-foot"><button class="btn" type="button" data-modal-close>Close</button><button class="btn btn-primary" type="button" id="rt-run">Run test</button></div>
</div></div>

<?php View::push('scripts'); ?>
<script>
(function () {
  const FIELDS = <?= json_encode($fields, JSON_HEX_TAG) ?>, OPS = <?= json_encode($operators, JSON_HEX_TAG) ?>, REFS = <?= json_encode($refs, JSON_HEX_TAG) ?>;
  const base = <?= json_encode(rtrim(url('/'), '/')) ?>;
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const optsObj = (o, v) => Object.entries(o).map(([k, l]) => '<option value="' + esc(k) + '"' + (k === v ? ' selected' : '') + '>' + esc(l) + '</option>').join('');
  const optsList = (l, v) => '<option value="">Choose…</option>' + l.map(o => '<option value="' + esc(o.id) + '"' + (String(o.id) === String(v) ? ' selected' : '') + '>' + esc(o.name) + '</option>').join('');
  let conds = [];
  const form = document.getElementById('rule-form');

  function render() {
    const box = document.getElementById('rf-conds'); box.innerHTML = '';
    conds.forEach((c, i) => {
      const row = document.createElement('div'); row.className = 'cond-row';
      const list = REFS[c.field]; const noVal = ['is_empty', 'not_empty'].includes(c.operator);
      row.innerHTML = '<select data-k="field">' + optsObj(FIELDS, c.field) + '</select><select data-k="operator">' + optsObj(OPS, c.operator) + '</select>'
        + (noVal ? '<span></span>' : (list && ['equals', 'not_equals'].includes(c.operator) ? '<select data-k="value">' + optsList(list, c.value) + '</select>' : '<input data-k="value" value="' + esc(c.value) + '" placeholder="Value">'))
        + '<button type="button" class="btn btn-ghost btn-icon" data-del>✕</button>';
      row.addEventListener('change', e => { const k = e.target.dataset.k; if (!k) return; c[k] = e.target.value; if (k !== 'value') { if (k === 'field') c.value = ''; render(); } });
      row.addEventListener('input', e => { if (e.target.dataset.k === 'value') c.value = e.target.value; });
      row.querySelector('[data-del]').onclick = () => { conds.splice(i, 1); render(); };
      box.appendChild(row);
    });
  }
  function syncMethod() {
    const m = document.getElementById('rf-method').value;
    document.getElementById('rf-users-wrap').style.display = ['round_robin', 'least_loaded', 'specific_user'].includes(m) ? '' : 'none';
    document.getElementById('rf-team-wrap').style.display = m === 'team_round_robin' ? '' : 'none';
  }
  document.getElementById('rf-method').addEventListener('change', syncMethod);
  document.getElementById('rf-add-cond').onclick = () => { conds.push({ field: 'source', operator: 'equals', value: '' }); render(); };
  form.addEventListener('submit', () => { document.getElementById('rf-conditions').value = JSON.stringify(conds); });

  document.addEventListener('click', e => {
    if (e.target.closest('[data-rule-new]')) { form.reset(); form.action = base + '/assignment-rules'; conds = []; document.getElementById('rf-title').textContent = 'New assignment rule'; render(); syncMethod(); return; }
    const b = e.target.closest('[data-rule-edit]'); if (b) {
      const r = JSON.parse(b.dataset.ruleEdit); form.reset(); form.action = base + '/assignment-rules/' + r.id;
      document.getElementById('rf-title').textContent = 'Edit assignment rule';
      form.elements.name.value = r.name; form.elements.method.value = r.method; form.elements.team_id.value = r.team_id || '';
      form.querySelectorAll('input[name="user_ids[]"]').forEach(cb => cb.checked = (r.user_ids || []).map(String).includes(cb.value));
      conds = (r.conditions || []).map(c => Object.assign({}, c)); render(); syncMethod(); CRM.openModal('rule-modal'); return;
    }
    const mv = e.target.closest('[data-move]'); if (mv) {
      const tr = mv.closest('tr'); const tbody = tr.parentNode;
      if (mv.dataset.move === '-1' && tr.previousElementSibling) tbody.insertBefore(tr, tr.previousElementSibling);
      else if (mv.dataset.move === '1' && tr.nextElementSibling) tbody.insertBefore(tr.nextElementSibling, tr);
      const ids = [...tbody.querySelectorAll('tr')].map(r => r.dataset.id);
      CRM.api(base + '/assignment-rules/reorder', { method: 'POST', body: { ids } }).then(() => location.reload()).catch(err => CRM.toast(err.message, 'error'));
    }
  });

  // test modal
  const tf = document.getElementById('rt-fields'); let tvals = [{ field: 'source', value: '' }];
  function renderTest() {
    tf.innerHTML = '';
    tvals.forEach((t, i) => {
      const row = document.createElement('div'); row.className = 'cond-row'; row.style.gridTemplateColumns = '1fr 1fr auto';
      const list = REFS[t.field];
      row.innerHTML = '<select data-k="field">' + optsObj(FIELDS, t.field) + '</select>' + (list ? '<select data-k="value">' + optsList(list, t.value) + '</select>' : '<input data-k="value" value="' + esc(t.value) + '">') + '<button type="button" class="btn btn-ghost btn-icon" data-del>✕</button>';
      row.addEventListener('change', e => { const k = e.target.dataset.k; if (!k) return; t[k] = e.target.value; if (k === 'field') { t.value = ''; renderTest(); } });
      row.addEventListener('input', e => { if (e.target.dataset.k === 'value') t.value = e.target.value; });
      row.querySelector('[data-del]').onclick = () => { tvals.splice(i, 1); renderTest(); };
      tf.appendChild(row);
    });
  }
  document.getElementById('rt-add').onclick = () => { tvals.push({ field: 'city', value: '' }); renderTest(); };
  document.getElementById('rt-run').onclick = () => {
    const lead = {}; tvals.forEach(t => { if (t.field) lead[t.field] = t.value; });
    const out = document.getElementById('rt-out');
    CRM.api(base + '/assignment-rules/test', { method: 'POST', body: { lead } }).then(r => { out.textContent = r.message; out.classList.remove('hidden'); }).catch(err => CRM.toast(err.message, 'error'));
  };
  renderTest(); syncMethod();
})();
</script>
<?php View::endPush(); ?>
