<?php
use App\Core\View;
use App\Services\Campaigns;

$f = $filters;
$fv = fn (string $k) => is_scalar($f[$k] ?? null) ? (string) $f[$k] : '';
$hasFilters = $fv('q') !== '' || $fv('channel') !== '';
$delivered = $stats['sent'] + $stats['failed'];
$rate = $delivered ? (int) round($stats['sent'] * 100 / $delivered) : null;
$channelIcons = ['email' => 'mail', 'whatsapp' => 'message-circle', 'sms' => 'smartphone'];
?>
<style>
  .cmp-stats .stat { min-height: 0; gap: 10px; }
  .cmp-stats .stat-value { font-size: clamp(30px, 2.6vw, 40px); }
  .cmp-count { display: inline-grid; place-items: center; min-width: 22px; height: 22px; padding: 0 7px; border-radius: 999px; background: var(--surface-3); color: var(--text-2); font-size: 11.5px; font-weight: 700; }
  .tabs .active .cmp-count { background: color-mix(in srgb, var(--on-ink) 18%, transparent); color: var(--on-ink); }
  .table .chip-icon { width: 34px; height: 34px; }
  .cmp-progress { min-width: 120px; }
  .cmp-progress .progress { margin-top: 5px; }
  .cmp-progress .progress > span.fail { background: var(--danger); }
</style>

<div class="page-head">
  <div>
    <h1>Campaigns</h1>
    <p><?= number_format($stats['total']) ?> campaign<?= $stats['total'] === 1 ? '' : 's' ?> · <?= number_format($stats['sent']) ?> messages delivered</p>
  </div>
  <div class="page-actions">
    <?php if (can('campaigns.edit')): ?><a href="<?= e(url('/campaigns/templates/create')) ?>" class="btn"><?= icon('file-plus', 'sm') ?> New template</a><?php endif; ?>
    <?php if (can('campaigns.create')): ?><a href="<?= e(url('/campaigns/create')) ?>" class="btn btn-primary"><?= icon('plus', 'sm') ?> New campaign</a><?php endif; ?>
  </div>
</div>

<?= View::partial('org/campaigns/_nav', ['active' => 'campaigns']) ?>

<div class="grid grid-4 mb-2 cmp-stats">
  <div class="card stat dark">
    <div class="stat-top"><span class="stat-icon"><?= icon('send') ?></span><span class="stat-label">Messages sent</span></div>
    <div class="stat-value"><?= number_format($stats['sent']) ?></div>
    <div class="stat-delta">Across all campaigns</div>
  </div>
  <div class="card stat lime">
    <div class="stat-top"><span class="stat-icon"><?= icon('gauge') ?></span><span class="stat-label">Delivery rate</span></div>
    <div class="stat-value"><?= $rate === null ? '—' : $rate . '<small>%</small>' ?></div>
    <div class="stat-delta"><?= number_format($stats['failed']) ?> failed</div>
  </div>
  <div class="card stat">
    <div class="stat-top"><span class="stat-icon"><?= icon('calendar-clock') ?></span><span class="stat-label">Scheduled</span></div>
    <div class="stat-value"><?= number_format($stats['scheduled']) ?></div>
    <div class="stat-delta"><?= number_format($stats['sending']) ?> sending now</div>
  </div>
  <div class="card stat">
    <div class="stat-top"><span class="stat-icon"><?= icon('user-x') ?></span><span class="stat-label">Skipped</span></div>
    <div class="stat-value"><?= number_format($stats['skipped']) ?></div>
    <div class="stat-delta">Unsubscribed or no valid address</div>
  </div>
</div>

<div class="tabs">
  <?php foreach ($tabs as $k => $label): $n = $k === '' ? array_sum($tabCounts) : ($tabCounts[$k] ?? 0); ?>
    <a href="<?= e(url('/campaigns') . qs(['status' => $k ?: null, 'page' => null])) ?>" class="<?= $tab === $k ? 'active' : '' ?>"><?= e($label) ?> <span class="cmp-count"><?= number_format($n) ?></span></a>
  <?php endforeach; ?>
