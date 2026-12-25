<?php
/** @var array $org @var string $slug @var array $identity @var array $ticket @var array $thread (public replies only) */
use App\Services\Helpdesk;

$t = $ticket;
$base = '/portal/' . $slug;
[$stLabel, $stColor] = Helpdesk::STATUSES[$t['status']] ?? [ucfirst($t['status']), '#8f948c'];
$brandName = $org['custom_crm_name'] ?: $org['name'];
$requester = $t['requester_name'] ?: ($t['requester_email'] ?: 'You');
?>
<div class="breadcrumb mb-2"><a href="<?= e(url($base . '/home')) ?>">Home</a> <?= icon('chevron-right', 'sm') ?> <?= e($t['number']) ?></div>
<section class="portal-hero">
  <h1><?= e($t['subject']) ?></h1>
  <div class="flex flex-wrap gap-sm small muted"><span><?= e($t['number']) ?></span><?= badge($stLabel, $stColor) ?><span>Opened <?= e(fmt_datetime($t['created_at'])) ?></span></div>
</section>

<div class="card">
  <div class="card-head"><h2>Conversation</h2></div>
  <div class="card-body">
    <div class="portal-thread">
      <?php if (trim((string) $t['description']) !== ''): ?>
      <div class="portal-msg mine">
        <div class="meta"><strong><?= e($requester) ?></strong><span><?= e(fmt_datetime($t['created_at'])) ?></span></div>
        <div class="body"><?= e($t['description']) ?></div>
      </div>
      <?php endif; ?>
      <?php foreach ($thread as $r): $mine = $r['user_id'] === null; ?>
      <div class="portal-msg<?= $mine ? ' mine' : '' ?>">
        <div class="meta"><strong><?= e($mine ? 'You' : (($r['user_name'] ?? '') !== '' ? $r['user_name'] . ' · ' . $brandName : $brandName)) ?></strong><span><?= e(fmt_datetime($r['created_at'])) ?></span></div>
        <div class="body"><?= e($r['body']) ?></div>
      </div>
      <?php endforeach; ?>
      <?php if (!$thread && trim((string) $t['description']) === ''): ?><p class="portal-empty">No messages yet.</p><?php endif; ?>
    </div>

    <?php if ($t['status'] !== 'closed'): ?>
    <form method="post" action="<?= e(url($base . '/tickets/' . $t['id'] . '/reply')) ?>" class="mt-3">
      <?= csrf_field() ?>
      <div class="field"><label for="reply-body">Your reply</label><textarea id="reply-body" name="body" rows="5" maxlength="20000" required></textarea></div>
      <button class="btn btn-primary" type="submit"><?= icon('send', 'sm') ?> Send reply</button>
    </form>
    <?php else: ?>
    <p class="portal-empty mt-2">This ticket is closed. Open a new ticket from the home page if you need more help.</p>
    <?php endif; ?>
  </div>
</div>
