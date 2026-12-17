<?php
$statusColors = ['open' => '#3b82f6', 'won' => '#10b981', 'lost' => '#ef4444'];
?>
<?php if (!empty($stats)): ?>
<div class="card"><div class="card-body">
  <div class="grid grid-3" style="gap:10px">
    <?php foreach ($stats as $l => $v): ?><div><div class="xs subtle"><?= e($l) ?></div><div style="font-weight:700;font-size:16px"><?= e($v) ?></div></div><?php endforeach; ?>
  </div>
  <?php if (!empty($leadLink) || !empty($contactLink)): ?>
    <div class="flex mt-1 small"><?php if (!empty($contactLink)): ?><a href="<?= e(url($contactLink)) ?>"><?= icon('contact', 'sm') ?> Primary contact</a><?php endif; ?><?php if (!empty($leadLink)): ?><a href="<?= e(url($leadLink)) ?>"><?= icon('users-round', 'sm') ?> Original lead</a><?php endif; ?></div>
  <?php endif; ?>
</div></div>
<?php endif; ?>

<?php if (isset($contacts)): ?>
<div class="card">
  <div class="card-head"><h3>Contacts (<?= count($contacts) ?>)</h3><?php if (!empty($addContactUrl)): ?><a class="btn btn-xs" href="<?= e(url($addContactUrl)) ?>"><?= icon('plus', 'sm') ?> Add</a><?php endif; ?></div>
  <div class="card-body" style="padding-top:4px;padding-bottom:4px">
    <?php if (!$contacts): ?><div class="small subtle" style="padding:10px 0">No contacts yet.</div><?php endif; ?>
    <ul class="list"><?php foreach ($contacts as $c): ?>
      <li><span class="avatar sm"><?= e(initials($c['first_name'] . ' ' . $c['last_name'])) ?></span><div style="min-width:0"><a href="<?= e(url('/contacts/' . $c['id'])) ?>"><?= e(trim($c['first_name'] . ' ' . $c['last_name'])) ?></a><div class="xs subtle truncate"><?= e($c['job_title'] ?: ($c['email'] ?? '')) ?></div></div></li>
    <?php endforeach; ?></ul>
  </div>
</div>
<?php endif; ?>

<?php if (isset($deals) && can('deals.view')): ?>
<div class="card">
  <div class="card-head"><h3>Deals (<?= count($deals) ?>)</h3></div>
  <div class="card-body" style="padding-top:4px;padding-bottom:4px">
    <?php if (!$deals): ?><div class="small subtle" style="padding:10px 0">No deals yet.</div><?php endif; ?>
    <ul class="list"><?php foreach ($deals as $d): ?>
      <li><div style="flex:1;min-width:0"><a href="<?= e(url('/deals/' . $d['id'])) ?>" class="truncate"><?= e($d['title']) ?></a><div class="xs subtle"><?= e($d['stage']) ?></div></div>
        <div class="right"><strong class="small"><?= e(money($d['value'])) ?></strong><br><?= badge(ucfirst($d['status']), $statusColors[$d['status']] ?? '#64748b') ?></div></li>
    <?php endforeach; ?></ul>
  </div>
</div>
<?php endif; ?>

<?php if (!empty($leads)): ?>
<div class="card"><div class="card-head"><h3>Source leads</h3></div><div class="card-body" style="padding-top:4px;padding-bottom:4px"><ul class="list">
  <?php foreach ($leads as $l): ?><li><a href="<?= e(url('/leads/' . $l['id'])) ?>"><?= e($l['full_name']) ?></a><span class="xs subtle" style="margin-left:auto"><?= e(fmt_date($l['created_at'])) ?></span></li><?php endforeach; ?>
</ul></div></div>
<?php endif; ?>

<?php if (isset($messages)): ?>
<div class="card">
  <div class="card-head"><h3>Communication history</h3></div>
  <div class="card-body" style="padding-top:4px;padding-bottom:4px">
    <?php if (!$messages): ?><div class="small subtle" style="padding:10px 0">No messages sent yet.</div><?php endif; ?>
    <ul class="list"><?php foreach ($messages as $msg): ?>
      <li><?= icon(['email' => 'mail', 'whatsapp' => 'message-circle', 'sms' => 'smartphone'][$msg['channel']] ?? 'send', 'sm') ?>
        <div style="flex:1;min-width:0"><div class="truncate small"><?= e($msg['subject'] ?: ucfirst($msg['channel']) . ' to ' . $msg['recipient']) ?></div><div class="xs subtle"><?= e(fmt_datetime($msg['created_at'])) ?><?= $msg['error'] ? ' · ' . e(str_limit($msg['error'], 60)) : '' ?></div></div>
        <?= badge(ucfirst($msg['status']), $msg['status'] === 'failed' ? '#ef4444' : '#10b981') ?></li>
    <?php endforeach; ?></ul>
  </div>
</div>
<?php endif; ?>
