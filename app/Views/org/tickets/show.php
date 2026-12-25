<?php
use App\Services\Helpdesk;

$t = $ticket;
$canEdit = can('tickets.edit');
[$stLabel, $stColor] = Helpdesk::STATUSES[$t['status']];
[$slaText, $slaColor] = Helpdesk::slaLabel($t);
$overdue = Helpdesk::isOverdue($t);
$isDone = in_array($t['status'], Helpdesk::DONE_STATUSES, true);
$requester = $t['requester_name'] ?: ($t['requester_email'] ?: 'Requester');
?>
<style>
  .tk-num { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 13px; color: var(--text-3); font-weight: 600; }
  .tk-thread { display: flex; flex-direction: column; gap: 16px; }
  .tk-msg { display: flex; gap: 12px; align-items: flex-start; }
  .tk-msg .avatar { margin-top: 2px; }
  .tk-bubble { flex: 1; min-width: 0; border-radius: var(--radius-md); padding: 12px 16px 14px; background: var(--surface); border: 1px solid transparent; }
  .tk-bubble .tk-meta { display: flex; flex-wrap: wrap; gap: 6px 10px; align-items: center; font-size: 12px; color: var(--text-3); margin-bottom: 6px; }
  .tk-bubble .tk-meta strong { color: var(--text); font-size: 13px; }
  .tk-bubble .tk-body { white-space: pre-wrap; word-break: break-word; font-size: 13.5px; line-height: 1.55; }
  .tk-msg.requester .avatar { background: var(--surface-3); color: var(--text-2); }
  .tk-msg.requester .tk-bubble { background: var(--surface-2); border-color: var(--border); }
  .tk-msg.internal .avatar { background: color-mix(in srgb, var(--warning) 22%, var(--surface)); color: color-mix(in srgb, var(--warning) 70%, var(--text)); }
  .tk-msg.internal .tk-bubble { background: color-mix(in srgb, var(--warning) 9%, var(--surface)); border: 1px dashed color-mix(in srgb, var(--warning) 55%, transparent); }
  .tk-tag { display: inline-flex; align-items: center; gap: 4px; padding: 2px 8px; border-radius: 999px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .03em; }
  .tk-tag.internal { background: color-mix(in srgb, var(--warning) 18%, transparent); color: color-mix(in srgb, var(--warning) 70%, var(--text)); }
  .tk-tag.public { background: color-mix(in srgb, var(--success) 14%, transparent); color: color-mix(in srgb, var(--success) 75%, var(--text)); }
  .tk-event { display: flex; align-items: center; gap: 8px; font-size: 12px; color: var(--text-3); padding-left: 46px; }
  .tk-event .icon { width: 14px; height: 14px; }
  .tk-reply textarea { min-height: 120px; }
  .tk-reply .tk-reply-opts { display: flex; flex-wrap: wrap; gap: 10px 18px; align-items: center; justify-content: space-between; margin-top: 12px; }
  .tk-reply .tk-reply-opts .check { margin: 0; }
  .tk-reply:has(input[name="is_internal"]:checked) textarea { background: color-mix(in srgb, var(--warning) 8%, var(--surface)); border-color: color-mix(in srgb, var(--warning) 55%, transparent); }
  .tk-reply:has(input[name="is_internal"]:checked) .tk-email-opt { opacity: .45; pointer-events: none; }
  .tk-reply:has(input[name="is_internal"]:checked) .tk-send-public, .tk-reply .tk-send-internal { display: none; }
  .tk-reply:has(input[name="is_internal"]:checked) .tk-send-internal { display: inline-flex; }
  .tk-sla-box { border-radius: var(--radius-md); padding: 14px 16px; background: var(--surface); display: flex; gap: 12px; align-items: center; margin-bottom: 14px; }
  .tk-sla-box .icon { width: 22px; height: 22px; }
</style>

