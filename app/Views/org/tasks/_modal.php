<?php
/** Reusable task create/edit modal. Optional: $relatedType, $relatedId, $back */
use App\Controllers\Org\TaskController as TC;
use App\Core\View;

$users = $users ?? TC::assignableUsers();
?>
<div class="modal-backdrop" id="task-modal">
  <div class="modal">
    <form method="post" action="<?= e(url('/tasks')) ?>" id="task-form">
      <?= csrf_field() ?>
      <input type="hidden" name="_back" value="<?= e($back ?? '') ?>">
      <div class="modal-head"><h3 id="task-modal-title">New task</h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
      <div class="modal-body">
        <div class="field"><label class="req" for="tf-title">Title</label><input id="tf-title" name="title" required maxlength="190"></div>
        <div class="form-grid">
          <div class="field"><label for="tf-type">Type</label><select id="tf-type" name="type"><?php foreach (TC::TYPES as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="tf-priority">Priority</label><select id="tf-priority" name="priority"><?php foreach (TC::PRIORITIES as $k => $l): ?><option value="<?= $k ?>" <?= $k === 'medium' ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="tf-due">Due</label><input type="datetime-local" id="tf-due" name="due_at"></div>
          <div class="field"><label for="tf-remind">Remind me at</label><input type="datetime-local" id="tf-remind" name="remind_at"></div>
          <div class="field"><label for="tf-assignee">Assign to</label>
            <select id="tf-assignee" name="assigned_to"><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= (int) $u['id'] === \App\Core\Auth::id() ? 'selected' : '' ?>><?= e($u['name']) ?><?= (int) $u['id'] === \App\Core\Auth::id() ? ' (me)' : '' ?></option><?php endforeach; ?></select></div>
          <div class="field" id="tf-status-wrap" style="display:none"><label for="tf-status">Status</label><select id="tf-status" name="status"><?php foreach (TC::STATUSES as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select></div>
        </div>
        <?php if (!empty($relatedType)): ?>
          <input type="hidden" name="related_type" value="<?= e($relatedType) ?>"><input type="hidden" name="related_id" value="<?= (int) $relatedId ?>">
        <?php else: ?>
          <div class="form-grid">
            <div class="field"><label for="tf-rtype">Related to</label><select id="tf-rtype" name="related_type"><option value="">Nothing</option><?php foreach (array_keys(TC::RELATED) as $k): ?><option value="<?= $k ?>"><?= e(ucfirst($k)) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="tf-rid">Record ID</label><input type="number" id="tf-rid" name="related_id" min="1" placeholder="e.g. 42"></div>
          </div>
        <?php endif; ?>
        <div class="field"><label for="tf-desc">Notes</label><textarea id="tf-desc" name="description" rows="3"></textarea></div>
      </div>
      <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Save task</button></div>
    </form>
  </div>
</div>
<?php View::push('scripts'); ?>
<script>
(function () {
  const form = document.getElementById('task-form'); if (!form) return;
  const base = <?= json_encode(rtrim(url('/'), '/')) ?>;
  const set = (n, v) => { const el = form.elements[n]; if (el) el.value = v == null ? '' : v; };
  document.addEventListener('click', (e) => {
    const nb = e.target.closest('[data-task-new]');
    if (nb) { form.reset(); form.action = base + '/tasks'; document.getElementById('task-modal-title').textContent = 'New task'; document.getElementById('tf-status-wrap').style.display = 'none'; return; }
    const b = e.target.closest('[data-task-edit]'); if (!b) return;
    const t = JSON.parse(b.dataset.taskEdit);
    form.action = base + '/tasks/' + t.id;
    document.getElementById('task-modal-title').textContent = 'Edit task';
    document.getElementById('tf-status-wrap').style.display = '';
    ['title', 'description', 'type', 'priority', 'status', 'due_at', 'remind_at', 'assigned_to', 'related_type', 'related_id'].forEach(k => set(k, t[k]));
    CRM.openModal('task-modal');
  });
})();
</script>
<?php View::endPush(); ?>
