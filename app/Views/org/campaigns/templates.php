<?php
/** @var array $p paginate() of message_templates @var array $filters */
use App\Core\View;
use App\Services\Campaigns;

$fv = fn (string $k) => is_scalar($filters[$k] ?? null) ? (string) $filters[$k] : '';
$hasFilters = $fv('q') !== '' || $fv('channel') !== '';
$canEdit = can('campaigns.edit');
?>
<div class="page-head">
  <div>
    <h1>Message templates</h1>
    <p>Reusable email, WhatsApp and SMS messages with personalised placeholders</p>
  </div>
  <div class="page-actions">
    <?php if ($canEdit): ?><a href="<?= e(url('/campaigns/templates/create')) ?>" class="btn btn-primary"><?= icon('plus', 'sm') ?> New template</a><?php endif; ?>
  </div>
</div>

<?= View::partial('org/campaigns/_nav', ['active' => 'templates']) ?>

<div class="card">
  <form class="filters" method="get" action="<?= e(url('/campaigns/templates')) ?>">
    <input type="search" name="q" class="grow" value="<?= e($fv('q')) ?>" placeholder="Search templates…" aria-label="Search templates">
    <select name="channel" data-autosubmit aria-label="Channel">
      <option value="">Any channel</option>
      <?php foreach (Campaigns::CHANNELS as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $fv('channel')) ?>><?= e($label) ?></option><?php endforeach; ?>
    </select>
    <?php if ($hasFilters): ?><a href="<?= e(url('/campaigns/templates')) ?>" class="btn btn-sm btn-ghost">Reset</a><?php endif; ?>
  </form>
  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('file-text') ?><h3>No templates</h3>
      <p><?= $hasFilters ? 'Nothing matches these filters.' : 'Save a message once and reuse it across campaigns.' ?></p>
      <?php if ($canEdit && !$hasFilters): ?><a class="btn btn-primary" href="<?= e(url('/campaigns/templates/create')) ?>"><?= icon('plus', 'sm') ?> New template</a><?php endif; ?>
    </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Template</th><th>Channel</th><th class="hide-sm">Updated</th><th class="right">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($p['data'] as $t): ?>
        <tr>
          <td><div class="cell-main"><div style="min-width:0">
            <?php if ($canEdit): ?><a href="<?= e(url('/campaigns/templates/' . $t['id'] . '/edit')) ?>"><?= e($t['name']) ?></a><?php else: ?><strong><?= e($t['name']) ?></strong><?php endif; ?>
            <div class="sub truncate" style="max-width:520px"><?= e(str_limit($t['subject'] ?: $t['body'], 110)) ?></div>
          </div></div></td>
          <td><?= badge(Campaigns::CHANNELS[$t['channel']], ['email' => '#2f80d1', 'whatsapp' => '#1f9d6b', 'sms' => '#7c3aed'][$t['channel']]) ?></td>
          <td class="hide-sm small nowrap"><?= e(time_ago($t['updated_at'])) ?><?php if ($t['creator_name']): ?><div class="xs subtle"><?= e($t['creator_name']) ?></div><?php endif; ?></td>
          <td class="right nowrap">
            <?php if (can('campaigns.create')): ?><a class="btn btn-sm" href="<?= e(url('/campaigns/create', ['template_id' => $t['id']])) ?>"><?= icon('send', 'sm') ?> Use</a><?php endif; ?>
            <?php if ($canEdit): ?>
              <form method="post" action="<?= e(url('/campaigns/templates/' . $t['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete template &quot;<?= e($t['name']) ?>&quot;?"><?= csrf_field() ?><button class="btn btn-sm btn-ghost" aria-label="Delete template"><?= icon('trash-2', 'sm') ?></button></form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= View::partial('partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>
