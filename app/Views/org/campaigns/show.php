<?php
/**
 * @var array $c campaign @var array $recipients paginate() of campaign_recipients @var string $rstatus @var array $filters
 * @var ?array $preview audience count (draft / scheduled) @var int $pending @var string $audienceText @var ?array $template
 * @var ?string $creator @var string $orgName
 */
use App\Core\View;
use App\Services\Campaigns;

[$stLabel, $stColor] = Campaigns::STATUSES[$c['status']];
$total = (int) $c['total_recipients'];
$sent = (int) $c['sent_count'];
$failed = (int) $c['failed_count'];
$skipped = (int) $c['skipped_count'];
$processed = $sent + $failed + $skipped;
$pct = $total ? (int) round($processed * 100 / $total) : 0;
$sendable = $total - $skipped;
$editable = in_array($c['status'], ['draft', 'scheduled'], true);
$cancellable = in_array($c['status'], ['scheduled', 'sending'], true);
$q = is_scalar($filters['q'] ?? null) ? (string) $filters['q'] : '';
$sample = ['org_name' => $orgName] + Campaigns::PLACEHOLDERS;
?>
<style>
  .cmp-stats .stat { min-height: 0; gap: 10px; }
  .cmp-stats .stat-value { font-size: clamp(30px, 2.6vw, 40px); }
  .cmp-progress-bar { display: flex; height: 10px; border-radius: 999px; overflow: hidden; background: color-mix(in srgb, var(--text) 9%, transparent); }
  .cmp-progress-bar span { display: block; height: 100%; }
  .cmp-legend { display: flex; flex-wrap: wrap; gap: 6px 16px; margin-top: 10px; font-size: 12.5px; color: var(--text-2); }
  .cmp-legend i { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 6px; }
  .cmp-msg { border-radius: var(--radius-md); background: var(--surface); padding: 16px 18px; }
  .cmp-msg .subj { font-weight: 700; margin-bottom: 8px; }
  .cmp-msg .body { white-space: pre-wrap; word-break: break-word; font-size: 13.5px; line-height: 1.55; }
  .cmp-addr { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; color: var(--text-2); }
</style>

<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/campaigns')) ?>">Campaigns</a> <?= icon('chevron-right', 'sm') ?> <?= e(str_limit($c['name'], 60)) ?></div>
    <h1><?= e($c['name']) ?></h1>
    <div class="flex flex-wrap gap-sm mt-1 small muted">
      <?= badge($stLabel, $stColor) ?>
      <span class="pill"><?= icon(['email' => 'mail', 'whatsapp' => 'message-circle', 'sms' => 'smartphone'][$c['channel']] ?? 'send', 'sm') ?> <?= e(Campaigns::CHANNELS[$c['channel']]) ?></span>
      <?php if ($c['status'] === 'scheduled'): ?><span class="pill"><?= icon('calendar-clock', 'sm') ?> <?= e(fmt_datetime($c['scheduled_at'])) ?></span><?php endif; ?>
      <span><?= icon('users', 'sm') ?> <?= e($audienceText) ?></span>
    </div>
  </div>
  <div class="page-actions">
    <?php if ($editable && can('campaigns.edit')): ?><a class="btn" href="<?= e(url('/campaigns/' . $c['id'] . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a><?php endif; ?>
    <?php if ($editable && can('campaigns.send')): ?>
      <button class="btn" data-modal-open="m-schedule"><?= icon('calendar-clock', 'sm') ?> <?= $c['status'] === 'scheduled' ? 'Reschedule' : 'Schedule' ?></button>
      <form method="post" action="<?= e(url('/campaigns/' . $c['id'] . '/send')) ?>" class="inline-form" data-confirm="Send this campaign now<?= $preview ? ' to ' . number_format($preview['eligible']) . ' recipients' : '' ?>?">
        <?= csrf_field() ?><input type="hidden" name="mode" value="now">
        <button class="btn btn-primary"><?= icon('send', 'sm') ?> Send now</button>
      </form>
    <?php endif; ?>
    <?php if ($cancellable && can('campaigns.send')): ?>
      <form method="post" action="<?= e(url('/campaigns/' . $c['id'] . '/cancel')) ?>" class="inline-form" data-confirm="Cancel this campaign? Messages not yet sent will be skipped.">
        <?= csrf_field() ?><button class="btn btn-danger"><?= icon('octagon-x', 'sm') ?> Cancel campaign</button>
      </form>
    <?php endif; ?>
    <?php if ($c['status'] !== 'sending' && can('campaigns.delete')): ?>
      <div class="dropdown"><button class="btn btn-icon" data-dropdown aria-label="More actions"><?= icon('more-horizontal', 'sm') ?></button>
        <div class="dropdown-menu">
          <form method="post" action="<?= e(url('/campaigns/' . $c['id'] . '/delete')) ?>" data-confirm="Delete campaign &quot;<?= e($c['name']) ?>&quot;?"><?= csrf_field() ?><button class="text-danger"><?= icon('trash-2', 'sm') ?> Delete campaign</button></form>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>

