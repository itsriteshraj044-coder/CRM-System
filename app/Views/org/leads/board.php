<div class="page-head">
  <div><h1>Lead board</h1><p>Drag leads between statuses. Status changes trigger your automations.</p></div>
  <div class="page-actions">
    <div class="seg"><a href="<?= e(url('/leads') . qs()) ?>"><?= icon('list', 'sm') ?> List</a><a href="<?= e(url('/leads/board') . qs()) ?>" class="active"><?= icon('kanban-square', 'sm') ?> Board</a></div>
    <form method="get" class="inline-form flex gap-sm">
      <input type="search" name="q" value="<?= e($GLOBALS['request']->query['q'] ?? '') ?>" placeholder="Filter…" style="width:180px" aria-label="Filter">
      <select name="owner" data-autosubmit style="width:auto" aria-label="Owner"><option value="">Any owner</option><option value="me" <?= selected('me', $GLOBALS['request']->query['owner'] ?? '') ?>>Me</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $GLOBALS['request']->query['owner'] ?? '') ?>><?= e($u['name']) ?></option><?php endforeach; ?></select>
    </form>
    <?php if (can('leads.create')): ?><a href="<?= e(url('/leads/create')) ?>" class="btn btn-primary"><?= icon('plus', 'sm') ?> Add lead</a><?php endif; ?>
  </div>
</div>
<?php if ($truncated): ?><div class="alert alert-info"><?= icon('info') ?><div>Showing the top 600 leads by score. Use filters to narrow the board.</div></div><?php endif; ?>
<div class="kanban" <?= can('leads.edit') ? 'data-kanban="' . e(url('/leads/board/move')) . '"' : '' ?>>
  <?php foreach ($statuses as $s): $items = $byStatus[(int) $s['id']] ?? []; $sum = array_sum(array_map(fn ($l) => (float) $l['value'], $items)); ?>
    <div class="kanban-col" data-col="<?= (int) $s['id'] ?>">
      <div class="kanban-col-head"><div class="name"><span class="dot" style="background:<?= e($s['color']) ?>"></span><?= e($s['name']) ?></div><span class="pill col-count"><?= count($items) ?></span></div>
      <div class="kanban-col-sum col-sum"><?= e(money($sum)) ?></div>
      <div class="kanban-list" data-stage="<?= (int) $s['id'] ?>">
        <?php foreach ($items as $l): $temp = \App\Services\LeadScoring::label((int) $l['score']); ?>
          <div class="kcard" draggable="<?= can('leads.edit') ? 'true' : 'false' ?>" data-id="<?= (int) $l['id'] ?>" data-stage="<?= (int) $s['id'] ?>">
            <a class="title" href="<?= e(url('/leads/' . $l['id'])) ?>"><?= e($l['full_name']) ?></a>
            <div class="xs subtle truncate"><?= e(implode(' · ', array_filter([$l['company_name'], $l['phone'], $l['source_name']]))) ?></div>
            <div class="meta">
              <span class="flex gap-sm"><span class="score <?= $temp ?>"><?= (int) $l['score'] ?></span><?php if ($l['meta_platform']): ?><span class="<?= $l['meta_platform'] === 'ig' ? 'platform-ig' : 'platform-fb' ?>"><?= icon($l['meta_platform'] === 'ig' ? 'instagram' : 'facebook', 'sm') ?></span><?php endif; ?></span>
              <span><?= $l['value'] ? '<span class="value">' . e(money($l['value'])) . '</span>' : '' ?></span>
              <span class="avatar sm" title="<?= e($l['owner_name'] ?? 'Unassigned') ?>"><?= e($l['owner_name'] ? initials($l['owner_name']) : '–') ?></span>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>
