<?php
use App\Services\Meta\LeadIngestor;

$selectedPages = array_filter($pages, fn ($p) => (int) $p['is_selected'] === 1);
$healthy = $accounts && !array_filter($accounts, fn ($a) => $a['status'] !== 'active') && !array_filter($selectedPages, fn ($p) => $p['status'] === 'error' || !(int) $p['is_subscribed']);
$labels = [];
$fb = [];
$ig = [];
$byDay = [];
foreach ($chart as $r) {
    $byDay[$r['d']] = $r;
}
for ($i = 29; $i >= 0; $i--) {
    $d = gmdate('Y-m-d', strtotime("-$i days"));
    $labels[] = date('M j', strtotime($d));
    $fb[] = (int) ($byDay[$d]['fb'] ?? 0);
    $ig[] = (int) ($byDay[$d]['ig'] ?? 0);
}
?>
<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/integrations')) ?>">Integrations</a> <?= icon('chevron-right', 'sm') ?> Facebook &amp; Instagram Leads</div>
    <h1>Facebook &amp; Instagram Lead Ads</h1>
    <p>Leads submitted on your Meta lead forms arrive here in real time via webhooks, with scheduled reconciliation as a safety net.</p>
  </div>
  <div class="page-actions">
    <a href="<?= e(url('/integrations/meta/logs')) ?>" class="btn"><?= icon('scroll-text', 'sm') ?> Sync log</a>
    <?php if ($canManage && $selectedPages): ?>
      <form method="post" action="<?= e(url('/integrations/meta/sync')) ?>" class="inline-form flex gap-sm">
        <?= csrf_field() ?>
        <select name="days" class="btn-sm" style="height:36px;width:auto" aria-label="Sync range">
          <option value="1">Last 24 hours</option><option value="2" selected>Last 2 days</option><option value="7">Last 7 days</option><option value="30">Last 30 days</option><option value="90">Last 90 days</option>
        </select>
        <button class="btn btn-primary"><?= icon('refresh-cw', 'sm') ?> Sync now</button>
      </form>
    <?php endif; ?>
  </div>
</div>

<?php if (!$configured): ?>
  <div class="alert alert-warning"><?= icon('alert-triangle') ?><div><strong>Meta App not configured.</strong> The platform administrator must add the Meta App ID and App Secret (Super Admin → Meta App &amp; Webhooks) before organizations can connect Facebook.</div></div>
<?php endif; ?>

<div class="grid grid-4 mb-2">
  <div class="card stat"><div class="stat-icon"><?= icon('inbox') ?></div><div><div class="stat-label">Total Meta leads</div><div class="stat-value"><?= number_format($stats['total']) ?></div><div class="stat-delta subtle"><span class="platform-fb">FB <?= number_format($stats['facebook']) ?></span> · <span class="platform-ig">IG <?= number_format($stats['instagram']) ?></span></div></div></div>
  <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,var(--success) 12%,transparent);color:var(--success)"><?= icon('check-circle-2') ?></div><div><div class="stat-label">Synced successfully</div><div class="stat-value"><?= number_format($stats['synced']) ?></div><div class="stat-delta subtle"><?= number_format($stats['duplicates']) ?> duplicates prevented</div></div></div>
  <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,var(--danger) 12%,transparent);color:var(--danger)"><?= icon('x-circle') ?></div><div><div class="stat-label">Failed</div><div class="stat-value"><?= number_format($stats['failed']) ?></div><div class="stat-delta subtle"><?= number_format($stats['skipped']) ?> skipped (disabled forms)</div></div></div>
  <div class="card stat"><div class="stat-icon" style="background:color-mix(in srgb,var(--info) 12%,transparent);color:var(--info)"><?= icon('clock') ?></div><div><div class="stat-label">Last synchronisation</div><div class="stat-value" style="font-size:16px;margin-top:6px"><?= $stats['last_sync'] ? e(time_ago($stats['last_sync'])) : 'Never' ?></div><div class="stat-delta subtle">Last webhook: <?= $stats['last_webhook'] ? e(time_ago($stats['last_webhook'])) : '—' ?></div></div></div>