<?php if ($preview !== null): ?>
<div class="card lime mb-2">
  <div class="card-body flex flex-wrap between">
    <div>
      <div class="small" style="opacity:.75"><?= $c['status'] === 'scheduled' ? 'Would receive it if sent now' : 'Will receive this campaign' ?></div>
      <div style="font-size:clamp(34px,3vw,46px);font-weight:500;letter-spacing:-.045em;line-height:1.1"><?= number_format($preview['eligible']) ?> <small style="font-size:14px;letter-spacing:0">recipients</small></div>
    </div>
    <div class="small" style="display:grid;grid-template-columns:auto auto;gap:4px 18px">
      <span>Matching records</span><strong><?= number_format($preview['matched']) ?></strong>
      <span>No marketing consent</span><strong><?= number_format($preview['no_consent']) ?></strong>
      <span>Missing / invalid address</span><strong><?= number_format($preview['invalid']) ?></strong>
      <span>Unsubscribed</span><strong><?= number_format($preview['unsubscribed']) ?></strong>
    </div>
  </div>
</div>
<?php else: ?>
<div class="grid grid-4 mb-2 cmp-stats">
  <div class="card stat dark">
    <div class="stat-top"><span class="stat-icon"><?= icon('users') ?></span><span class="stat-label">Recipients</span></div>
    <div class="stat-value"><?= number_format($total) ?></div>
    <div class="stat-delta"><?= $c['status'] === 'sending' ? number_format($pending) . ' still to send' : 'Captured when sending started' ?></div>
  </div>
  <div class="card stat lime">
    <div class="stat-top"><span class="stat-icon"><?= icon('check-circle-2') ?></span><span class="stat-label">Sent</span></div>
    <div class="stat-value"><?= number_format($sent) ?><?php if ($sendable > 0): ?><small><?= (int) round($sent * 100 / $sendable) ?>%</small><?php endif; ?></div>
    <div class="stat-delta"><?= $c['finished_at'] ? 'Finished ' . e(fmt_datetime($c['finished_at'])) : ($c['started_at'] ? 'Started ' . e(time_ago($c['started_at'])) : '') ?></div>
  </div>
  <div class="card stat">
    <div class="stat-top"><span class="stat-icon" <?= $failed ? 'style="background:color-mix(in srgb,var(--danger) 14%,var(--surface));color:var(--danger)"' : '' ?>><?= icon('x-circle') ?></span><span class="stat-label">Failed</span></div>
    <div class="stat-value"><?= number_format($failed) ?></div>
    <div class="stat-delta <?= $failed ? 'down' : '' ?>"><?= $failed ? 'See the error per recipient below' : 'No delivery errors' ?></div>
  </div>
  <div class="card stat">
    <div class="stat-top"><span class="stat-icon"><?= icon('user-x') ?></span><span class="stat-label">Skipped</span></div>
    <div class="stat-value"><?= number_format($skipped) ?></div>
    <div class="stat-delta">Unsubscribed, invalid address or cancelled</div>
  </div>