<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/tickets')) ?>">Support tickets</a> <?= icon('chevron-right', 'sm') ?> <?= e($t['number']) ?></div>
    <h1><?= e($t['subject']) ?></h1>
    <div class="flex flex-wrap gap-sm mt-1 small muted">
      <span class="tk-num"><?= e($t['number']) ?></span>
      <?= badge($stLabel, $stColor) ?>
      <span class="badge priority-<?= e($t['priority']) ?>"><?= e(Helpdesk::PRIORITIES[$t['priority']]) ?></span>
      <?php if ($overdue): ?><span class="badge" style="--badge:var(--danger)"><?= e($slaText) ?></span><?php else: ?><span class="pill" style="color:<?= e($slaColor) ?>"><?= icon('timer', 'sm') ?> <?= e($slaText) ?></span><?php endif; ?>
      <?php if ($t['category']): ?><span class="pill"><?= icon('tag', 'sm') ?> <?= e($t['category']) ?></span><?php endif; ?>
      <span><?= icon('user', 'sm') ?> <?= e($t['assignee_name'] ?? 'Unassigned') ?></span>
    </div>
  </div>
  <div class="page-actions">
    <?php if ($canEdit): ?>
      <?php if ($isDone): ?>
        <form method="post" action="<?= e(url('/tickets/' . $t['id'])) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="status" value="open"><button class="btn"><?= icon('rotate-ccw', 'sm') ?> Reopen</button></form>
        <?php if ($t['status'] === 'resolved'): ?><form method="post" action="<?= e(url('/tickets/' . $t['id'])) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="status" value="closed"><button class="btn"><?= icon('lock', 'sm') ?> Close</button></form><?php endif; ?>
      <?php else: ?>
        <form method="post" action="<?= e(url('/tickets/' . $t['id'])) ?>" class="inline-form"><?= csrf_field() ?><input type="hidden" name="status" value="resolved"><button class="btn btn-success"><?= icon('check-circle-2', 'sm') ?> Resolve</button></form>
      <?php endif; ?>
      <button class="btn" data-modal-open="m-edit"><?= icon('pencil', 'sm') ?> Edit</button>
    <?php endif; ?>
    <?php if (can('tickets.delete')): ?>
      <div class="dropdown"><button class="btn btn-icon" data-dropdown aria-label="More actions"><?= icon('more-horizontal', 'sm') ?></button>
        <div class="dropdown-menu">
          <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/delete')) ?>" data-confirm="Delete ticket <?= e($t['number']) ?>? Its conversation will no longer be visible."><?= csrf_field() ?><button class="text-danger"><?= icon('trash-2', 'sm') ?> Delete ticket</button></form>
        </div>
      </div>
    <?php endif; ?>
  </div>
</div>

