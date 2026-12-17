<?php $canManage = can('teams.manage');
$form = function (?array $t, array $memberIds) use ($users) { ob_start(); ?>
  <?= csrf_field() ?>
  <div class="modal-body">
    <div class="field"><label class="req">Team name</label><input name="name" value="<?= e($t['name'] ?? '') ?>" required maxlength="120"></div>
    <div class="field"><label>Description</label><input name="description" value="<?= e($t['description'] ?? '') ?>" maxlength="255"></div>
    <div class="field"><label>Team manager</label><select name="manager_user_id"><option value="">None</option>
      <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $t['manager_user_id'] ?? '') ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Members</label>
      <div style="max-height:240px;overflow:auto;border:1px solid var(--border);border-radius:9px;padding:8px 10px">
        <?php foreach ($users as $u): ?>
          <label class="check"><input type="checkbox" name="members[]" value="<?= (int) $u['id'] ?>" <?= in_array((int) $u['id'], $memberIds, true) ? 'checked' : '' ?>> <?= e($u['name']) ?>
            <?php if ($u['team_id'] && (!$t || (int) $u['team_id'] !== (int) $t['id'])): ?><span class="xs subtle">(will move from another team)</span><?php endif; ?></label>
        <?php endforeach; ?>
      </div><div class="field-help">An employee belongs to one team. Team scope roles see the leads of their team.</div></div>
  </div>
<?php return ob_get_clean(); }; ?>
<div class="page-head">
  <div><h1>Teams</h1><p>Group employees for team-based lead visibility and round-robin assignment.</p></div>
  <?php if ($canManage): ?><div class="page-actions"><button class="btn btn-primary" data-modal-open="team-new"><?= icon('plus', 'sm') ?> New team</button></div><?php endif; ?>
</div>
<?php if (!$teams): ?><div class="card"><div class="empty"><?= icon('users') ?><h3>No teams yet</h3><p>Create teams like “Inside Sales” or “North Region”.</p></div></div><?php endif; ?>
<div class="grid grid-3">
<?php foreach ($teams as $t): $mem = $members[(int) $t['id']] ?? []; ?>
  <div class="card">
    <div class="card-head"><div><h3><?= e($t['name']) ?></h3><div class="xs subtle"><?= count($mem) ?> member<?= count($mem) === 1 ? '' : 's' ?><?= $t['manager_name'] ? ' · Manager: ' . e($t['manager_name']) : '' ?></div></div>
      <?php if ($canManage): ?><div class="flex gap-sm"><button class="btn btn-sm btn-ghost" data-modal-open="team-<?= (int) $t['id'] ?>" aria-label="Edit"><?= icon('pencil', 'sm') ?></button>
        <form method="post" action="<?= e(url('/teams/' . $t['id'] . '/delete')) ?>" data-confirm="Delete team <?= e($t['name']) ?>?"><?= csrf_field() ?><button class="btn btn-sm btn-ghost" aria-label="Delete"><?= icon('trash-2', 'sm') ?></button></form></div><?php endif; ?>
    </div>
    <div class="card-body">
      <?php if ($t['description']): ?><p class="small muted"><?= e($t['description']) ?></p><?php endif; ?>
      <div class="flex flex-wrap gap-sm"><?php foreach ($mem as $m): ?><span class="pill"><?= e($m['name']) ?></span><?php endforeach; ?><?php if (!$mem): ?><span class="small subtle">No members</span><?php endif; ?></div>
    </div>
  </div>
  <?php if ($canManage): ?>
  <div class="modal-backdrop" id="team-<?= (int) $t['id'] ?>"><div class="modal"><form method="post" action="<?= e(url('/teams/' . $t['id'])) ?>">
    <div class="modal-head"><h2>Edit team</h2><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
    <?= $form($t, array_map(fn ($m) => (int) $m['id'], $mem)) ?>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
  </form></div></div>
  <?php endif; ?>
<?php endforeach; ?>
</div>
<?php if ($canManage): ?>
<div class="modal-backdrop" id="team-new"><div class="modal"><form method="post" action="<?= e(url('/teams')) ?>">
  <div class="modal-head"><h2>New team</h2><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <?= $form(null, []) ?>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Create team</button></div>
</form></div></div>
<?php endif; ?>
