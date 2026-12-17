<?php
use App\Controllers\Admin\SystemController as S;
$pending = count(array_filter($migrations, fn ($d) => !$d));
$cronStale = !$lastCron || strtotime($lastCron . ' UTC') < time() - 15 * 60;
$cronUrl = url('/cron/run', ['key' => $cronKey ?: 'YOUR_CRON_KEY']);
?>
<div class="page-head"><div><h1>System status</h1><p>Server requirements, database, storage and scheduled jobs.</p></div>
  <div class="page-actions">
    <form method="post" action="<?= e(url('/admin/system/run-cron')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn" type="submit"><?= icon('play', 'sm') ?> Run cron now</button></form>
    <form method="post" action="<?= e(url('/admin/system/migrate')) ?>" class="inline-form" data-confirm="Run pending database migrations? Take a backup first." data-confirm-style="primary"><?= csrf_field() ?><button class="btn btn-primary" type="submit" <?= $pending ? '' : 'disabled' ?>><?= icon('database', 'sm') ?> Run migrations<?= $pending ? " ($pending)" : '' ?></button></form>
  </div>
</div>
<div class="grid grid-4 mb-2">
  <div class="card stat"><div class="stat-icon"><?= icon('cpu') ?></div><div><div class="stat-label">PHP</div><div class="stat-value" style="font-size:20px"><?= PHP_VERSION ?></div><div class="stat-delta subtle"><?= e(PHP_OS_FAMILY) ?></div></div></div>
  <div class="card stat"><div class="stat-icon"><?= icon('database') ?></div><div><div class="stat-label">Database</div><div class="stat-value" style="font-size:20px"><?= e(S::bytes($dbSize)) ?></div><div class="stat-delta subtle"><?= e($dbVersion) ?></div></div></div>
  <div class="card stat"><div class="stat-icon"><?= icon('hard-drive') ?></div><div><div class="stat-label">Uploads</div><div class="stat-value" style="font-size:20px"><?= e(S::bytes($storage)) ?></div><div class="stat-delta subtle"><?= e(S::bytes($free)) ?> free on disk</div></div></div>
  <div class="card stat"><div class="stat-icon" style="<?= $cronStale ? 'background:color-mix(in srgb,#ef4444 12%,transparent);color:#ef4444' : '' ?>"><?= icon('timer') ?></div><div><div class="stat-label">Last cron run</div><div class="stat-value" style="font-size:20px"><?= $lastCron ? e(time_ago($lastCron)) : 'Never' ?></div><div class="stat-delta <?= $cronStale ? 'down' : 'up' ?>"><?= $cronStale ? 'Not running — configure it below' : 'Healthy' ?></div></div></div>
</div>

<div class="grid grid-2 mb-2">
  <div class="card"><div class="card-head"><h2>Requirements</h2></div><div class="card-body">
    <ul class="list small">
      <?php foreach ($requirements as $label => $ok): ?><li><span class="status-dot <?= $ok ? 'ok' : 'err' ?>"></span> <?= e($label) ?></li><?php endforeach; ?>
      <?php foreach ($writable as $d => $ok): ?><li><span class="status-dot <?= $ok ? 'ok' : 'err' ?>"></span> <?= e($d) ?>/ writable</li><?php endforeach; ?>
      <?php foreach ($extensions as $ext => $ok): ?><li><span class="status-dot <?= $ok ? 'ok' : 'off' ?>"></span> <?= e($ext) ?> extension <span class="subtle">(optional)</span></li><?php endforeach; ?>
    </ul>
  </div></div>
  <div class="card"><div class="card-head"><h2>Cron job setup</h2></div><div class="card-body small">
    <p>Add <strong>one</strong> cron job in hPanel → Advanced → Cron Jobs running every minute (or every 5 minutes):</p>
    <label>Command (recommended)</label>
    <div class="copy-field mb-2"><input id="cron-cli" readonly value="<?= e('php ' . BASE_PATH . '/cron/cron.php') ?>"><button class="btn btn-sm" data-copy="cron-cli" type="button"><?= icon('copy', 'sm') ?></button></div>
    <label>Or URL (if CLI cron is unavailable)</label>
    <div class="copy-field"><input id="cron-url" readonly value="<?= e($cronUrl) ?>"><button class="btn btn-sm" data-copy="cron-url" type="button"><?= icon('copy', 'sm') ?></button></div>
    <p class="subtle mt-1">Cron delivers delayed automations, follow-up reminders, Meta lead reconciliation, webhook retries, token checks and subscription expiry.</p>
  </div></div>
</div>

<div class="grid grid-sidebar">
  <div class="card"><div class="card-head"><h2>Recent cron runs</h2></div><div class="table-wrap"><table class="table table-compact">
    <thead><tr><th>When</th><th>Task</th><th>Status</th><th>Message</th><th class="right">ms</th></tr></thead>
    <tbody>
    <?php foreach ($cron as $c): ?><tr><td class="small nowrap"><?= e(time_ago($c['created_at'])) ?></td><td><code><?= e($c['task']) ?></code></td><td><?= badge($c['status'], $c['status'] === 'ok' ? '#10b981' : '#ef4444') ?></td><td class="small"><?= e(str_limit($c['message'], 90)) ?></td><td class="right small"><?= (int) $c['duration_ms'] ?></td></tr><?php endforeach; ?>
    <?php if (!$cron): ?><tr><td colspan="5" class="center subtle">No cron runs recorded yet.</td></tr><?php endif; ?>
    </tbody></table></div></div>
  <div class="card"><div class="card-head"><h2>Migrations</h2><?= $pending ? badge("$pending pending", '#f59e0b') : badge('Up to date', '#10b981') ?></div><div class="card-body">
    <ul class="list small"><?php foreach ($migrations as $m => $ok): ?><li><span class="status-dot <?= $ok ? 'ok' : 'warn' ?>"></span> <code><?= e($m) ?></code></li><?php endforeach; ?></ul>
  </div></div>
</div>