<div class="grid grid-sidebar">
  <div class="stack">
    <div class="card">
      <div class="card-head"><h2>Conversation</h2><span class="small subtle"><?= (int) $publicReplies ?> public repl<?= $publicReplies === 1 ? 'y' : 'ies' ?> · <?= count(array_filter($thread, fn ($i) => $i['kind'] === 'reply')) - $publicReplies ?> internal</span></div>
      <div class="card-body">
        <div class="tk-thread">
          <div class="tk-msg requester">
            <span class="avatar"><?= e(initials($requester)) ?></span>
            <div class="tk-bubble">
              <div class="tk-meta"><strong><?= e($requester) ?></strong><?php if ($t['requester_email'] && $t['requester_name']): ?><span><?= e($t['requester_email']) ?></span><?php endif; ?>
                <span>· <?= e(Helpdesk::CHANNELS[$t['channel']] ?? 'Web') ?></span><span title="<?= e(fmt_datetime($t['created_at'])) ?>">· <?= e(time_ago($t['created_at'])) ?></span></div>
              <div class="tk-body"><?= $t['description'] !== null && $t['description'] !== '' ? e($t['description']) : '<span class="subtle">No description.</span>' ?></div>
            </div>
          </div>

          <?php foreach ($thread as $item): $r = $item['row']; ?>
            <?php if ($item['kind'] === 'event'): ?>
              <div class="tk-event"><?= icon($r['action'] === 'ticket.assigned' ? 'user-check' : 'refresh-cw', 'sm') ?><span><?= e($r['description']) ?> · <?= e($r['actor_name'] ?? 'System') ?> · <span title="<?= e(fmt_datetime($r['created_at'])) ?>"><?= e(time_ago($r['created_at'])) ?></span></span></div>
            <?php else: $internal = (int) $r['is_internal'] === 1; $staff = $r['user_id'] !== null; $name = $staff ? ($r['user_name'] ?? 'Former user') : $requester; ?>
              <div class="tk-msg <?= $internal ? 'internal' : ($staff ? 'staff' : 'requester') ?>">
                <span class="avatar"><?= $internal ? icon('lock', 'sm') : e(initials($name)) ?></span>
                <div class="tk-bubble">
                  <div class="tk-meta"><strong><?= e($name) ?></strong>
                    <?php if ($internal): ?><span class="tk-tag internal"><?= icon('eye-off', 'sm') ?> Internal note</span><?php elseif ($staff): ?><span class="tk-tag public"><?= icon('reply', 'sm') ?> Public reply</span><?php endif; ?>
                    <span title="<?= e(fmt_datetime($r['created_at'])) ?>">· <?= e(time_ago($r['created_at'])) ?></span></div>
                  <div class="tk-body"><?= e($r['body']) ?></div>
                </div>
              </div>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <?php if ($canEdit): ?>
    <div class="card">
      <form method="post" action="<?= e(url('/tickets/' . $t['id'] . '/reply')) ?>" class="card-body tk-reply">
        <?= csrf_field() ?>
        <label for="reply-body" class="small" style="font-weight:650;display:block;margin-bottom:8px">Reply</label>
        <textarea id="reply-body" name="body" rows="5" required maxlength="20000" placeholder="Write a reply to <?= e($requester) ?>, or tick “Internal note” to leave a note only your team can see…"><?= e(old('body')) ?></textarea><?= error_for('body') ?>
        <div class="tk-reply-opts">
          <div class="flex flex-wrap gap-sm" style="gap:10px 18px;align-items:center">
            <label class="switch"><input type="checkbox" name="is_internal" value="1"><span class="track"></span> Internal note</label>
            <?php if ($canEmail): ?>
              <label class="check tk-email-opt"><input type="checkbox" name="notify_requester" value="1" checked> Email to <?= e($t['requester_email']) ?></label>
            <?php elseif ($t['requester_email']): ?>
              <span class="xs subtle">Email sending is not available for your account.</span>
            <?php else: ?>
              <span class="xs subtle">No requester email — the reply is recorded only.</span>
            <?php endif; ?>
          </div>
          <div class="flex gap-sm" style="align-items:center">
            <select name="set_status" aria-label="Status after sending" style="height:38px;width:auto">
              <option value="">Keep status (<?= e($stLabel) ?>)</option>
              <?php foreach (Helpdesk::STATUSES as $k => [$label]): if ($k === $t['status']) { continue; } ?><option value="<?= e($k) ?>">Set to <?= e($label) ?></option><?php endforeach; ?>
            </select>
            <button class="btn btn-primary tk-send-public"><?= icon('send', 'sm') ?> Send reply</button>
            <button class="btn tk-send-internal"><?= icon('sticky-note', 'sm') ?> Add note</button>
          </div>
        </div>
      </form>
    </div>
    <?php endif; ?>
  </div>

  <aside class="stack">
    <div class="card">
      <div class="card-head"><h2>SLA</h2></div>
      <div class="card-body">
        <div class="tk-sla-box" style="color:<?= e($slaColor) ?>"><?= icon($overdue ? 'alarm-clock' : ($isDone ? 'check-circle-2' : 'timer')) ?><div><div style="font-weight:700"><?= e($slaText) ?></div><div class="xs subtle"><?= $t['due_at'] ? 'Due ' . e(fmt_datetime($t['due_at'])) : 'No due time' ?></div></div></div>
        <dl class="kv small">
          <dt>Created</dt><dd><?= e(fmt_datetime($t['created_at'])) ?><?php if ($t['created_by_name']): ?><div class="xs subtle">by <?= e($t['created_by_name']) ?></div><?php endif; ?></dd>
          <dt>First response</dt><dd><?= $t['first_response_at'] ? e(fmt_datetime($t['first_response_at'])) . '<div class="xs subtle">after ' . e(Helpdesk::duration((strtotime($t['first_response_at'] . ' UTC') - strtotime($t['created_at'] . ' UTC')) / 60)) . '</div>' : '<span class="text-warning">Awaiting reply</span>' ?></dd>
          <?php if ($t['resolved_at']): ?><dt>Resolved</dt><dd><?= e(fmt_datetime($t['resolved_at'])) ?></dd><?php endif; ?>
          <?php if ($t['closed_at']): ?><dt>Closed</dt><dd><?= e(fmt_datetime($t['closed_at'])) ?></dd><?php endif; ?>
        </dl>
      </div>
    </div>

    <div class="card">
      <div class="card-head"><h2>Properties</h2></div>
      <div class="card-body">
        <?php if ($canEdit): ?>
        <form method="post" action="<?= e(url('/tickets/' . $t['id'])) ?>">
          <?= csrf_field() ?>
          <div class="field"><label for="p-status">Status</label>
            <select id="p-status" name="status"><?php foreach (Helpdesk::STATUSES as $k => [$label]): ?><option value="<?= e($k) ?>" <?= selected($k, $t['status']) ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="p-priority">Priority</label>
            <select id="p-priority" name="priority"><?php foreach (Helpdesk::PRIORITIES as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $t['priority']) ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="p-category">Category</label>
            <input id="p-category" name="category" list="tk-categories" maxlength="80" value="<?= e($t['category']) ?>">
            <datalist id="tk-categories"><?php foreach ($categories as $cat): ?><option value="<?= e($cat) ?>"><?php endforeach; ?></datalist></div>
          <?php if ($canAssign): ?>
          <div class="field"><label for="p-assignee">Assignee</label>
            <select id="p-assignee" name="assigned_to"><option value="">Unassigned</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $t['assigned_to']) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div>
          <?php endif; ?>
          <div class="form-actions"><button class="btn btn-primary btn-sm">Save changes</button></div>
        </form>
        <?php else: ?>
        <dl class="kv small">
          <dt>Status</dt><dd><?= badge($stLabel, $stColor) ?></dd>
          <dt>Priority</dt><dd><span class="badge priority-<?= e($t['priority']) ?>"><?= e(Helpdesk::PRIORITIES[$t['priority']]) ?></span></dd>
          <dt>Category</dt><dd><?= e($t['category'] ?: '—') ?></dd>
          <dt>Assignee</dt><dd><?= e($t['assignee_name'] ?? 'Unassigned') ?></dd>
        </dl>
        <?php endif; ?>
        <dl class="kv small mt-2">
          <dt>Channel</dt><dd><?= e(Helpdesk::CHANNELS[$t['channel']] ?? '—') ?></dd>
          <?php if ($t['team_name']): ?><dt>Team</dt><dd><?= e($t['team_name']) ?></dd><?php endif; ?>
          <dt>Last update</dt><dd title="<?= e(fmt_datetime($t['updated_at'])) ?>"><?= e(time_ago($t['updated_at'])) ?></dd>
        </dl>
      </div>
    </div>

    <div class="card">
      <div class="card-head"><h2>Requester</h2></div>
      <div class="card-body">
        <div class="cell-main mb-2"><span class="avatar"><?= e(initials($requester)) ?></span><div style="min-width:0"><div style="font-weight:650"><?= e($t['requester_name'] ?: '—') ?></div>
          <?php if ($t['requester_email']): ?><div class="xs"><a href="mailto:<?= e($t['requester_email']) ?>"><?= e($t['requester_email']) ?></a></div><?php endif; ?></div></div>
        <dl class="kv small">
          <?php if ($t['contact_id'] && !empty($t['contact_name'])): ?><dt>Contact</dt><dd><?= $links['contact'] ? '<a href="' . e(url('/contacts/' . $t['contact_id'])) . '">' . e($t['contact_name']) . '</a>' : e($t['contact_name']) ?><?php if ($t['contact_phone']): ?><div class="xs subtle"><?= e($t['contact_phone']) ?></div><?php endif; ?></dd><?php endif; ?>
          <?php if ($t['customer_id'] && !empty($t['customer_name'])): ?><dt>Customer</dt><dd><?= $links['customer'] ? '<a href="' . e(url('/customers/' . $t['customer_id'])) . '">' . e($t['customer_name']) . '</a>' : e($t['customer_name']) ?><?php if ($t['customer_phone']): ?><div class="xs subtle"><?= e($t['customer_phone']) ?></div><?php endif; ?></dd><?php endif; ?>
          <?php if ($t['company_id'] && !empty($t['company_name'])): ?><dt>Company</dt><dd><?= $links['company'] ? '<a href="' . e(url('/companies/' . $t['company_id'])) . '">' . e($t['company_name']) . '</a>' : e($t['company_name']) ?></dd><?php endif; ?>
          <?php if (!$t['contact_id'] && !$t['customer_id']): ?><dt>Record</dt><dd class="subtle">Not linked to a contact or customer</dd><?php endif; ?>
        </dl>
      </div>
    </div>
  </aside>