</div>
<div class="card mb-2">
  <div class="card-body">
    <div class="flex between small mb-1"><strong>Progress</strong><span class="muted"><?= $pct ?>% processed</span></div>
    <div class="cmp-progress-bar" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100">
      <?php if ($total): ?>
        <span style="width:<?= $sent * 100 / $total ?>%;background:var(--success)"></span>
        <span style="width:<?= $failed * 100 / $total ?>%;background:var(--danger)"></span>
        <span style="width:<?= $skipped * 100 / $total ?>%;background:var(--warning)"></span>
      <?php endif; ?>
    </div>
    <div class="cmp-legend">
      <span><i style="background:var(--success)"></i>Sent <?= number_format($sent) ?></span>
      <span><i style="background:var(--danger)"></i>Failed <?= number_format($failed) ?></span>
      <span><i style="background:var(--warning)"></i>Skipped <?= number_format($skipped) ?></span>
      <span><i style="background:color-mix(in srgb,var(--text) 20%,transparent)"></i>Pending <?= number_format($pending) ?></span>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="grid grid-sidebar">
  <div class="stack">
    <div class="card">
      <div class="card-head"><h2>Recipients</h2><span class="small subtle"><?= number_format($recipients['total']) ?> shown</span></div>
      <?php if ($total === 0 && $preview !== null): ?>
        <div class="empty"><?= icon('users') ?><h3>Not sent yet</h3><p>The recipient list is captured when sending starts, so it reflects the audience at that moment.</p></div>
      <?php else: ?>
      <form class="filters" method="get" action="<?= e(url('/campaigns/' . $c['id'])) ?>">
        <input type="search" name="q" class="grow" value="<?= e($q) ?>" placeholder="Search name or address…" aria-label="Search recipients">
        <select name="rstatus" data-autosubmit aria-label="Recipient status">
          <option value="">Any status</option>
          <?php foreach (Campaigns::RECIPIENT_STATUSES as $k => [$label]): ?><option value="<?= e($k) ?>" <?= selected($k, $rstatus) ?>><?= e($label) ?></option><?php endforeach; ?>
        </select>
        <?php if ($q !== '' || $rstatus !== ''): ?><a href="<?= e(url('/campaigns/' . $c['id'])) ?>" class="btn btn-sm btn-ghost">Reset</a><?php endif; ?>
      </form>
      <?php if (!$recipients['data']): ?>
        <div class="empty"><?= icon('search') ?><h3>No recipients match</h3><p>Try another status or search.</p></div>
      <?php else: ?>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Recipient</th><th>Status</th><th class="hide-sm">Detail</th></tr></thead>
          <tbody>
          <?php foreach ($recipients['data'] as $r): [$rl, $rc] = Campaigns::RECIPIENT_STATUSES[$r['status']]; $link = ['lead' => '/leads/', 'contact' => '/contacts/', 'customer' => '/customers/'][$r['entity_type']] . (int) $r['entity_id']; ?>
            <tr>
              <td><div class="cell-main"><div style="min-width:0">
                <a href="<?= e(url($link)) ?>"><?= e($r['name'] ?: 'Unnamed') ?></a>
                <div class="cmp-addr truncate"><?= e($r['address'] ?: '—') ?></div>
              </div></div></td>
              <td><?= badge($rl, $rc) ?></td>
              <td class="hide-sm small"><?= $r['status'] === 'sent' ? e(fmt_datetime($r['sent_at'])) : ($r['error'] ? '<span class="' . ($r['status'] === 'failed' ? 'text-danger' : 'muted') . '">' . e(str_limit($r['error'], 120)) . '</span>' : '<span class="subtle">—</span>') ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?= View::partial('partials/pagination', ['p' => $recipients]) ?>
      <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>

  <aside class="stack">
    <div class="card">
      <div class="card-head"><h2>Message</h2><span class="xs subtle">Preview with sample data</span></div>
      <div class="card-body">
        <div class="cmp-msg">
          <?php if ($c['channel'] === 'email'): ?><div class="subj"><?= e(Campaigns::render((string) $c['subject'], $sample)) ?></div><?php endif; ?>
          <?php if ($c['channel'] === 'whatsapp' && Campaigns::hasWaTemplate($c)): $waMsg = Campaigns::waTemplateMessage(Campaigns::waTemplateOf($c), $sample); ?>
            <div class="subj">WhatsApp template: <?= e($waMsg['template']) ?> (<?= e($waMsg['language']) ?>)</div>
            <div class="body"><?php foreach ($waMsg['params'] as $i => $p): ?>{{<?= $i + 1 ?>}} = <?= e($p) ?>
