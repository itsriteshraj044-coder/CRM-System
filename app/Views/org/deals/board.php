<?php $canEdit = can('deals.edit'); ?>
<div class="page-head">
  <div><h1>Pipeline</h1><p>Drag deals between stages to update them.</p></div>
  <div class="page-actions">
    <form method="get" class="flex flex-wrap">
      <select name="pipeline_id" data-autosubmit aria-label="Pipeline" style="width:auto">
        <?php foreach ($pipelines as $pl): ?><option value="<?= (int) $pl['id'] ?>" <?= selected($pl['id'], $pipelineId) ?>><?= e($pl['name']) ?></option><?php endforeach; ?>
      </select>
      <?php if (\App\Core\Auth::scope() !== 'own'): ?>
      <select name="owner_id" data-autosubmit style="width:auto"><option value="">All owners</option><?php foreach ($owners as $o): ?><option value="<?= (int) $o['id'] ?>" <?= selected($o['id'], $request->str('owner_id')) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select>
      <?php endif; ?>
      <input type="search" name="q" value="<?= e($request->str('q')) ?>" placeholder="Filter…" style="width:160px">
    </form>
    <a class="btn" href="<?= e(url('/deals')) ?>"><?= icon('list', 'sm') ?> List</a>
    <?php if (can('pipelines.manage')): ?><a class="btn" href="<?= e(url('/pipelines')) ?>"><?= icon('settings-2', 'sm') ?> Stages</a><?php endif; ?>
    <?php if (can('deals.create') && $pipelineId): ?><a class="btn btn-primary" href="<?= e(url('/deals/create', ['pipeline_id' => $pipelineId])) ?>"><?= icon('plus', 'sm') ?> New deal</a><?php endif; ?>
  </div>
</div>
<?php if (!$pipelineId): ?>
  <div class="card"><div class="empty"><?= icon('kanban-square') ?><h3>No pipeline yet</h3><p>Create a pipeline with stages to start tracking deals.</p><?php if (can('pipelines.manage')): ?><a class="btn btn-primary" href="<?= e(url('/pipelines')) ?>">Set up pipeline</a><?php endif; ?></div></div>
<?php else: ?>
<div class="kanban" <?= $canEdit ? 'data-kanban="' . e(url('/deals/board/move')) . '"' : '' ?>>
  <?php foreach ($stages as $s): $items = $byStage[$s['id']] ?? []; $sum = array_sum(array_map(fn ($d) => (float) $d['value'], $items)); ?>
    <div class="kanban-col" data-col="<?= (int) $s['id'] ?>">
      <div class="kanban-col-head">
        <div class="name"><span class="dot" style="background:<?= e($s['color']) ?>"></span><?= e($s['name']) ?> <span class="pill col-count"><?= count($items) ?></span></div>
        <?php if (can('deals.create')): ?><a class="btn btn-xs btn-ghost btn-icon" href="<?= e(url('/deals/create', ['pipeline_id' => $pipelineId, 'stage_id' => $s['id']])) ?>" aria-label="Add deal to <?= e($s['name']) ?>"><?= icon('plus', 'sm') ?></a><?php endif; ?>
      </div>
      <div class="kanban-col-sum"><span class="col-sum"><?= e(money($sum)) ?></span> · <?= (int) $s['probability'] ?>%</div>
      <div class="kanban-list" data-stage="<?= (int) $s['id'] ?>">
        <?php foreach ($items as $d): $late = $d['status'] === 'open' && $d['expected_close_date'] && $d['expected_close_date'] < gmdate('Y-m-d'); ?>
          <div class="kcard" draggable="<?= $canEdit ? 'true' : 'false' ?>" data-id="<?= (int) $d['id'] ?>" data-stage="<?= (int) $s['id'] ?>">
            <a class="title" href="<?= e(url('/deals/' . $d['id'])) ?>"><?= e($d['title']) ?></a>
            <div class="xs subtle truncate"><?= e(trim(($d['contact_name'] ?? '') . ($d['company_name'] ? ' · ' . $d['company_name'] : ''), ' ·') ?: '—') ?></div>
            <div class="meta">
              <span class="value"><?= e(money($d['value'], $d['currency'])) ?></span>
              <span class="<?= $late ? 'text-danger' : '' ?>"><?= $d['expected_close_date'] ? icon('calendar', 'sm') . ' ' . e(fmt_date($d['expected_close_date'] . ' 12:00:00', 'M d')) : '' ?></span>
              <span class="avatar sm" title="<?= e($d['owner_name'] ?? 'Unassigned') ?>"><?= e(initials($d['owner_name'] ?? '?')) ?></span>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
