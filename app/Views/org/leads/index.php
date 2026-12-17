<?php
use App\Core\View;
use App\Services\CustomFields;

$view = $GLOBALS['request']->query['view'] ?? '';
$sortLink = function (string $col, string $label) use ($sort, $dir) {
    $next = $sort === $col && $dir === 'DESC' ? 'asc' : 'desc';
    $arrow = $sort === $col ? ($dir === 'DESC' ? ' ↓' : ' ↑') : '';
    return '<a href="' . e(qs(['sort' => $col, 'dir' => $next, 'page' => null])) . '">' . e($label) . $arrow . '</a>';
};
$views = ['' => 'All leads', 'open' => 'Open', 'uncontacted' => 'Not contacted', 'followup_today' => 'Follow-ups due', 'meta' => 'Meta leads', 'converted' => 'Converted', 'lost' => 'Lost'];
?>
<div class="page-head">
  <div>
    <h1>Leads</h1>
    <p><?= number_format((int) $counts['total']) ?> total · <?= number_format((int) $counts['today']) ?> new today · <?= number_format((int) $counts['uncontacted']) ?> not yet contacted<?= can('leads.assign') ? ' · ' . number_format((int) $counts['unassigned']) . ' unassigned' : '' ?></p>
  </div>
  <div class="page-actions">
    <div class="seg"><a href="<?= e(url('/leads') . qs()) ?>" class="active"><?= icon('list', 'sm') ?> List</a><a href="<?= e(url('/leads/board') . qs(['page' => null])) ?>"><?= icon('kanban-square', 'sm') ?> Board</a></div>
    <?php if (can('leads.import') && \App\Core\Modules::enabled('import_export')): ?><a href="<?= e(url('/leads/import')) ?>" class="btn"><?= icon('upload', 'sm') ?> Import</a><?php endif; ?>
    <?php if (can('leads.export') && \App\Core\Modules::enabled('import_export')): ?>
      <div class="dropdown"><button class="btn" data-dropdown><?= icon('download', 'sm') ?> Export</button>
        <div class="dropdown-menu"><a href="<?= e(url('/leads/export') . qs(['format' => 'csv', 'page' => null])) ?>"><?= icon('file-text', 'sm') ?> CSV</a><a href="<?= e(url('/leads/export') . qs(['format' => 'xlsx', 'page' => null])) ?>"><?= icon('file-spreadsheet', 'sm') ?> Excel</a></div></div>
    <?php endif; ?>
    <?php if (can('leads.create')): ?><a href="<?= e(url('/leads/create')) ?>" class="btn btn-primary"><?= icon('plus', 'sm') ?> Add lead</a><?php endif; ?>
  </div>
</div>

<div class="tabs">
  <?php foreach ($views as $k => $label): ?><a href="<?= e(url('/leads') . qs(['view' => $k ?: null, 'page' => null])) ?>" class="<?= $view === $k ? 'active' : '' ?>"><?= e($label) ?></a><?php endforeach; ?>
</div>

