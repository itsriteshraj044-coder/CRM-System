<?php
use App\Core\View;
$colors = ['sent' => '#10b981', 'delivered' => '#10b981', 'read' => '#0ea5e9', 'queued' => '#64748b', 'failed' => '#ef4444'];
?>
<div class="page-head">
  <div><div class="breadcrumb"><a href="<?= e(url('/integrations')) ?>">Integrations</a> <?= icon('chevron-right', 'sm') ?> Message log</div><h1>Message log</h1><p>Every email, WhatsApp and SMS sent from the CRM.</p></div>
</div>
<div class="card">
  <form class="filters" method="get">
    <input type="search" name="q" class="grow" placeholder="Search recipient or subject…" value="<?= e($filters['q'] ?? '') ?>">
    <select name="channel" data-autosubmit><option value="">All channels</option><?php foreach (['email' => 'Email', 'whatsapp' => 'WhatsApp', 'sms' => 'SMS'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($filters['channel'] ?? '', $k) ?>><?= $l ?></option><?php endforeach; ?></select>
    <select name="status" data-autosubmit><option value="">Any status</option><?php foreach (array_keys($colors) as $s): ?><option value="<?= $s ?>" <?= selected($filters['status'] ?? '', $s) ?>><?= ucfirst($s) ?></option><?php endforeach; ?></select>
    <button class="btn btn-sm">Filter</button>
  </form>
  <?php if (!$p['data']): ?><div class="empty"><?= icon('inbox') ?><h3>No messages yet</h3></div><?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>When</th><th>Channel</th><th>Recipient</th><th>Subject / message</th><th>Status</th><th>Sent by</th></tr></thead>
    <tbody>
    <?php foreach ($p['data'] as $m): ?>
      <tr>
        <td class="nowrap small"><?= e(fmt_datetime($m['created_at'])) ?></td>
        <td><span class="pill"><?= e(ucfirst($m['channel'])) ?></span></td>
        <td><?= e($m['recipient']) ?><?php if ($m['related_type'] && in_array($m['related_type'], ['lead', 'contact', 'customer', 'deal'], true)): ?><div class="xs"><a href="<?= e(url('/' . $m['related_type'] . 's/' . $m['related_id'])) ?>"><?= e(ucfirst($m['related_type'])) ?> #<?= (int) $m['related_id'] ?></a></div><?php endif; ?></td>
        <td class="small"><?= e(str_limit($m['subject'] ?: strip_tags((string) $m['body']), 80)) ?><?php if ($m['error']): ?><div class="xs text-danger"><?= e(str_limit($m['error'], 140)) ?></div><?php endif; ?></td>
        <td><?= badge(ucfirst($m['status']), $colors[$m['status']] ?? '#64748b') ?></td>
        <td class="small"><?= e($m['user_name'] ?? 'System') ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= View::partial('partials/pagination', ['p' => $p]) ?>
  <?php endif; ?>
</div>
