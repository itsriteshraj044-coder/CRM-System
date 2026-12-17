<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/integrations/meta')) ?>">Facebook &amp; Instagram Leads</a> <?= icon('chevron-right', 'sm') ?> Sync log</div>
    <h1>Meta sync log</h1>
    <p>Every lead received by webhook, reconciliation or manual sync, and what happened to it.</p>
  </div>
</div>
<div class="card mb-2">
  <form class="filters" method="get">
    <select name="status" data-autosubmit aria-label="Status">
      <option value="">All results</option>
      <?php foreach (['synced', 'duplicate', 'failed', 'skipped'] as $s): ?><option value="<?= $s ?>" <?= selected($s, $status) ?>><?= ucfirst($s) ?></option><?php endforeach; ?>
    </select>
  </form>
  <div class="table-wrap"><table class="table table-compact">
    <thead><tr><th>Time</th><th>Leadgen ID</th><th>Form</th><th>Channel</th><th>Result</th><th>Message</th></tr></thead>
    <tbody>
    <?php foreach ($p['data'] as $l): ?>
      <tr>
        <td class="nowrap small"><?= e(fmt_datetime($l['created_at'])) ?></td>
        <td class="mono xs"><?= $l['lead_id'] ? '<a href="' . e(url('/leads/' . $l['lead_id'])) . '">' . e($l['leadgen_id']) . '</a>' : e($l['leadgen_id'] ?: '—') ?></td>
        <td class="small"><?= e($formNames[$l['meta_form_id']] ?? '—') ?></td>
        <td><span class="pill"><?= e($l['channel']) ?></span></td>
        <td><?= badge(ucfirst($l['status']), ['synced' => '#10b981', 'duplicate' => '#64748b', 'failed' => '#ef4444', 'skipped' => '#f59e0b'][$l['status']]) ?></td>
        <td class="small"><?= e($l['message']) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$p['data']): ?><tr><td colspan="6"><div class="empty small">No log entries.</div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>
<div class="card">
  <div class="card-head"><h2>Recent webhook deliveries</h2></div>
  <div class="table-wrap"><table class="table table-compact">
    <thead><tr><th>Received</th><th>Leadgen ID</th><th>Status</th><th>Attempts</th><th>Details</th></tr></thead>
    <tbody>
    <?php foreach ($events as $ev): ?>
      <tr>
        <td class="small nowrap"><?= e(fmt_datetime($ev['received_at'])) ?></td>
        <td class="mono xs"><?= e($ev['leadgen_id']) ?></td>
        <td><?= badge(ucfirst($ev['status']), ['processed' => '#10b981', 'duplicate' => '#64748b', 'failed' => '#ef4444', 'pending' => '#0ea5e9', 'processing' => '#0ea5e9', 'ignored' => '#94a3b8'][$ev['status']] ?? '#64748b') ?></td>
        <td><?= (int) $ev['attempts'] ?></td>
        <td class="small"><?= e(str_limit($ev['error'], 120)) ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$events): ?><tr><td colspan="5"><div class="empty small">No webhook deliveries yet.</div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>
