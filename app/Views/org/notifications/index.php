<?php use App\Core\View; ?>
<div class="page-head">
  <div><h1>Notifications</h1><p>Assignments, reminders and automation alerts.</p></div>
  <div class="page-actions">
    <div class="seg">
      <a href="<?= e(url('/notifications')) ?>" class="<?= $filter !== 'unread' ? 'active' : '' ?>">All</a>
      <a href="<?= e(url('/notifications?filter=unread')) ?>" class="<?= $filter === 'unread' ? 'active' : '' ?>">Unread</a>
    </div>
    <form method="post" action="<?= e(url('/notifications/read-all')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn"><?= icon('check-check', 'sm') ?> Mark all read</button></form>
  </div>
</div>
<div class="card">
  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('bell-off') ?><h3>No notifications</h3><p>You're all caught up.</p></div>
  <?php else: ?>
    <?php foreach ($p['data'] as $n): ?>
      <a class="notif-item <?= $n['read_at'] ? '' : 'unread' ?>" href="<?= e(url('/notifications/' . $n['id'] . '/open')) ?>">
        <div class="flex between"><div class="t"><?= e($n['title']) ?></div><div class="xs subtle nowrap"><?= e(time_ago($n['created_at'])) ?></div></div>
        <?php if ($n['body']): ?><div class="b"><?= e($n['body']) ?></div><?php endif; ?>
      </a>
    <?php endforeach; ?>
    <?= View::partial('partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>
