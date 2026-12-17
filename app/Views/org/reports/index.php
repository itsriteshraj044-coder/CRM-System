<?php
$filterQs = array_filter(['report' => $tab, 'preset' => $f['preset'], 'from' => $f['preset'] ? null : $f['from_date'], 'to' => $f['preset'] ? null : $f['to_date'], 'group' => $f['group'], 'owner_id' => $f['owner_id'], 'source_id' => $f['source_id'], 'team_id' => $f['team_id']]);
$numericKeys = [];
?>
<div class="page-head">
  <div><h1>Reports &amp; analytics</h1><p><?= e(fmt_date($f['from'])) ?> – <?= e(fmt_date($f['to'])) ?></p></div>
  <?php if (can('reports.export')): ?>
  <div class="page-actions">
    <a class="btn btn-sm" href="<?= e(url('/reports/export', $filterQs + ['format' => 'csv'])) ?>"><?= icon('download', 'sm') ?> CSV</a>
    <a class="btn btn-sm" href="<?= e(url('/reports/export', $filterQs + ['format' => 'xlsx'])) ?>"><?= icon('file-spreadsheet', 'sm') ?> Excel</a>
  </div>
  <?php endif; ?>
</div>

<div class="card mb-2">
  <form class="filters" method="get" action="<?= e(url('/reports')) ?>" style="border:0">
    <input type="hidden" name="report" value="<?= e($tab) ?>">
    <select name="preset" aria-label="Date range" onchange="this.form.querySelectorAll('.custom-range').forEach(function(x){x.style.display=this.value===''?'':'none'}.bind(this))">
      <?php foreach (['7' => 'Last 7 days', '30' => 'Last 30 days', '90' => 'Last 90 days', '365' => 'Last 12 months', 'month' => 'This month', '' => 'Custom range'] as $k => $l): ?>
        <option value="<?= e($k) ?>" <?= selected($k, $f['preset']) ?>><?= e($l) ?></option>
      <?php endforeach; ?>
    </select>
    <input class="custom-range" type="date" name="from" value="<?= e($f['from_date']) ?>" aria-label="From" style="<?= $f['preset'] !== '' ? 'display:none' : '' ?>">
    <input class="custom-range" type="date" name="to" value="<?= e($f['to_date']) ?>" aria-label="To" style="<?= $f['preset'] !== '' ? 'display:none' : '' ?>">
    <select name="group" aria-label="Group by">
      <?php foreach (['day' => 'Daily', 'week' => 'Weekly', 'month' => 'Monthly'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($k, $f['group']) ?>><?= $l ?></option><?php endforeach; ?>
    </select>
    <select name="owner_id" aria-label="Owner"><option value="">All owners</option>
      <?php foreach ($owners as $o): ?><option value="<?= (int) $o['id'] ?>" <?= selected($o['id'], $f['owner_id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select>
    <select name="source_id" aria-label="Source"><option value="">All sources</option>
      <?php foreach ($sources as $o): ?><option value="<?= (int) $o['id'] ?>" <?= selected($o['id'], $f['source_id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select>
    <?php if ($teams): ?><select name="team_id" aria-label="Team"><option value="">All teams</option>
      <?php foreach ($teams as $o): ?><option value="<?= (int) $o['id'] ?>" <?= selected($o['id'], $f['team_id']) ?>><?= e($o['name']) ?></option><?php endforeach; ?></select><?php endif; ?>
    <button class="btn btn-primary btn-sm" type="submit">Apply</button>
  </form>
</div>

<nav class="tabs" aria-label="Reports">
  <?php foreach ($reports as $k => [$label, $ic]): ?>
    <a href="<?= e(url('/reports', array_merge($filterQs, ['report' => $k]))) ?>" class="<?= $k === $tab ? 'active' : '' ?>"><?= e($label) ?></a>
  <?php endforeach; ?>
</nav>

<?php if (!empty($data['kpis'])): ?>
<div class="grid grid-4 mb-2">
  <?php foreach ($data['kpis'] as $label => $value): ?>
    <div class="card stat"><div><div class="stat-label"><?= e($label) ?></div><div class="stat-value"><?= e($value) ?></div></div></div>
  <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($data['chart'])): ?>
<div class="card mb-2">
  <div class="card-head"><h3><?= e($reports[$tab][0]) ?></h3><?php if (!empty($data['note'])): ?><span class="small subtle"><?= e($data['note']) ?></span><?php endif; ?></div>
  <div class="card-body">
    <?php if (!$data['rows'] || !array_filter($data['chart']['datasets'][0]['data'] ?? [])): ?>
      <div class="empty small"><?= icon('bar-chart-3') ?><div>No data for the selected filters.</div></div>
    <?php else: ?>
      <div class="chart-box"><canvas data-chart="<?= json_attr($data['chart']) ?>"></canvas></div>
    <?php endif; ?>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="table-wrap">
    <table class="table">
      <thead><tr><?php foreach ($data['headers'] as $h): ?><th><?= e($h) ?></th><?php endforeach; ?></tr></thead>
      <tbody>
        <?php if (!$data['rows']): ?><tr><td colspan="<?= count($data['headers']) ?>" class="center subtle" style="padding:30px">No data for the selected filters.</td></tr><?php endif; ?>
        <?php foreach ($data['rows'] as $row): ?>
          <tr><?php foreach (array_keys($data['headers']) as $i => $k):
              $v = $row[$k] ?? '';
              if (in_array($k, ['value', 'revenue', 'weighted'], true) && is_numeric($v)) { $v = money($v); } ?>
            <td class="<?= $i ? '' : '' ?>"><?php if ($i === 0 && isset($row['color'])): ?><span class="color-swatch" style="background:<?= e($row['color']) ?>"></span> <?php endif; ?><?= e($v) ?></td>
          <?php endforeach; ?></tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
