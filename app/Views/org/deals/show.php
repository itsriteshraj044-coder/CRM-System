<?php
use App\Services\CustomFields;

$sc = ['open' => '#3b82f6', 'won' => '#10b981', 'lost' => '#ef4444'];
$canEdit = can('deals.edit');
?>
<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/deals')) ?>">Deals</a> / <a href="<?= e(url('/deals/board', ['pipeline_id' => $deal['pipeline_id']])) ?>"><?= e($deal['pipeline_name']) ?></a></div>
    <h1><?= e($deal['title']) ?> <?= badge(ucfirst($deal['status']), $sc[$deal['status']]) ?></h1>
    <p><?= e(money($deal['value'], $deal['currency'])) ?> · <?= (int) $deal['probability'] ?>% probability<?= $deal['expected_close_date'] ? ' · closes ' . e(fmt_date($deal['expected_close_date'] . ' 12:00:00')) : '' ?></p>
  </div>
  <div class="page-actions">
    <?= \App\Core\View::partial('partials/record_create_menu', ['link' => array_filter(['deal_id' => (int) $deal['id'], 'customer_id' => $deal['customer_id'] ? (int) $deal['customer_id'] : null])]) ?>
    <?php if ($canEdit): ?>
      <?php if ($deal['status'] === 'open'): ?>
        <form method="post" action="<?= e(url('/deals/' . $deal['id'] . '/outcome')) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="outcome" value="won"><button class="btn btn-success"><?= icon('trophy', 'sm') ?> Won</button></form>
        <button class="btn" data-modal-open="lost-modal"><?= icon('x-circle', 'sm') ?> Lost</button>
      <?php else: ?>
        <form method="post" action="<?= e(url('/deals/' . $deal['id'] . '/outcome')) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="outcome" value="open"><button class="btn"><?= icon('rotate-ccw', 'sm') ?> Reopen</button></form>
      <?php endif; ?>
      <a class="btn" href="<?= e(url('/deals/' . $deal['id'] . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a>
    <?php endif; ?>
    <?php if (can('deals.delete')): ?>
      <form method="post" action="<?= e(url('/deals/' . $deal['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this deal?"><?= csrf_field() ?><button class="btn btn-ghost text-danger btn-icon" aria-label="Delete"><?= icon('trash-2', 'sm') ?></button></form>
    <?php endif; ?>
  </div>
</div>

<div class="card mb-2"><div class="card-body" style="padding:10px">
  <div class="flex" style="gap:4px;overflow-x:auto">
    <?php $reached = true; foreach ($stages as $s): $current = (int) $s['id'] === (int) $deal['stage_id']; ?>
      <form method="post" action="<?= e(url('/deals/board/move')) ?>" style="flex:1;min-width:110px">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $deal['id'] ?>"><input type="hidden" name="stage_id" value="<?= (int) $s['id'] ?>">
        <button type="submit" class="btn btn-sm w-full" <?= $canEdit && !$current ? '' : 'disabled' ?> style="<?= $reached ? 'background:color-mix(in srgb,' . e($s['color']) . ' 16%, var(--surface));border-color:' . e($s['color']) : '' ?><?= $current ? ';font-weight:700;opacity:1' : '' ?>"><?= e($s['name']) ?></button>
      </form>
    <?php if ($current) { $reached = false; } endforeach; ?>
  </div>
</div></div>

<div class="grid grid-sidebar">
  <div><?= \App\Core\View::partial('org/records/_panels', ['type' => 'deal', 'id' => (int) $deal['id'], 'record' => $deal]) ?></div>
  <div class="stack">
    <div class="card"><div class="card-head"><h3>Details</h3></div><div class="card-body"><dl class="kv">
      <dt>Stage</dt><dd><?= badge($deal['stage_name'], $deal['stage_color']) ?></dd>
      <dt>Owner</dt><dd><?= e($deal['owner_name'] ?? 'Unassigned') ?></dd>
      <?php if ($deal['contact_id']): ?><dt>Contact</dt><dd><a href="<?= e(url('/contacts/' . $deal['contact_id'])) ?>"><?= e($deal['contact_name']) ?></a></dd><?php endif; ?>
      <?php if ($deal['company_id']): ?><dt>Company</dt><dd><a href="<?= e(url('/companies/' . $deal['company_id'])) ?>"><?= e($deal['company_name']) ?></a></dd><?php endif; ?>
      <?php foreach (['customer_id' => 'Customer', 'lead_id' => 'Lead', 'product_id' => 'Product'] as $k => $l): if (!isset($refs[$k])) continue; [$n, $u] = $refs[$k]; ?>
        <dt><?= $l ?></dt><dd><?= $u ? '<a href="' . e(url($u)) . '">' . e($n) . '</a>' : e($n) ?></dd>
      <?php endforeach; ?>
      <?php if ($deal['status'] === 'won'): ?><dt>Won</dt><dd><?= e(fmt_datetime($deal['won_at'])) ?></dd><?php endif; ?>
      <?php if ($deal['status'] === 'lost'): ?><dt>Lost</dt><dd><?= e(fmt_datetime($deal['lost_at'])) ?><?= $deal['lost_reason'] ? '<br><span class="small muted">' . e($deal['lost_reason']) . '</span>' : '' ?></dd><?php endif; ?>
      <?php foreach (CustomFields::for('deal') as $cf): ?><dt><?= e($cf['label']) ?></dt><dd><?= CustomFields::display($cf, $deal['custom'][$cf['field_key']] ?? null) ?></dd><?php endforeach; ?>
      <dt>Created</dt><dd><?= e(fmt_datetime($deal['created_at'])) ?></dd>
    </dl>
    <?php if ($deal['description']): ?><hr><div style="white-space:pre-wrap" class="small"><?= e($deal['description']) ?></div><?php endif; ?>
    </div></div>
    <?php if (can('tasks.view')): ?>
    <div class="card"><div class="card-head"><h3>Tasks</h3></div><div class="card-body" style="padding-top:4px;padding-bottom:4px">
      <?php if (!$tasks): ?><div class="small subtle" style="padding:10px 0">No tasks linked.</div><?php endif; ?>
      <ul class="list"><?php foreach ($tasks as $t): ?><li><?= icon($t['status'] === 'completed' ? 'check-circle-2' : 'circle', 'sm') ?><div style="min-width:0"><div class="truncate"><?= e($t['title']) ?></div><div class="xs subtle"><?= e($t['assignee'] ?? 'Unassigned') ?> · <?= e(fmt_datetime($t['due_at'])) ?></div></div></li><?php endforeach; ?></ul>
    </div></div>
    <?php endif; ?>
  </div>
</div>

<?php if ($canEdit): ?>
<div class="modal-backdrop" id="lost-modal"><div class="modal sm"><form method="post" action="<?= e(url('/deals/' . $deal['id'] . '/outcome')) ?>">
  <?= csrf_field() ?><input type="hidden" name="outcome" value="lost">
  <div class="modal-head"><h3>Mark deal as lost</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body"><label>Reason</label><input name="lost_reason" list="lost-reasons" maxlength="255" placeholder="e.g. Price too high"><datalist id="lost-reasons"><option>Price too high</option><option>Chose a competitor</option><option>No budget</option><option>No response</option><option>Timing</option></datalist></div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-danger" type="submit">Mark lost</button></div>
</form></div></div>
<?php endif; ?>
