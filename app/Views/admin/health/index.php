<?php
$total24 = array_sum($events);
$failed24 = $events['failed'] ?? 0;
$errRate = (int) ($api['total'] ?? 0) > 0 ? round(100 * (int) $api['errors'] / (int) $api['total'], 1) : 0;
$colors = ['processed' => '#10b981', 'duplicate' => '#64748b', 'failed' => '#ef4444', 'pending' => '#0ea5e9', 'processing' => '#0ea5e9', 'ignored' => '#94a3b8'];
?>
<div class="page-head">
  <div><h1>Integration health</h1><p>Meta webhook deliveries, Graph API usage and each organization's connection status.</p></div>
  <div class="page-actions">
    <form method="post" action="<?= e(url('/admin/integration-health/retry-failed')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn"><?= icon('rotate-cw', 'sm') ?> Retry failed events</button></form>
    <a class="btn" href="<?= e(url('/admin/meta')) ?>"><?= icon('settings', 'sm') ?> Meta settings</a>
  </div>
</div>
<div class="grid grid-4 mb-2">
  <div class="card stat"><div class="stat-icon"><?= icon('webhook') ?></div><div><div class="stat-label">Webhooks (24h)</div><div class="stat-value"><?= number_format($total24) ?></div><div class="stat-delta <?= $failed24 ? 'down' : 'subtle' ?>"><?= number_format($failed24) ?> failed</div></div></div>
  <div class="card stat"><div class="stat-icon"><?= icon('activity') ?></div><div><div class="stat-label">Graph API calls (24h)</div><div class="stat-value"><?= number_format((int) ($api['total'] ?? 0)) ?></div><div class="stat-delta <?= $errRate > 5 ? 'down' : 'subtle' ?>"><?= $errRate ?>% errors · <?= (int) ($api['avg_ms'] ?? 0) ?> ms avg</div></div></div>
  <div class="card stat"><div class="stat-icon"><?= icon('building') ?></div><div><div class="stat-label">Orgs with Meta</div><div class="stat-value"><?= count($orgs) ?></div><div class="stat-delta subtle"><?= count(array_filter($orgs, fn ($o) => $o['bad_pages'] || $o['bad_accounts'])) ?> need attention</div></div></div>
  <div class="card stat"><div class="stat-icon"><?= icon('timer') ?></div><div><div class="stat-label">Last cron run</div><div class="stat-value" style="font-size:16px;margin-top:6px"><?= $cron ? e(time_ago($cron['created_at'])) : 'Never' ?></div><div class="stat-delta subtle">Reconciliation &amp; retries run via cron</div></div></div>
</div>
<div class="grid grid-2 mb-2">
  <div class="card"><div class="card-head"><h2>Webhook deliveries – last 24h (UTC)</h2></div><div class="card-body"><div class="chart-box sm"><canvas data-chart="<?= json_attr(['type' => 'bar', 'stacked' => true, 'labels' => $labels, 'datasets' => [['label' => 'OK', 'data' => $ok, 'color' => '#10b981'], ['label' => 'Failed', 'data' => $fail, 'color' => '#ef4444']]]) ?>"></canvas></div></div></div>
  <div class="card"><div class="card-head"><h2>Graph API endpoints (24h)</h2></div>
    <div class="table-wrap"><table class="table table-compact"><thead><tr><th>Endpoint</th><th class="right">Calls</th><th class="right">Avg ms</th></tr></thead><tbody>
    <?php foreach ($topEndpoints as $t): ?><tr><td class="mono xs"><?= e($t['endpoint']) ?></td><td class="right"><?= (int) $t['c'] ?></td><td class="right"><?= (int) $t['ms'] ?></td></tr><?php endforeach; ?>
    <?php if (!$topEndpoints): ?><tr><td colspan="3" class="small subtle">No API calls in the last 24 hours.</td></tr><?php endif; ?>
    </tbody></table></div>
  </div>