</div>

<div class="grid grid-sidebar">
  <div class="stack">
    <div class="tabs">
      <button class="active" data-tab="overview">Overview</button>
      <button data-tab="pages">Pages (<?= count($selectedPages) ?>/<?= count($pages) ?>)</button>
      <button data-tab="forms">Lead forms (<?= $stats['forms'] ?>)</button>
    </div>

    <div class="tab-panel active" id="overview">
      <div class="card">
        <div class="card-head"><h2>Meta leads – last 30 days</h2></div>
        <div class="card-body"><div class="chart-box sm"><canvas data-chart="<?= json_attr(['type' => 'bar', 'stacked' => true, 'labels' => $labels, 'datasets' => [['label' => 'Facebook', 'data' => $fb, 'color' => '#1877f2'], ['label' => 'Instagram', 'data' => $ig, 'color' => '#e1306c']]]) ?>"></canvas></div></div>
      </div>
      <div class="card">
        <div class="card-head"><h2>Recent sync activity</h2><a href="<?= e(url('/integrations/meta/logs')) ?>" class="small">View all</a></div>
        <?php if (!$logs): ?>
          <div class="empty"><?= icon('radio-tower') ?><h3>No leads synced yet</h3><p>Once a page is connected, new Lead Ads submissions appear here within seconds.</p></div>
        <?php else: ?>
        <div class="table-wrap"><table class="table table-compact">
          <thead><tr><th>When</th><th>Lead</th><th>Form</th><th>Channel</th><th>Result</th></tr></thead>
          <tbody>
          <?php foreach ($logs as $l): $c = ['synced' => '#10b981', 'duplicate' => '#64748b', 'failed' => '#ef4444', 'skipped' => '#f59e0b'][$l['status']]; ?>
            <tr>
              <td class="nowrap small"><?= e(time_ago($l['created_at'])) ?></td>
              <td><?= $l['lead_id'] && $l['full_name'] ? '<a href="' . e(url('/leads/' . $l['lead_id'])) . '">' . e($l['full_name']) . '</a>' : '<span class="subtle mono">' . e($l['leadgen_id'] ?: '—') . '</span>' ?></td>
              <td class="small"><?= e($l['form_name'] ?? '—') ?></td>
              <td><span class="pill"><?= e($l['channel']) ?></span></td>
              <td><?= badge(ucfirst($l['status']), $c) ?> <span class="xs subtle"><?= e(str_limit($l['message'], 60)) ?></span></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php endif; ?>
      </div>
    </div>

    <div class="tab-panel" id="pages">
      <div class="card">
        <div class="card-head"><h2>Facebook Pages</h2><?php if ($pageLimit !== null): ?><span class="small subtle">Plan allows <?= (int) $pageLimit ?> page(s)</span><?php endif; ?></div>
        <?php if (!$pages): ?>
          <div class="empty"><?= icon('facebook') ?><h3>No pages yet</h3><p>Connect a Facebook account that manages your Pages to list them here.</p></div>
        <?php else: ?>
        <form method="post" action="<?= e(url('/integrations/meta/pages')) ?>">
          <?= csrf_field() ?>
          <div class="table-wrap"><table class="table">
            <thead><tr><th style="width:40px"></th><th>Page</th><th>Instagram</th><th>Webhook</th><th>Last sync</th><th class="right">Actions</th></tr></thead>
            <tbody>
            <?php foreach ($pages as $p): ?>
              <tr>
                <td><input type="checkbox" name="pages[]" value="<?= (int) $p['id'] ?>" <?= checked($p['is_selected']) ?> <?= $canManage ? '' : 'disabled' ?> aria-label="Connect <?= e($p['name']) ?>"></td>
                <td><div class="cell-main">
                  <?php if ($p['picture_url']): ?><img src="<?= e($p['picture_url']) ?>" alt="" class="avatar sm" referrerpolicy="no-referrer"><?php else: ?><span class="avatar sm"><?= e(initials($p['name'])) ?></span><?php endif; ?>
                  <div><strong><?= e($p['name']) ?></strong><div class="sub"><?= e($p['category']) ?> · ID <?= e($p['page_id']) ?></div>
                  <?php if ($p['last_error']): ?><div class="xs text-danger"><?= e(str_limit($p['last_error'], 90)) ?></div><?php endif; ?></div>
                </div></td>
                <td class="small"><?= $p['instagram_username'] ? '<span class="platform-ig">@' . e($p['instagram_username']) . '</span>' : '<span class="subtle">Not linked</span>' ?></td>
                <td>
                  <?php if (!$p['is_selected']): ?><span class="status-dot off"></span> <span class="small subtle">Not connected</span>
                  <?php elseif ($p['status'] === 'error'): ?><span class="status-dot err"></span> <span class="small">Error</span>
                  <?php elseif ($p['is_subscribed']): ?><span class="status-dot ok"></span> <span class="small">Subscribed</span>
                  <?php else: ?><span class="status-dot warn"></span> <span class="small">Not subscribed</span><?php endif; ?>
                </td>
                <td class="small"><?= $p['last_synced_at'] ? e(time_ago($p['last_synced_at'])) : '—' ?></td>
                <td class="actions">
                  <?php if ($canManage && $p['is_selected']): ?>
                    <button type="button" class="btn btn-xs" data-ajax-post="<?= e(url('/integrations/meta/pages/' . $p['id'] . '/refresh-forms')) ?>" data-reload><?= icon('list-restart', 'sm') ?> Forms</button>
                    <button type="button" class="btn btn-xs" data-ajax-post="<?= e(url('/integrations/meta/pages/' . $p['id'] . '/resubscribe')) ?>" data-reload><?= icon('webhook', 'sm') ?> Resubscribe</button>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php if ($canManage): ?><div class="card-foot flex between"><span class="small muted">Checked pages are subscribed to the <code>leadgen</code> webhook. Unchecking unsubscribes them.</span><button class="btn btn-primary btn-sm">Save page selection</button></div><?php endif; ?>
        </form>
        <?php endif; ?>
      </div>
    </div>

    <div class="tab-panel" id="forms">
      <?php if (!$forms): ?>
        <div class="card"><div class="empty"><?= icon('file-text') ?><h3>No lead forms</h3><p>Forms are fetched automatically when you connect a page. Use “Forms” on a page to refresh.</p></div></div>
      <?php endif; ?>
      <?php foreach ($forms as $f):
          $questions = json_decode((string) $f['questions'], true) ?: [];
          $mapping = json_decode((string) $f['field_mapping'], true) ?: [];
      ?>
        <div class="card">
          <div class="card-head">
            <div>
              <h3><?= e($f['name']) ?> <?php if (!$f['is_selected']): ?><span class="pill">page not connected</span><?php endif; ?></h3>
              <div class="xs subtle"><?= e($f['page_name']) ?> · Form ID <?= e($f['form_id']) ?> · <?= e($f['meta_status'] ?? '') ?> · <?= (int) $f['leads_count'] ?> leads<?= $f['last_lead_at'] ? ' · last ' . e(time_ago($f['last_lead_at'])) : '' ?></div>
            </div>
            <?= $f['is_enabled'] ? badge('Importing', '#10b981') : badge('Paused', '#f59e0b') ?>
          </div>
          <form method="post" action="<?= e(url('/integrations/meta/forms/' . $f['id'])) ?>" class="card-body">
            <?= csrf_field() ?>
            <div class="form-grid-3">
              <div class="field"><label>Import leads from this form</label><label class="switch"><input type="checkbox" name="is_enabled" value="1" <?= checked($f['is_enabled']) ?> <?= $canManage ? '' : 'disabled' ?>><span class="track"></span><span class="small">Enabled</span></label></div>
              <div class="field"><label>Initial status</label><select name="default_status_id" <?= $canManage ? '' : 'disabled' ?>><option value="">Default status</option><?php foreach ($statuses as $s): ?><option value="<?= (int) $s['id'] ?>" <?= selected($s['id'], $f['default_status_id']) ?>><?= e($s['name']) ?></option><?php endforeach; ?></select></div>
              <div class="field"><label>Assignment rule</label><select name="assignment_rule_id" <?= $canManage ? '' : 'disabled' ?>><option value="">Evaluate all rules</option><?php foreach ($rules as $r): ?><option value="<?= (int) $r['id'] ?>" <?= selected($r['id'], $f['assignment_rule_id']) ?>>Prefer: <?= e($r['name']) ?></option><?php endforeach; ?></select></div>
              <?php if ($products): ?><div class="field"><label>Product / service</label><select name="default_product_id" <?= $canManage ? '' : 'disabled' ?>><option value="">—</option><?php foreach ($products as $pr): ?><option value="<?= (int) $pr['id'] ?>" <?= selected($pr['id'], $f['default_product_id']) ?>><?= e($pr['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
            </div>
            <?php if ($questions): ?>
              <details <?= $mapping ? 'open' : '' ?>>
                <summary class="small" style="cursor:pointer;font-weight:600">Field mapping (<?= count($questions) ?> questions)</summary>
                <div class="table-wrap mt-1"><table class="table table-compact">
                  <thead><tr><th>Meta question</th><th>Key</th><th>Save to CRM field</th></tr></thead>
                  <tbody>
                  <?php foreach ($questions as $q): $k = (string) $q['key']; $auto = LeadIngestor::STANDARD_MAP[strtolower($k)] ?? ''; $cur = $mapping[$k] ?? ''; ?>
                    <tr>
                      <td><?= e($q['label']) ?></td><td class="mono xs subtle"><?= e($k) ?></td>
                      <td><select name="mapping[<?= e($k) ?>]" style="height:32px" <?= $canManage ? '' : 'disabled' ?>>
                        <option value=""><?= $auto ? 'Automatic → ' . e(LeadIngestor::MAPPABLE[$auto] ?? $auto) : 'Automatic → description' ?></option>
                        <optgroup label="Lead fields"><?php foreach (LeadIngestor::MAPPABLE as $mk => $ml): ?><option value="<?= e($mk) ?>" <?= selected($mk, $cur) ?>><?= e($ml) ?></option><?php endforeach; ?></optgroup>
                        <?php if ($customFields): ?><optgroup label="Custom fields"><?php foreach ($customFields as $cf): ?><option value="custom.<?= e($cf['field_key']) ?>" <?= selected('custom.' . $cf['field_key'], $cur) ?>><?= e($cf['label']) ?></option><?php endforeach; ?></optgroup><?php endif; ?>
                        <option value="__ignore" <?= selected('__ignore', $cur) ?>>Do not import</option>
                      </select></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table></div>
                <p class="xs subtle mt-1">All answers are also stored verbatim on the lead (“Lead form answers”).</p>
              </details>
            <?php endif; ?>
            <?php if ($canManage): ?><div class="form-actions"><button class="btn btn-primary btn-sm">Save form settings</button></div><?php endif; ?>
          </form>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <aside class="stack">
    <div class="card">
      <div class="card-head"><h2>Connection</h2>
        <?php if (!$accounts): ?><span class="status-dot off"></span><?php elseif ($healthy): ?><span class="flex small"><span class="status-dot ok"></span> Healthy</span><?php else: ?><span class="flex small"><span class="status-dot warn"></span> Attention</span><?php endif; ?>
      </div>
      <div class="card-body">
        <?php if (!$accounts): ?>
          <p class="muted small">Connect the Facebook account that manages your Pages and Lead Ads. You'll choose which Pages to sync on the next step.</p>
          <?php if ($canManage): ?><a href="<?= e(url('/integrations/meta/connect')) ?>" class="btn btn-fb w-full <?= $configured ? '' : 'disabled' ?>"><?= icon('facebook', 'sm') ?> Continue with Facebook</a><?php endif; ?>
        <?php else: ?>
          <?php foreach ($accounts as $a): ?>
            <div class="flex between mb-1">
              <div class="flex"><span class="avatar" style="background:#1877f2;color:#fff"><?= icon('facebook', 'sm') ?></span>
                <div><strong><?= e($a['fb_user_name']) ?></strong><div class="xs subtle">Connected <?= e(time_ago($a['created_at'])) ?><?= $a['connected_by_name'] ? ' by ' . e($a['connected_by_name']) : '' ?></div></div></div>
              <?= ['active' => badge('Active', '#10b981'), 'expired' => badge('Expired', '#ef4444'), 'revoked' => badge('Revoked', '#ef4444'), 'error' => badge('Error', '#f59e0b')][$a['status']] ?>
            </div>
            <dl class="kv small mb-1">
              <dt>Token expires</dt><dd><?= $a['token_expires_at'] ? e(fmt_date($a['token_expires_at'])) : 'Never (page tokens)' ?></dd>
              <dt>Last checked</dt><dd><?= $a['last_checked_at'] ? e(time_ago($a['last_checked_at'])) : '—' ?></dd>
              <dt>Permissions</dt><dd class="xs"><?= e(str_replace(',', ', ', (string) $a['scopes'])) ?: '—' ?></dd>
            </dl>
            <?php if ($a['last_error']): ?><div class="alert alert-error small"><?= icon('alert-circle', 'sm') ?><div><?= e($a['last_error']) ?></div></div><?php endif; ?>
            <?php if ($canManage): ?>
              <div class="flex flex-wrap gap-sm mb-2">
                <button class="btn btn-sm" data-ajax-post="<?= e(url('/integrations/meta/accounts/' . $a['id'] . '/check')) ?>" data-reload><?= icon('stethoscope', 'sm') ?> Check health</button>
                <a href="<?= e(url('/integrations/meta/connect')) ?>" class="btn btn-sm"><?= icon('rotate-cw', 'sm') ?> Reconnect</a>
                <form method="post" action="<?= e(url('/integrations/meta/accounts/' . $a['id'] . '/disconnect')) ?>" class="inline-form" data-confirm="Disconnect this Facebook account? Pages will be unsubscribed and new leads will stop arriving. Existing leads are kept."><?= csrf_field() ?><button class="btn btn-sm btn-ghost text-danger"><?= icon('unplug', 'sm') ?> Disconnect</button></form>
              </div>
            <?php endif; ?>
          <?php endforeach; ?>
          <?php if ($canManage): ?><a href="<?= e(url('/integrations/meta/connect')) ?>" class="btn btn-sm w-full"><?= icon('plus', 'sm') ?> Connect another Facebook account</a><?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-head"><h2>Health checklist</h2></div>
      <div class="card-body small">
        <ul class="list">
          <li><span class="status-dot <?= $configured ? 'ok' : 'err' ?>"></span> Platform Meta App configured</li>
          <li><span class="status-dot <?= $webhookOk ? 'ok' : 'warn' ?>"></span> Webhook endpoint verified by Meta</li>
          <li><span class="status-dot <?= $accounts ? 'ok' : 'off' ?>"></span> Facebook account connected</li>
          <li><span class="status-dot <?= $selectedPages ? 'ok' : 'off' ?>"></span> <?= count($selectedPages) ?> page(s) subscribed to leadgen</li>
          <li><span class="status-dot <?= $stats['forms'] ? 'ok' : 'off' ?>"></span> <?= (int) $stats['forms'] ?> active lead form(s)</li>
          <li><span class="status-dot <?= $stats['last_webhook'] ? 'ok' : 'off' ?>"></span> Last webhook <?= $stats['last_webhook'] ? e(time_ago($stats['last_webhook'])) : 'not received yet' ?></li>
        </ul>
        <p class="xs subtle mt-1">Tip: use Meta's <a href="https://developers.facebook.com/tools/lead-ads-testing" target="_blank" rel="noopener noreferrer">Lead Ads Testing Tool</a> to send a test lead to a connected page.</p>
      </div>
    </div>
  </aside>
</div>