</div>

<?php if ($canEdit): ?>
<div class="modal-backdrop" id="m-edit"><div class="modal">
  <form method="post" action="<?= e(url('/tickets/' . $t['id'])) ?>">
    <?= csrf_field() ?>
    <div class="modal-head"><h3>Edit <?= e($t['number']) ?></h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
    <div class="modal-body">
      <div class="field"><label for="e-subject">Subject</label><input id="e-subject" name="subject" maxlength="190" required value="<?= e($t['subject']) ?>"></div>
      <div class="field"><label for="e-description">Description</label><textarea id="e-description" name="description" rows="6"><?= e($t['description']) ?></textarea></div>
      <div class="form-grid">
        <div class="field"><label for="e-rname">Requester name</label><input id="e-rname" name="requester_name" maxlength="190" value="<?= e($t['requester_name']) ?>"></div>
        <div class="field"><label for="e-remail">Requester email</label><input type="email" id="e-remail" name="requester_email" maxlength="190" value="<?= e($t['requester_email']) ?>"></div>
        <div class="field"><label for="e-channel">Channel</label><select id="e-channel" name="channel"><?php foreach (Helpdesk::CHANNELS as $k => $label): ?><option value="<?= e($k) ?>" <?= selected($k, $t['channel']) ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
      </div>
    </div>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
  </form>
</div></div>
<?php endif; ?>
