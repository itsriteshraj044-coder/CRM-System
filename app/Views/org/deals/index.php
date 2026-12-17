<?php $sc = ['open' => '#3b82f6', 'won' => '#10b981', 'lost' => '#ef4444']; ?>
<div class="page-head">
  <div><h1>Deals</h1><p><?= number_format($p['total']) ?> deals · Open pipeline <?= e(money($totals['total'] ?? 0)) ?> · Weighted <?= e(money($totals['weighted'] ?? 0)) ?></p></div>
  <div class="page-actions">
    <a class="btn" href="<?= e(url('/deals/board')) ?>"><?= icon('kanban-square', 'sm') ?> Board</a>
    <?php if (can('deals.export')): ?><a class="btn" href="<?= e(url('/deals/export') . qs(['format' => 'csv', 'page' => null])) ?>"><?= icon('download', 'sm') ?> CSV</a><a class="btn" href="<?= e(url('/deals/export') . qs(['format' => 'xlsx', 'page' => null])) ?>">Excel</a><?php endif; ?>
    <?php if (can('deals.create')): ?><a class="btn btn-primary" href="<?= e(url('/deals/create')) ?>"><?= icon('plus', 'sm') ?> New deal</a><?php endif; ?>
  </div>
</div>
<div class="card">
  <form method="get" class="filters">
    <input type="search" name="q" value="<?= e($request->str('q')) ?>" placeholder="Search deals, contacts, companies…" class="grow">
    <select name="pipeline_id" data-autosubmit><option value="">All pipelines</option><?php foreach ($pipelines as $pl): ?><option value="<?= (int) $pl['id'] ?>" <?= selected($pl['id'], $request->str('pipeline_id')) ?>><?= e($pl['name']) ?></option><?php endforeach; ?></select>
    <?php if ($request->int('pipeline_id')): ?><select name="stage_id" data-autosubmit><option value="">All stages</option><?php foreach ($stages as $s): ?><option value="<?= (int) $s['id'] ?>" <?= selected($s['id'], $request->str('stage_id')) ?>><?= e($s['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
    <select name="status" data-autosubmit><option value="">Any status</option><?php foreach (['open', 'won', 'lost'] as $s): ?><option value="<?= $s ?>" <?= selected($s, $request->str('status')) ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select>
    <?php if (\App\Core\Auth::scope() !== 'own'): ?><select name="owner_id" data-autosubmit><option value="">All owners</option><?php foreach ($owners as $o): ?><option value="<?= (int) $o['id'] ?>" <?= selected($o['id'], $request->str('owner_id')) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
    <select name="sort" data-autosubmit><?php foreach (['created' => 'Newest', 'value' => 'Value', 'close' => 'Close date', 'title' => 'Title'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($k, $request->str('sort')) ?>>Sort: <?= $l ?></option><?php endforeach; ?></select>
    <button class="btn btn-sm" type="submit">Apply</button>
  </form>
  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('handshake') ?><h3>No deals found</h3><p>Create a deal or convert a lead to start tracking revenue.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Deal</th><th>Stage</th><th>Value</th><th>Probability</th><th>Expected close</th><th>Owner</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($p['data'] as $d): $overdue = $d['status'] === 'open' && $d['expected_close_date'] && $d['expected_close_date'] < gmdate('Y-m-d'); ?>
      <tr>
        <td><div class="cell-main"><div><a href="<?= e(url('/deals/' . $d['id'])) ?>"><?= e($d['title']) ?></a><div class="sub"><?= e(trim(($d['contact_name'] ?? '') . ($d['company_name'] ? ' · ' . $d['company_name'] : ''), ' ·')) ?></div></div></div></td>
        <td><?= badge($d['stage_name'], $d['stage_color']) ?><div class="xs subtle"><?= e($d['pipeline_name']) ?></div></td>
        <td><strong><?= e(money($d['value'], $d['currency'])) ?></strong></td>
        <td><div class="progress" style="width:80px"><span style="width:<?= (int) $d['probability'] ?>%"></span></div><span class="xs subtle"><?= (int) $d['probability'] ?>%</span></td>
        <td class="<?= $overdue ? 'text-danger' : '' ?>"><?= e($d['expected_close_date'] ? fmt_date($d['expected_close_date'] . ' 12:00:00') : '—') ?></td>
        <td><?= e($d['owner_name'] ?? 'Unassigned') ?></td>
        <td><?= badge(ucfirst($d['status']), $sc[$d['status']]) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>
