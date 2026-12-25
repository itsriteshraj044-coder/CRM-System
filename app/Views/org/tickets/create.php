<?php
use App\Services\Helpdesk;

$t = $ticket;
$v = fn (string $k, $d = '') => old($k, $t[$k] ?? $d);
?>
<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/tickets')) ?>">Support tickets</a> <?= icon('chevron-right', 'sm') ?> New</div>
    <h1>New ticket</h1>
  </div>
</div>
<form method="post" action="<?= e(url('/tickets')) ?>" novalidate>
  <?= csrf_field() ?>
  <div class="grid grid-sidebar">
    <div class="stack">
      <div class="card">
        <div class="card-head"><h2>Request</h2></div>
        <div class="card-body">
          <div class="field"><label for="subject">Subject</label><input id="subject" name="subject" maxlength="190" required value="<?= e($v('subject')) ?>" placeholder="Short summary of the problem" autofocus><?= error_for('subject') ?></div>
          <div class="field"><label for="description">Description</label><textarea id="description" name="description" rows="8" placeholder="What happened, what the customer expects, steps to reproduce…"><?= e($v('description')) ?></textarea><?= error_for('description') ?></div>
        </div>
      </div>
      <div class="card">
        <div class="card-head"><h2>Requester</h2></div>
        <div class="card-body">
          <?php if ($contacts || $customers): ?>
          <div class="form-grid">
            <?php if ($contacts): ?>
            <div class="field"><label for="contact_id">Contact</label>
              <select id="contact_id" name="contact_id"><option value="">— None —</option>
                <?php foreach ($contacts as $c): ?><option value="<?= (int) $c['id'] ?>" <?= selected($c['id'], $v('contact_id')) ?>><?= e($c['name']) ?><?= $c['email'] ? ' · ' . e($c['email']) : '' ?></option><?php endforeach; ?>
              </select><?= error_for('contact_id') ?></div>
            <?php endif; ?>
            <?php if ($customers): ?>
            <div class="field"><label for="customer_id">Customer</label>
              <select id="customer_id" name="customer_id"><option value="">— None —</option>
                <?php foreach ($customers as $c): ?><option value="<?= (int) $c['id'] ?>" <?= selected($c['id'], $v('customer_id')) ?>><?= e($c['name']) ?><?= $c['email'] ? ' · ' . e($c['email']) : '' ?></option><?php endforeach; ?>
              </select><?= error_for('customer_id') ?></div>
            <?php endif; ?>
          </div>
          <p class="xs subtle" style="margin-top:-8px">Pick an existing record, or just type a name and email below. Empty fields are filled from the linked contact / customer.</p>
          <?php endif; ?>
          <div class="form-grid">
            <div class="field"><label for="requester_name">Name</label><input id="requester_name" name="requester_name" maxlength="190" value="<?= e($v('requester_name')) ?>"><?= error_for('requester_name') ?></div>
            <div class="field"><label for="requester_email">Email</label><input type="email" id="requester_email" name="requester_email" maxlength="190" value="<?= e($v('requester_email')) ?>"><?= error_for('requester_email') ?></div>
          </div>
        </div>
      </div>
    </div>
    <aside class="stack">
      <div class="card">
        <div class="card-head"><h2>Properties</h2></div>
        <div class="card-body">
          <div class="field"><label for="priority">Priority</label>
            <select id="priority" name="priority"><?php foreach (Helpdesk::PRIORITIES as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $v('priority', 'medium')) ?>><?= e($label) ?> — due in <?= (int) $sla[$k] ?>h</option><?php endforeach; ?></select><?= error_for('priority') ?></div>
          <div class="field"><label for="category">Category</label>
            <input id="category" name="category" list="tk-categories" maxlength="80" value="<?= e($v('category')) ?>" placeholder="e.g. Billing">
            <datalist id="tk-categories"><?php foreach ($categories as $cat): ?><option value="<?= e($cat) ?>"><?php endforeach; ?></datalist><?= error_for('category') ?></div>
          <div class="field"><label for="channel">Channel</label>
            <select id="channel" name="channel"><?php foreach (Helpdesk::CHANNELS as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $v('channel', 'web')) ?>><?= e($label) ?></option><?php endforeach; ?></select><?= error_for('channel') ?></div>
          <?php if ($canAssign): ?>
          <div class="field"><label for="assigned_to">Assignee</label>
            <select id="assigned_to" name="assigned_to"><option value="">Unassigned</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $v('assigned_to')) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select><?= error_for('assigned_to') ?></div>
          <?php else: ?>
          <p class="xs subtle">The ticket will be assigned to you.</p>
          <?php endif; ?>
        </div>
      </div>
      <div class="form-actions"><a href="<?= e(url('/tickets')) ?>" class="btn">Cancel</a><button class="btn btn-primary"><?= icon('check', 'sm') ?> Create ticket</button></div>
    </aside>
  </div>
</form>