<div class="card" data-bulk>
  <form class="filters" method="get" action="<?= e(url('/leads')) ?>">
    <?php if ($view): ?><input type="hidden" name="view" value="<?= e($view) ?>"><?php endif; ?>
    <input type="search" name="q" class="grow" value="<?= e($GLOBALS['request']->query['q'] ?? '') ?>" placeholder="Search name, email, phone, company, campaign…" aria-label="Search leads">
    <select name="status_id" data-autosubmit aria-label="Status"><option value="">All statuses</option><?php foreach ($statuses as $s): ?><option value="<?= (int) $s['id'] ?>" <?= selected($s['id'], $GLOBALS['request']->query['status_id'] ?? '') ?>><?= e($s['name']) ?></option><?php endforeach; ?></select>
    <select name="source_id" data-autosubmit aria-label="Source"><option value="">All sources</option><?php foreach ($sources as $s): ?><option value="<?= (int) $s['id'] ?>" <?= selected($s['id'], $GLOBALS['request']->query['source_id'] ?? '') ?>><?= e($s['name']) ?></option><?php endforeach; ?></select>
    <select name="owner" data-autosubmit aria-label="Owner"><option value="">Any owner</option><option value="me" <?= selected('me', $GLOBALS['request']->query['owner'] ?? '') ?>>Me</option><?php if (can('leads.assign')): ?><option value="none" <?= selected('none', $GLOBALS['request']->query['owner'] ?? '') ?>>Unassigned</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $GLOBALS['request']->query['owner'] ?? '') ?>><?= e($u['name']) ?></option><?php endforeach; endif; ?></select>
    <select name="temp" data-autosubmit aria-label="Temperature"><option value="">Any score</option><option value="hot" <?= selected('hot', $GLOBALS['request']->query['temp'] ?? '') ?>>🔥 Hot (70+)</option><option value="warm" <?= selected('warm', $GLOBALS['request']->query['temp'] ?? '') ?>>Warm (40–69)</option><option value="cold" <?= selected('cold', $GLOBALS['request']->query['temp'] ?? '') ?>>Cold (&lt;40)</option></select>
    <div class="dropdown">
      <button class="btn btn-sm" type="button" data-dropdown><?= icon('sliders-horizontal', 'sm') ?> More</button>
      <div class="dropdown-menu" style="width:290px;padding:12px">
        <div class="field"><label class="small">Priority</label><select name="priority"><option value="">Any</option><?php foreach (['low', 'medium', 'high', 'urgent'] as $pr): ?><option value="<?= $pr ?>" <?= selected($pr, $GLOBALS['request']->query['priority'] ?? '') ?>><?= ucfirst($pr) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label class="small">Meta platform</label><select name="platform"><option value="">Any</option><option value="fb" <?= selected('fb', $GLOBALS['request']->query['platform'] ?? '') ?>>Facebook</option><option value="ig" <?= selected('ig', $GLOBALS['request']->query['platform'] ?? '') ?>>Instagram</option></select></div>
        <?php if ($campaigns): ?><div class="field"><label class="small">Campaign</label><select name="campaign"><option value="">Any</option><?php foreach ($campaigns as $cmp): ?><option value="<?= e($cmp) ?>" <?= selected($cmp, $GLOBALS['request']->query['campaign'] ?? '') ?>><?= e(str_limit($cmp, 40)) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <?php if ($products): ?><div class="field"><label class="small">Product</label><select name="product_id"><option value="">Any</option><?php foreach ($products as $pr): ?><option value="<?= (int) $pr['id'] ?>" <?= selected($pr['id'], $GLOBALS['request']->query['product_id'] ?? '') ?>><?= e($pr['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
        <div class="form-grid"><div class="field"><label class="small">From</label><input type="date" name="from" value="<?= e($GLOBALS['request']->query['from'] ?? '') ?>"></div><div class="field"><label class="small">To</label><input type="date" name="to" value="<?= e($GLOBALS['request']->query['to'] ?? '') ?>"></div></div>
        <div class="flex between"><a href="<?= e(url('/leads')) ?>" class="small">Reset all</a><button class="btn btn-primary btn-sm">Apply</button></div>
      </div>
    </div>
  </form>

  <?php if (can('leads.assign') || can('leads.edit') || can('leads.delete')): ?>
  <div class="bulk-bar">
    <strong><span class="bulk-count">0</span> selected</strong>
    <form method="post" action="<?= e(url('/leads/bulk')) ?>" class="flex flex-wrap gap-sm" data-confirm="Apply this action to the selected leads?" data-confirm-style="primary">
      <?= csrf_field() ?>
      <select name="action" required aria-label="Bulk action">
        <option value="">Choose action…</option>
        <?php if (can('leads.assign')): ?><option value="assign">Assign to…</option><option value="auto_assign">Auto-assign by rules</option><?php endif; ?>
        <?php if (can('leads.edit')): ?><option value="status">Change status…</option><?php endif; ?>
        <?php if (can('leads.delete')): ?><option value="delete">Delete</option><?php endif; ?>
      </select>
      <?php if (can('leads.assign')): ?><select name="owner_id" aria-label="Owner"><option value="">Owner (for assign)</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>"><?= e($u['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
      <select name="status_id" aria-label="Status"><option value="">Status (for change)</option><?php foreach ($statuses as $s): ?><option value="<?= (int) $s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?></select>
      <button class="btn btn-primary btn-sm">Apply</button>
    </form>
  </div>
  <?php endif; ?>

  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('users-round') ?><h3>No leads found</h3><p><?= ($GLOBALS['request']->query ?? []) ? 'Try clearing filters.' : 'Add your first lead, import a CSV, or connect Facebook Lead Ads.' ?></p>
      <?php if (can('leads.create')): ?><a class="btn btn-primary" href="<?= e(url('/leads/create')) ?>"><?= icon('plus', 'sm') ?> Add lead</a><?php endif; ?></div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr>
        <th style="width:34px"><input type="checkbox" data-check-all aria-label="Select all"></th>
        <th><?= $sortLink('full_name', 'Lead') ?></th>
        <th>Status</th><th class="hide-sm">Source</th><th>Owner</th>
        <th><?= $sortLink('score', 'Score') ?></th>
        <th class="hide-sm"><?= $sortLink('value', 'Value') ?></th>
        <?php foreach ($listFields as $f): ?><th class="hide-sm"><?= e($f['label']) ?></th><?php endforeach; ?>
        <th class="hide-sm"><?= $sortLink('next_follow_up_at', 'Follow-up') ?></th>
        <th><?= $sortLink('created_at', 'Created') ?></th>
      </tr></thead>
      <tbody>
      <?php foreach ($p['data'] as $l): $temp = \App\Services\LeadScoring::label((int) $l['score']); $custom = json_decode((string) $l['custom'], true) ?: []; $due = $l['next_follow_up_at'] && strtotime($l['next_follow_up_at'] . ' UTC') < time(); ?>
        <tr>
          <td><input type="checkbox" data-check value="<?= (int) $l['id'] ?>" aria-label="Select <?= e($l['full_name']) ?>"></td>
          <td><div class="cell-main"><span class="avatar sm"><?= e(initials($l['full_name'])) ?></span><div style="min-width:0">
            <a href="<?= e(url('/leads/' . $l['id'])) ?>"><?= e($l['full_name']) ?></a>
            <?php if ($l['meta_platform']): ?> <span class="xs <?= $l['meta_platform'] === 'ig' ? 'platform-ig' : 'platform-fb' ?>" title="<?= e($l['meta_campaign_name']) ?>"><?= icon($l['meta_platform'] === 'ig' ? 'instagram' : 'facebook', 'sm') ?></span><?php endif; ?>
            <div class="sub truncate"><?= e(implode(' · ', array_filter([$l['email'], $l['phone'], $l['company_name']]))) ?></div></div></div></td>
          <td><?= $l['status_name'] ? badge($l['status_name'], $l['status_color']) : '—' ?></td>
          <td class="hide-sm small"><?= e($l['source_name'] ?? '—') ?></td>
          <td class="small"><?= $l['owner_name'] ? e($l['owner_name']) : '<span class="subtle">Unassigned</span>' ?></td>
          <td><span class="score <?= $temp ?>"><?= (int) $l['score'] ?></span></td>
          <td class="hide-sm"><?= $l['value'] !== null ? e(money($l['value'])) : '—' ?></td>
          <?php foreach ($listFields as $f): ?><td class="hide-sm small"><?= CustomFields::display($f, $custom[$f['field_key']] ?? null) ?></td><?php endforeach; ?>
          <td class="hide-sm small <?= $due ? 'text-danger' : '' ?>"><?= $l['next_follow_up_at'] ? e(fmt_datetime($l['next_follow_up_at'])) : '—' ?></td>
          <td class="small nowrap" title="<?= e(fmt_datetime($l['created_at'])) ?>"><?= e(time_ago($l['created_at'])) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= View::partial('partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>