</div>
<div class="card mb-2">
  <div class="card-head"><h2>Organization connections</h2></div>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Organization</th><th>Accounts</th><th>Pages</th><th>Token expiry</th><th>Last lead</th><th>Failed (24h)</th><th>Health</th></tr></thead>
    <tbody>
    <?php foreach ($orgs as $o): $bad = $o['bad_pages'] || $o['bad_accounts']; ?>
      <tr>
        <td><a href="<?= e(url('/admin/organizations/' . $o['id'])) ?>"><strong><?= e($o['name']) ?></strong></a> <span class="xs subtle"><?= e($o['org_status']) ?></span></td>
        <td><?= (int) $o['accounts'] ?><?= $o['bad_accounts'] ? ' <span class="text-danger small">(' . (int) $o['bad_accounts'] . ' issue)</span>' : '' ?></td>
        <td><?= (int) $o['pages'] ?><?= $o['bad_pages'] ? ' <span class="text-danger small">(' . (int) $o['bad_pages'] . ' issue)</span>' : '' ?></td>
        <td class="small"><?= $o['token_expires'] ? e(fmt_date($o['token_expires'])) : 'No expiry' ?></td>
        <td class="small"><?= $o['last_lead'] ? e(time_ago($o['last_lead'])) : '—' ?></td>
        <td><?= (int) $o['failed_24h'] ?></td>
        <td><span class="status-dot <?= $bad ? 'err' : 'ok' ?>"></span></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$orgs): ?><tr><td colspan="7"><div class="empty small">No organization has connected Meta yet.</div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
</div>
<div class="card mb-2">
  <div class="card-head"><h2>Webhook events</h2>
    <form method="get" class="inline-form"><select name="status" data-autosubmit style="height:32px;width:auto" aria-label="Status filter"><option value="">All statuses</option><?php foreach (array_keys($colors) as $s): ?><option value="<?= $s ?>" <?= selected($s, $statusFilter) ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select></form>
  </div>
  <div class="table-wrap"><table class="table table-compact">
    <thead><tr><th>#</th><th>Received</th><th>Organization</th><th>Page / Leadgen</th><th>Status</th><th>Attempts</th><th>Details</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($p['data'] as $ev): ?>
      <tr>
        <td class="xs subtle"><?= (int) $ev['id'] ?></td>
        <td class="small nowrap"><?= e(fmt_datetime($ev['received_at'])) ?></td>
        <td class="small"><?= e($ev['org_name'] ?? '—') ?></td>
        <td class="mono xs"><?= e($ev['page_id']) ?><br><?= e($ev['leadgen_id']) ?></td>
        <td><?= badge(ucfirst($ev['status']), $colors[$ev['status']] ?? '#64748b') ?><?= !(int) $ev['signature_valid'] ? ' <span class="pill">bad signature</span>' : '' ?></td>
        <td><?= (int) $ev['attempts'] ?><?= $ev['next_attempt_at'] ? '<div class="xs subtle">next ' . e(time_ago($ev['next_attempt_at'])) . '</div>' : '' ?></td>
        <td class="small"><?= e(str_limit($ev['error'], 110)) ?></td>
        <td class="actions"><?php if ($ev['leadgen_id'] && (int) $ev['signature_valid'] && in_array($ev['status'], ['failed', 'ignored', 'pending'], true)): ?><button class="btn btn-xs" data-ajax-post="<?= e(url('/admin/integration-health/events/' . $ev['id'] . '/retry')) ?>" data-reload>Retry</button><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$p['data']): ?><tr><td colspan="8"><div class="empty small">No webhook events yet.</div></td></tr><?php endif; ?>
    </tbody>
  </table></div>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>
<div class="card">
  <div class="card-head"><h2>Recent Graph API errors</h2></div>
  <div class="table-wrap"><table class="table table-compact"><thead><tr><th>Time</th><th>Organization</th><th>Endpoint</th><th>HTTP</th><th>Code</th><th>Message</th></tr></thead><tbody>
  <?php foreach ($apiErrors as $er): ?>
    <tr><td class="small nowrap"><?= e(fmt_datetime($er['created_at'])) ?></td><td class="small"><?= e($er['org_name'] ?? 'Platform') ?></td><td class="mono xs"><?= e($er['method'] . ' ' . $er['endpoint']) ?></td><td><?= (int) $er['status_code'] ?></td><td><?= e($er['error_code']) ?></td><td class="small"><?= e(str_limit($er['error_message'], 120)) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$apiErrors): ?><tr><td colspan="6" class="small subtle">No errors recorded.</td></tr><?php endif; ?>
  </tbody></table></div>
</div>