<?php endforeach; ?></div>
            <?php if (trim((string) $c['body']) !== ''): ?><div class="xs subtle mt-2">Internal note: <?= e((string) $c['body']) ?></div><?php endif; ?>
          <?php elseif ($c['channel'] === 'sms'): ?>
            <div class="body"><?= e(Campaigns::smsText((string) $c['body'], $sample, (int) ($c['sms_optout_suffix'] ?? 1) === 1)) ?></div>
          <?php else: ?>
            <div class="body"><?= e(Campaigns::render((string) $c['body'], $sample)) ?></div>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <div class="card">
      <div class="card-head"><h2>Details</h2></div>
      <div class="card-body">
        <dl class="kv">
          <dt>Channel</dt><dd><?= e(Campaigns::CHANNELS[$c['channel']]) ?></dd>
          <dt>Audience</dt><dd><?= e($audienceText) ?></dd>
          <dt>Template</dt><dd><?= $template ? e($template['name']) : '<span class="subtle">Custom message</span>' ?></dd>
          <dt>Created</dt><dd><?= e(fmt_datetime($c['created_at'])) ?><?= $creator ? ' · ' . e($creator) : '' ?></dd>
          <?php if ($c['scheduled_at']): ?><dt>Scheduled</dt><dd><?= e(fmt_datetime($c['scheduled_at'])) ?></dd><?php endif; ?>
          <?php if ($c['started_at']): ?><dt>Started</dt><dd><?= e(fmt_datetime($c['started_at'])) ?></dd><?php endif; ?>
          <?php if ($c['finished_at']): ?><dt>Finished</dt><dd><?= e(fmt_datetime($c['finished_at'])) ?></dd><?php endif; ?>
        </dl>
      </div>
    </div>
  </aside>
</div>

<?php if ($editable && can('campaigns.send')): ?>
<div class="modal-backdrop" id="m-schedule"><div class="modal sm">
  <form method="post" action="<?= e(url('/campaigns/' . $c['id'] . '/send')) ?>">
    <?= csrf_field() ?><input type="hidden" name="mode" value="schedule">
    <div class="modal-head"><h3>Schedule campaign</h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
    <div class="modal-body">
      <div class="field"><label for="scheduled_at">Send at (<?= e(org_tz()) ?>)</label>
        <input type="datetime-local" id="scheduled_at" name="scheduled_at" required value="<?= e(to_local_input($c['scheduled_at'] ?: gmdate('Y-m-d H:i:s', time() + 3600))) ?>"><?= error_for('scheduled_at') ?></div>
      <p class="muted small">The recipient list is captured at that time, using your data scope. Editing the campaign before then moves it back to draft.</p>
    </div>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary"><?= icon('calendar-clock', 'sm') ?> Schedule</button></div>
  </form>
</div></div>
<?php endif; ?>
