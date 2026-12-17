<div class="page-head">
  <div><h1>Pipelines</h1><p>Configure your sales pipelines and stages<?= $limit !== null ? ' · plan allows ' . (int) $limit . ' pipeline(s)' : '' ?>.</p></div>
  <div class="page-actions">
    <a class="btn" href="<?= e(url('/deals/board')) ?>"><?= icon('kanban-square', 'sm') ?> Open board</a>
    <button class="btn btn-primary" data-modal-open="new-pipeline"><?= icon('plus', 'sm') ?> New pipeline</button>
  </div>
</div>
<?php if (!$pipelines): ?>
  <div class="card"><div class="empty"><?= icon('kanban-square') ?><h3>No pipelines yet</h3><p>Create your first pipeline to start tracking deals.</p></div></div>
<?php endif; ?>
<?php foreach ($pipelines as $p): $st = $stages[$p['id']] ?? []; ?>
<div class="card" id="pipeline-<?= (int) $p['id'] ?>">
  <div class="card-head">
    <form method="post" action="<?= e(url('/pipelines/' . $p['id'])) ?>" class="flex flex-wrap" style="flex:1">
      <?= csrf_field() ?>
      <input name="name" value="<?= e($p['name']) ?>" required maxlength="120" style="max-width:280px;font-weight:600" aria-label="Pipeline name">
      <label class="check" style="margin:0"><input type="checkbox" name="is_default" value="1" <?= checked($p['is_default']) ?>> Default</label>
      <button class="btn btn-sm" type="submit">Save</button>
      <span class="small subtle"><?= (int) $p['deals_count'] ?> deal(s)</span>
    </form>
    <form method="post" action="<?= e(url('/pipelines/' . $p['id'] . '/delete')) ?>" data-confirm="Delete pipeline &quot;<?= e($p['name']) ?>&quot;?"><?= csrf_field() ?><button class="btn btn-sm btn-ghost text-danger" <?= $p['deals_count'] ? 'disabled title="Has deals"' : '' ?>><?= icon('trash-2', 'sm') ?></button></form>
  </div>
  <form method="post" action="<?= e(url('/pipelines/' . $p['id'] . '/stages')) ?>" class="stage-form">
    <?= csrf_field() ?>
    <div class="table-wrap"><table class="table table-compact">
      <thead><tr><th style="width:30px"></th><th>Stage</th><th style="width:110px">Probability %</th><th style="width:70px">Colour</th><th style="width:130px">Type</th><th style="width:200px">Remove</th></tr></thead>
      <tbody class="stage-rows">
      <?php foreach ($st as $i => $s): ?>
        <tr>
          <td><span class="flex gap-sm"><button type="button" class="btn btn-xs btn-ghost btn-icon mv-up" aria-label="Move up">↑</button><button type="button" class="btn btn-xs btn-ghost btn-icon mv-down" aria-label="Move down">↓</button></span></td>
          <td><input type="hidden" name="stages[<?= $i ?>][id]" value="<?= (int) $s['id'] ?>"><input name="stages[<?= $i ?>][name]" value="<?= e($s['name']) ?>" required maxlength="120"><span class="xs subtle"><?= (int) $s['deals_count'] ?> deal(s)</span></td>
          <td><input type="number" min="0" max="100" name="stages[<?= $i ?>][probability]" value="<?= (int) $s['probability'] ?>"></td>
          <td><input type="color" name="stages[<?= $i ?>][color]" value="<?= e($s['color']) ?>"></td>
          <td><select name="stages[<?= $i ?>][flag]"><option value="">Open</option><option value="won" <?= $s['is_won'] ? 'selected' : '' ?>>Won</option><option value="lost" <?= $s['is_lost'] ? 'selected' : '' ?>>Lost</option></select></td>
          <td>
            <label class="check" style="margin:0"><input type="checkbox" name="stages[<?= $i ?>][delete]" value="1"> Delete</label>
            <?php if ($s['deals_count']): ?>
              <select name="move_to[<?= (int) $s['id'] ?>]" class="xs" style="height:30px;margin-top:4px"><option value="">Move deals to…</option><?php foreach ($st as $o): if ($o['id'] === $s['id']) continue; ?><option value="<?= (int) $o['id'] ?>"><?= e($o['name']) ?></option><?php endforeach; ?></select>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <div class="card-foot flex between">
      <button type="button" class="btn btn-sm add-stage" data-next="<?= count($st) ?>"><?= icon('plus', 'sm') ?> Add stage</button>
      <button class="btn btn-primary btn-sm" type="submit">Save stages</button>
    </div>
  </form>
</div>
<?php endforeach; ?>

<div class="modal-backdrop" id="new-pipeline"><div class="modal sm"><form method="post" action="<?= e(url('/pipelines')) ?>">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>New pipeline</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body"><label>Name</label><input name="name" required maxlength="120" placeholder="e.g. Enterprise Sales"></div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Create</button></div>
</form></div></div>
<?php \App\Core\View::push('scripts'); ?>
<script>
document.querySelectorAll('.stage-form').forEach(function (form) {
  var body = form.querySelector('.stage-rows');
  form.addEventListener('click', function (e) {
    var up = e.target.closest('.mv-up'), down = e.target.closest('.mv-down');
    if (up || down) {
      var tr = e.target.closest('tr');
      if (up && tr.previousElementSibling) body.insertBefore(tr, tr.previousElementSibling);
      if (down && tr.nextElementSibling) body.insertBefore(tr.nextElementSibling, tr);
    }
    var add = e.target.closest('.add-stage');
    if (add) {
      var i = 'n' + (add.dataset.next++);
      var tr = document.createElement('tr');
      tr.innerHTML = '<td><span class="flex gap-sm"><button type="button" class="btn btn-xs btn-ghost btn-icon mv-up">↑</button><button type="button" class="btn btn-xs btn-ghost btn-icon mv-down">↓</button></span></td>' +
        '<td><input name="stages[' + i + '][name]" placeholder="Stage name" maxlength="120"></td>' +
        '<td><input type="number" min="0" max="100" name="stages[' + i + '][probability]" value="50"></td>' +
        '<td><input type="color" name="stages[' + i + '][color]" value="#6366f1"></td>' +
        '<td><select name="stages[' + i + '][flag]"><option value="">Open</option><option value="won">Won</option><option value="lost">Lost</option></select></td><td></td>';
      body.appendChild(tr);
      tr.querySelector('input').focus();
    }
  });
});
</script>
<?php \App\Core\View::endPush(); ?>