</div>

<div class="card">
  <form class="filters" method="get" action="<?= e(url('/campaigns')) ?>">
    <?php if ($tab !== ''): ?><input type="hidden" name="status" value="<?= e($tab) ?>"><?php endif; ?>
    <input type="search" name="q" class="grow" value="<?= e($fv('q')) ?>" placeholder="Search campaigns…" aria-label="Search campaigns">
    <select name="channel" data-autosubmit aria-label="Channel">
      <option value="">Any channel</option>
      <?php foreach (Campaigns::CHANNELS as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $fv('channel')) ?>><?= e($label) ?></option><?php endforeach; ?>
    </select>
    <?php if ($hasFilters): ?><a href="<?= e(url('/campaigns', $tab !== '' ? ['status' => $tab] : [])) ?>" class="btn btn-sm btn-ghost">Reset</a><?php endif; ?>
  </form>

  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('megaphone') ?><h3>No campaigns yet</h3>
      <p><?= $hasFilters || $tab !== '' ? 'Nothing matches these filters.' : 'Reach a segment of your leads, contacts or customers by email, WhatsApp or SMS.' ?></p>
      <?php if (can('campaigns.create') && !$hasFilters && $tab === ''): ?><a class="btn btn-primary" href="<?= e(url('/campaigns/create')) ?>"><?= icon('plus', 'sm') ?> New campaign</a><?php endif; ?>
    </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Campaign</th><th>Status</th><th>Progress</th><th class="hide-sm">Recipients</th><th class="hide-sm">When</th></tr></thead>
      <tbody>
      <?php foreach ($p['data'] as $c):
          [$stLabel, $stColor] = Campaigns::STATUSES[$c['status']];
          $total = (int) $c['total_recipients'];
          $done = (int) $c['sent_count'] + (int) $c['failed_count'] + (int) $c['skipped_count'];
          $pct = $total ? (int) round($done * 100 / $total) : 0;
          $when = match ($c['status']) {
              'scheduled' => 'Scheduled ' . fmt_datetime($c['scheduled_at']),
              'sending' => 'Started ' . time_ago($c['started_at']),
              'sent', 'failed', 'cancelled' => 'Finished ' . fmt_date($c['finished_at']),
              default => 'Created ' . time_ago($c['created_at']),
          };
      ?>
        <tr>
          <td><div class="cell-main"><span class="chip-icon"><?= icon($channelIcons[$c['channel']] ?? 'send', 'sm') ?></span><div style="min-width:0">
            <a href="<?= e(url('/campaigns/' . $c['id'])) ?>"><?= e(str_limit($c['name'], 70)) ?></a>
            <div class="sub truncate"><?= e(Campaigns::CHANNELS[$c['channel']]) ?><?= $c['subject'] ? ' · ' . e(str_limit($c['subject'], 60)) : '' ?></div>
          </div></div></td>
          <td><?= badge($stLabel, $stColor) ?></td>
          <td class="cmp-progress small"><?php if ($total): ?><?= number_format((int) $c['sent_count']) ?> sent<?= (int) $c['failed_count'] ? ' · <span class="text-danger">' . number_format((int) $c['failed_count']) . ' failed</span>' : '' ?>
            <div class="progress" title="<?= $pct ?>% processed"><span style="width:<?= $pct ?>%"></span></div><?php else: ?><span class="subtle">—</span><?php endif; ?></td>
          <td class="hide-sm small"><?= $total ? number_format($total) : '<span class="subtle">Not sent yet</span>' ?></td>
          <td class="hide-sm small nowrap"><?= e($when) ?><?php if ($c['creator_name']): ?><div class="xs subtle"><?= e($c['creator_name']) ?></div><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= View::partial('partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>
