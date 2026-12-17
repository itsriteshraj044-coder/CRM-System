<?php
use App\Core\Modules;
use App\Services\Activity;
use App\Services\CustomFields;

$l = $lead;
$custom = is_array($l['custom']) ? $l['custom'] : [];
$answers = is_array($l['meta_answers']) ? $l['meta_answers'] : [];
$waNumber = preg_replace('/\D+/', '', (string) $l['phone']);
$canEdit = can('leads.edit');
$overdue = $l['next_follow_up_at'] && strtotime($l['next_follow_up_at'] . ' UTC') < time();
?>
<div class="page-head">
  <div class="profile-head">
    <span class="avatar lg"><?= e(initials($l['full_name'])) ?></span>
    <div>
      <div class="breadcrumb"><a href="<?= e(url('/leads')) ?>">Leads</a> <?= icon('chevron-right', 'sm') ?> #<?= (int) $l['id'] ?></div>
      <h1><?= e($l['full_name']) ?> <span class="score <?= e($temperature) ?>" title="Lead score (<?= e($temperature) ?>)"><?= (int) $l['score'] ?></span></h1>
      <div class="flex flex-wrap gap-sm mt-1 small muted">
        <?= $l['status_name'] ? badge($l['status_name'], $l['status_color']) : '' ?>
        <span class="badge priority-<?= e($l['priority']) ?>"><?= e(ucfirst($l['priority'])) ?></span>
        <?php if ($l['meta_platform']): ?><span class="pill <?= $l['meta_platform'] === 'ig' ? 'platform-ig' : 'platform-fb' ?>"><?= icon($l['meta_platform'] === 'ig' ? 'instagram' : 'facebook', 'sm') ?> <?= $l['meta_platform'] === 'ig' ? 'Instagram' : 'Facebook' ?> lead</span><?php endif; ?>
        <?php if ($l['converted_at']): ?><span class="pill"><?= icon('badge-check', 'sm') ?> Converted <?= e(fmt_date($l['converted_at'])) ?></span><?php endif; ?>
        <span><?= icon('user', 'sm') ?> <?= e($l['owner_name'] ?? 'Unassigned') ?></span>
      </div>
    </div>
  </div>
  <div class="page-actions">
    <?php if ($l['phone']): ?><a class="btn" href="tel:<?= e($l['phone']) ?>" title="Call"><?= icon('phone', 'sm') ?></a><?php endif; ?>
    <?php if ($waNumber): ?><a class="btn" href="https://wa.me/<?= e($waNumber) ?>" target="_blank" rel="noopener noreferrer" title="Open WhatsApp chat"><?= icon('message-circle', 'sm') ?></a><?php endif; ?>
    <?php if ($l['email']): ?><a class="btn" href="mailto:<?= e($l['email']) ?>" title="Email"><?= icon('mail', 'sm') ?></a><?php endif; ?>
    <?php if ($canEdit): ?>
      <button class="btn" data-modal-open="m-log"><?= icon('phone-call', 'sm') ?> Log activity</button>
      <?php if (can('communication.send') && (Modules::enabled('email') || Modules::enabled('whatsapp') || Modules::enabled('sms'))): ?><button class="btn" data-modal-open="m-send"><?= icon('send', 'sm') ?> Send</button><?php endif; ?>
      <?php if (!$l['customer_id'] && (Modules::enabled('customers') || Modules::enabled('contacts'))): ?><button class="btn btn-success" data-modal-open="m-convert"><?= icon('badge-check', 'sm') ?> Convert</button><?php endif; ?>
      <a class="btn btn-primary" href="<?= e(url('/leads/' . $l['id'] . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a>
    <?php endif; ?>
    <div class="dropdown"><button class="btn btn-icon" data-dropdown aria-label="More actions"><?= icon('more-horizontal', 'sm') ?></button>
      <div class="dropdown-menu">
        <?php if ($l['customer_id'] && Modules::enabled('customers')): ?><a href="<?= e(url('/customers/' . $l['customer_id'])) ?>"><?= icon('badge-check', 'sm') ?> View customer</a><?php endif; ?>
        <?php if ($l['deal_id'] && Modules::enabled('deals')): ?><a href="<?= e(url('/deals/' . $l['deal_id'])) ?>"><?= icon('handshake', 'sm') ?> View deal</a><?php endif; ?>
        <a href="<?= e(url('/records/lead/' . $l['id'] . '/privacy-export')) ?>"><?= icon('file-down', 'sm') ?> Export personal data (GDPR)</a>
        <?php if (can('leads.delete')): ?>
          <button data-modal-open="m-erase"><?= icon('shield-x', 'sm') ?> Erase personal data</button>
          <div class="sep"></div>
          <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/delete')) ?>" data-confirm="Delete this lead? It can be restored by support from the database only."><?= csrf_field() ?><button class="text-danger"><?= icon('trash-2', 'sm') ?> Delete lead</button></form>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php if ($duplicates): ?>
  <div class="alert alert-warning"><?= icon('copy') ?><div>
    <strong>Possible duplicates:</strong>
    <?php foreach ($duplicates as $i => $d): ?><?= $i ? ', ' : '' ?><a href="<?= e(url('/leads/' . $d['id'])) ?>"><?= e($d['full_name']) ?> (#<?= (int) $d['id'] ?>)</a><?php endforeach; ?>
    <?php if ($canEdit && can('leads.delete')): ?>
      <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/merge')) ?>" class="flex gap-sm mt-1" data-confirm="Merge the selected duplicate into this lead? Its notes, activities, files and tasks will be moved here and the duplicate deleted." data-confirm-style="primary">
        <?= csrf_field() ?>
        <select name="duplicate_id" style="height:30px;width:auto" aria-label="Duplicate to merge"><?php foreach ($duplicates as $d): ?><option value="<?= (int) $d['id'] ?>">#<?= (int) $d['id'] ?> <?= e($d['full_name']) ?></option><?php endforeach; ?></select>
        <button class="btn btn-sm">Merge into this lead</button>
      </form>
    <?php endif; ?>
  </div></div>
<?php endif; ?>

<?php if ($l['next_follow_up_at']): ?>
  <div class="alert <?= $overdue ? 'alert-error' : 'alert-info' ?>"><?= icon('alarm-clock') ?><div>Follow-up <?= $overdue ? 'was due' : 'scheduled for' ?> <strong><?= e(fmt_datetime($l['next_follow_up_at'])) ?></strong> (<?= e(time_ago($l['next_follow_up_at'])) ?>)</div></div>
<?php endif; ?>

<div class="grid grid-sidebar">
  <div class="stack">
    <?php if ($canEdit): ?>
    <div class="card"><div class="card-body flex flex-wrap gap-sm">
      <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/status')) ?>" class="flex gap-sm" style="flex:1;min-width:260px">
        <?= csrf_field() ?>
        <select name="status_id" aria-label="Change status" style="flex:1"><?php foreach ($statuses as $s): ?><option value="<?= (int) $s['id'] ?>" <?= selected($s['id'], $l['status_id']) ?>><?= e($s['name']) ?></option><?php endforeach; ?></select>
        <input name="lost_reason" placeholder="Lost reason (optional)" style="flex:1" aria-label="Lost reason">
        <button class="btn">Update status</button>
      </form>
      <?php if (can('leads.assign')): ?>
      <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/assign')) ?>" class="flex gap-sm" style="flex:1;min-width:240px">
        <?= csrf_field() ?>
        <select name="owner_id" aria-label="Assign to" style="flex:1"><option value="">Unassigned</option><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $l['owner_id']) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select>
        <button class="btn">Assign</button>
        <button class="btn btn-ghost" name="mode" value="auto" title="Assign using rules"><?= icon('shuffle', 'sm') ?></button>
      </form>
      <?php endif; ?>
    </div></div>
    <?php endif; ?>

    <div>
      <div class="tabs">
        <button class="active" data-tab="t-timeline">Timeline (<?= count($timeline) ?>)</button>
        <button data-tab="t-notes">Notes (<?= count($notes) ?>)</button>
        <?php if (Modules::enabled('tasks')): ?><button data-tab="t-tasks">Tasks (<?= count($tasks) ?>)</button><?php endif; ?>
        <button data-tab="t-files">Files (<?= count($attachments) ?>)</button>
        <button data-tab="t-messages">Messages (<?= count($messages) ?>)</button>
      </div>

      <div class="tab-panel active" id="t-timeline">
        <div class="card"><div class="card-body">
          <?php if (!$timeline): ?><div class="empty small">No activity yet.</div><?php endif; ?>
          <div class="timeline">
            <?php foreach ($timeline as $a): [$lbl, $ic, $col] = Activity::TYPES[$a['type']] ?? ['Activity', 'circle', '#64748b']; $meta = json_decode((string) $a['meta'], true) ?: []; ?>
              <div class="timeline-item">
                <div class="timeline-icon" style="color:<?= e($col) ?>;background:color-mix(in srgb, <?= e($col) ?> 12%, transparent)"><?= icon($ic, 'sm') ?></div>
                <div class="timeline-body">
                  <div class="t"><?= e($a['title']) ?></div>
                  <div class="m"><?= e($a['user_name'] ?? 'System') ?> · <span title="<?= e(fmt_datetime($a['created_at'])) ?>"><?= e(time_ago($a['created_at'])) ?></span>
                    <?php foreach (['outcome', 'direction', 'duration_min', 'campaign'] as $mk): if (!empty($meta[$mk])): ?> · <?= e($mk === 'duration_min' ? $meta[$mk] . ' min' : $meta[$mk]) ?><?php endif; endforeach; ?></div>
                  <?php if ($a['body']): ?><div class="b"><?= e($a['body']) ?></div><?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div></div>
      </div>

      <div class="tab-panel" id="t-notes">
        <div class="card">
          <?php if ($canEdit): ?>
          <form method="post" action="<?= e(url('/records/lead/' . $l['id'] . '/notes')) ?>" class="card-body" style="border-bottom:1px solid var(--border)">
            <?= csrf_field() ?>
            <textarea name="body" rows="3" placeholder="Write a note…" required aria-label="Note"></textarea>
            <div class="form-actions"><button class="btn btn-primary btn-sm">Add note</button></div>
          </form>
          <?php endif; ?>
          <div class="card-body">
            <?php if (!$notes): ?><div class="empty small">No notes yet.</div><?php endif; ?>
            <?php foreach ($notes as $n): ?>
              <div class="timeline-item">
                <div class="timeline-icon" style="color:#f59e0b"><?= icon($n['is_pinned'] ? 'pin' : 'sticky-note', 'sm') ?></div>
                <div class="timeline-body">
                  <div class="m"><?= e($n['user_name'] ?? 'System') ?> · <?= e(time_ago($n['created_at'])) ?>
                    <?php if ($canEdit): ?> · <form method="post" action="<?= e(url('/notes/' . $n['id'] . '/pin')) ?>" class="inline-form"><?= csrf_field() ?><button class="link-btn xs"><?= $n['is_pinned'] ? 'Unpin' : 'Pin' ?></button></form>
                    · <form method="post" action="<?= e(url('/notes/' . $n['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this note?"><?= csrf_field() ?><button class="link-btn xs text-danger">Delete</button></form><?php endif; ?></div>
                  <div class="b"><?= e($n['body']) ?></div>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      </div>

      <?php if (Modules::enabled('tasks')): ?>
      <div class="tab-panel" id="t-tasks">
        <div class="card">
          <?php if (can('tasks.create')): ?>
          <form method="post" action="<?= e(url('/tasks')) ?>" class="card-body" style="border-bottom:1px solid var(--border)">
            <?= csrf_field() ?>
            <input type="hidden" name="related_type" value="lead"><input type="hidden" name="related_id" value="<?= (int) $l['id'] ?>">
            <div class="form-grid-3">
              <div class="field span-3"><input name="title" placeholder="Task title, e.g. Send brochure" required aria-label="Task title"></div>
              <div class="field"><select name="type" aria-label="Type"><?php foreach (['call' => 'Call', 'follow_up' => 'Follow-up', 'email' => 'Email', 'meeting' => 'Meeting', 'whatsapp' => 'WhatsApp', 'todo' => 'To-do'] as $k => $lbl): ?><option value="<?= $k ?>"><?= $lbl ?></option><?php endforeach; ?></select></div>
              <div class="field"><input type="datetime-local" name="due_at" aria-label="Due"></div>
              <div class="field"><select name="priority" aria-label="Priority"><option value="medium">Medium</option><option value="high">High</option><option value="urgent">Urgent</option><option value="low">Low</option></select></div>
              <?php if (can('tasks.assign')): ?><div class="field"><select name="assigned_to" aria-label="Assignee"><?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $l['owner_id'] ?: user()['id']) ?>><?= e($u['name']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
            </div>
            <div class="form-actions"><button class="btn btn-primary btn-sm">Add task</button></div>
          </form>
          <?php endif; ?>
          <ul class="list card-body" style="padding-top:4px;padding-bottom:4px">
            <?php foreach ($tasks as $t): $late = $t['status'] !== 'completed' && $t['due_at'] && strtotime($t['due_at'] . ' UTC') < time(); ?>
              <li>
                <?php if ($t['status'] !== 'completed' && can('tasks.edit')): ?><form method="post" action="<?= e(url('/tasks/' . $t['id'] . '/complete')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn-xs btn-icon" title="Mark complete"><?= icon('check', 'sm') ?></button></form><?php else: ?><span class="btn btn-xs btn-icon disabled"><?= icon('check-check', 'sm') ?></span><?php endif; ?>
                <div style="flex:1;min-width:0"><div class="<?= $t['status'] === 'completed' ? 'subtle' : '' ?>" style="<?= $t['status'] === 'completed' ? 'text-decoration:line-through' : '' ?>"><?= e($t['title']) ?></div>
                  <div class="xs <?= $late ? 'text-danger' : 'subtle' ?>"><?= e(ucfirst(str_replace('_', '-', $t['type']))) ?> · <?= $t['due_at'] ? e(fmt_datetime($t['due_at'])) : 'No due date' ?> · <?= e($t['assignee'] ?? 'Unassigned') ?></div></div>
                <span class="badge priority-<?= e($t['priority']) ?>"><?= e($t['priority']) ?></span>
              </li>
            <?php endforeach; ?>
            <?php if (!$tasks): ?><li class="subtle small">No tasks for this lead.</li><?php endif; ?>
          </ul>
        </div>
      </div>
      <?php endif; ?>

      <div class="tab-panel" id="t-files">
        <div class="card">
          <?php if ($canEdit): ?>
          <form method="post" action="<?= e(url('/records/lead/' . $l['id'] . '/attachments')) ?>" enctype="multipart/form-data" class="card-body flex" style="border-bottom:1px solid var(--border)">
            <?= csrf_field() ?><input type="file" name="file" required aria-label="File" class="input" style="padding:6px"><button class="btn btn-primary btn-sm">Upload</button>
          </form>
          <?php endif; ?>
          <ul class="list card-body" style="padding-top:4px;padding-bottom:4px">
            <?php foreach ($attachments as $f): ?>
              <li><?= icon('paperclip', 'sm') ?><div style="flex:1;min-width:0"><a href="<?= e(url('/attachments/' . $f['id'])) ?>"><?= e($f['original_name']) ?></a><div class="xs subtle"><?= number_format($f['size'] / 1024, 1) ?> KB · <?= e($f['user_name'] ?? '') ?> · <?= e(time_ago($f['created_at'])) ?></div></div>
                <?php if ($canEdit): ?><form method="post" action="<?= e(url('/attachments/' . $f['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this file?"><?= csrf_field() ?><button class="btn btn-xs btn-ghost"><?= icon('trash-2', 'sm') ?></button></form><?php endif; ?></li>
            <?php endforeach; ?>
            <?php if (!$attachments): ?><li class="subtle small">No files attached.</li><?php endif; ?>
          </ul>
        </div>
      </div>

      <div class="tab-panel" id="t-messages">
        <div class="card"><div class="table-wrap"><table class="table table-compact">
          <thead><tr><th>Channel</th><th>To</th><th>Message</th><th>Status</th><th>When</th></tr></thead>
          <tbody>
          <?php foreach ($messages as $m): ?>
            <tr><td><span class="pill"><?= e($m['channel']) ?></span></td><td class="small"><?= e($m['recipient']) ?></td><td class="small"><?= e(str_limit($m['subject'] ?: strip_tags((string) $m['body']), 70)) ?></td>
              <td><?= badge(ucfirst($m['status']), $m['status'] === 'failed' ? '#ef4444' : '#10b981') ?><?php if ($m['error']): ?><div class="xs text-danger"><?= e(str_limit($m['error'], 80)) ?></div><?php endif; ?></td><td class="small nowrap"><?= e(time_ago($m['created_at'])) ?></td></tr>
          <?php endforeach; ?>
          <?php if (!$messages): ?><tr><td colspan="5" class="small subtle">No emails, WhatsApp or SMS messages sent from the CRM yet.</td></tr><?php endif; ?>
          </tbody>
        </table></div></div>
      </div>
    </div>
  </div>

  <aside class="stack">
    <div class="card">
      <div class="card-head"><h2>Details</h2><?php if ($canEdit): ?><button class="btn btn-xs" data-modal-open="m-followup"><?= icon('alarm-clock', 'sm') ?> Follow-up</button><?php endif; ?></div>
      <div class="card-body"><dl class="kv">
        <dt>Email</dt><dd><?= $l['email'] ? '<a href="mailto:' . e($l['email']) . '">' . e($l['email']) . '</a>' : '—' ?></dd>
        <dt>Phone</dt><dd><?= $l['phone'] ? '<a href="tel:' . e($l['phone']) . '">' . e($l['phone']) . '</a>' : '—' ?></dd>
        <dt>Company</dt><dd><?= e($l['company_name'] ?: '—') ?><?= $l['job_title'] ? '<div class="xs subtle">' . e($l['job_title']) . '</div>' : '' ?></dd>
        <dt>Location</dt><dd><?= e(implode(', ', array_filter([$l['address'], $l['city'], $l['state'], $l['postal_code'], $l['country']])) ?: '—') ?></dd>
        <dt>Source</dt><dd><?= e($l['source_name'] ?? '—') ?></dd>
        <?php if ($l['product_name']): ?><dt>Product</dt><dd><?= e($l['product_name']) ?></dd><?php endif; ?>
        <dt>Value</dt><dd><?= $l['value'] !== null ? e(money($l['value'])) : '—' ?></dd>
        <dt>Team</dt><dd><?= e($l['team_name'] ?? '—') ?></dd>
        <dt>Last contacted</dt><dd><?= $l['last_contacted_at'] ? e(time_ago($l['last_contacted_at'])) : '<span class="text-warning">Never</span>' ?></dd>
        <dt>Created</dt><dd><?= e(fmt_datetime($l['created_at'])) ?><div class="xs subtle"><?= $l['created_by_name'] ? 'by ' . e($l['created_by_name']) : ($l['meta_lead_id'] ? 'via Meta Lead Ads' : 'automatically') ?></div></dd>
        <?php if ($l['lost_reason']): ?><dt>Lost reason</dt><dd><?= e($l['lost_reason']) ?></dd><?php endif; ?>
        <dt>Consent</dt><dd><?= $l['consent_marketing'] ? 'Marketing: yes' : 'Marketing: no' ?><?= $l['consent_source'] ? '<div class="xs subtle">' . e($l['consent_source']) . '</div>' : '' ?></dd>
      </dl></div>
    </div>
    <?php if ($customFields): ?>
    <div class="card"><div class="card-head"><h2>Additional information</h2></div><div class="card-body"><dl class="kv">
      <?php foreach ($customFields as $f): ?><dt><?= e($f['label']) ?></dt><dd><?= CustomFields::display($f, $custom[$f['field_key']] ?? null) ?></dd><?php endforeach; ?>
    </dl></div></div>
    <?php endif; ?>
    <?php if ($l['meta_lead_id']): ?>
    <div class="card"><div class="card-head"><h2><?= icon('facebook', 'sm') ?> Meta attribution</h2></div><div class="card-body"><dl class="kv small">
      <dt>Platform</dt><dd><?= $l['meta_platform'] === 'ig' ? 'Instagram' : 'Facebook' ?></dd>
      <dt>Campaign</dt><dd><?= e($l['meta_campaign_name'] ?: '—') ?><div class="xs subtle mono"><?= e($l['meta_campaign_id']) ?></div></dd>
      <dt>Ad set</dt><dd><?= e($l['meta_adset_name'] ?: '—') ?><div class="xs subtle mono"><?= e($l['meta_adset_id']) ?></div></dd>
      <dt>Ad</dt><dd><?= e($l['meta_ad_name'] ?: '—') ?><div class="xs subtle mono"><?= e($l['meta_ad_id']) ?></div></dd>
      <dt>Form</dt><dd><?= e($form['name'] ?? '—') ?><div class="xs subtle mono"><?= e($l['meta_form_id']) ?></div></dd>
      <dt>Page</dt><dd><?= e($form['page_name'] ?? $l['meta_page_id']) ?></dd>
      <dt>Lead ID</dt><dd class="mono xs"><?= e($l['meta_lead_id']) ?></dd>
      <dt>Submitted</dt><dd><?= e(fmt_datetime($l['meta_created_time'])) ?></dd>
    </dl>
    <?php if ($answers): ?><details class="mt-1"><summary class="small" style="cursor:pointer;font-weight:600">Form answers (<?= count($answers) ?>)</summary><dl class="kv small mt-1"><?php foreach ($answers as $q => $a): ?><dt><?= e(ucfirst(str_replace('_', ' ', $q))) ?></dt><dd><?= e($a) ?></dd><?php endforeach; ?></dl></details><?php endif; ?>
    </div></div>
    <?php endif; ?>
    <?php if ($l['description']): ?><div class="card"><div class="card-head"><h2>Description</h2></div><div class="card-body small" style="white-space:pre-wrap"><?= e($l['description']) ?></div></div><?php endif; ?>
  </aside>
</div>

<?php if ($canEdit): ?>
<div class="modal-backdrop" id="m-log"><div class="modal">
  <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/log')) ?>">
    <?= csrf_field() ?>
    <div class="modal-head"><h3>Log an interaction</h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
    <div class="modal-body">
      <div class="form-grid">
        <div class="field"><label>Type</label><select name="type"><option value="call">Call</option><option value="email">Email</option><option value="meeting">Meeting</option><option value="whatsapp">WhatsApp</option><option value="sms">SMS</option></select></div>
        <div class="field"><label>Direction</label><select name="direction"><option value="outbound">Outbound</option><option value="inbound">Inbound</option></select></div>
        <div class="field"><label>Outcome</label><select name="outcome"><option value="">—</option><?php foreach (['Connected', 'No answer', 'Busy', 'Left voicemail', 'Wrong number', 'Interested', 'Not interested', 'Call back later', 'Meeting booked'] as $o): ?><option><?= e($o) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label>Duration (minutes)</label><input type="number" name="duration" min="0" max="600"></div>
      </div>
      <div class="field"><label>Notes</label><textarea name="body" rows="4" placeholder="What was discussed?"></textarea></div>
    </div>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
  </form>
</div></div>

<div class="modal-backdrop" id="m-followup"><div class="modal sm">
  <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/follow-up')) ?>">
    <?= csrf_field() ?>
    <div class="modal-head"><h3>Schedule follow-up</h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
    <div class="modal-body">
      <div class="field"><label>Date &amp; time</label><input type="datetime-local" name="next_follow_up_at" value="<?= e(to_local_input($l['next_follow_up_at'])) ?>"></div>
      <div class="field"><label>Note</label><input name="note" placeholder="Optional"></div>
      <?php if (Modules::enabled('tasks')): ?><label class="check"><input type="checkbox" name="create_task" value="1" checked> Also create a follow-up task with a reminder 15 minutes before</label><?php endif; ?>
    </div>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary">Save</button></div>
  </form>
</div></div>

<?php if (!$l['customer_id']): ?>
<div class="modal-backdrop" id="m-convert"><div class="modal">
  <form method="post" action="<?= e(url('/leads/' . $l['id'] . '/convert')) ?>">
    <?= csrf_field() ?>
    <div class="modal-head"><h3>Convert lead to customer</h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
    <div class="modal-body">
      <p class="muted">Creates a contact<?= $l['company_name'] ? ', company (' . e($l['company_name']) . ')' : '' ?> and customer record, and marks the lead as won.</p>
      <?php if (Modules::enabled('deals') && can('deals.create')): ?>
        <label class="check"><input type="checkbox" name="create_deal" value="1" checked> Also create a deal</label>
        <div class="form-grid">
          <div class="field"><label>Deal title</label><input name="deal_title" value="<?= e($l['full_name'] . ' – Deal') ?>"></div>
          <div class="field"><label>Deal value</label><input type="number" step="0.01" name="deal_value" value="<?= e($l['value']) ?>"></div>
          <div class="field span-2"><label>Pipeline</label><select name="pipeline_id"><?php foreach (\App\Core\DB::select('SELECT id, name FROM pipelines WHERE organization_id = ? ORDER BY is_default DESC, sort_order', [\App\Core\Tenant::id()]) as $pl): ?><option value="<?= (int) $pl['id'] ?>"><?= e($pl['name']) ?></option><?php endforeach; ?></select></div>
        </div>
      <?php endif; ?>
    </div>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-success">Convert</button></div>
  </form>
</div></div>
<?php endif; ?>

<div class="modal-backdrop" id="m-send"><div class="modal">
  <div class="modal-head"><h3>Send a message to <?= e($l['full_name']) ?></h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
  <div class="modal-body" style="padding-top:8px">
    <div class="tabs">
      <?php if (Modules::enabled('email')): ?><button class="active" data-tab="s-email">Email</button><?php endif; ?>
      <?php if (Modules::enabled('whatsapp')): ?><button data-tab="s-wa" class="<?= Modules::enabled('email') ? '' : 'active' ?>">WhatsApp</button><?php endif; ?>
      <?php if (Modules::enabled('sms')): ?><button data-tab="s-sms">SMS</button><?php endif; ?>
    </div>
    <?php if (Modules::enabled('email')): ?>
    <form method="post" action="<?= e(url('/records/lead/' . $l['id'] . '/send/email')) ?>" class="tab-panel active" id="s-email">
      <?= csrf_field() ?>
      <?php if (!$l['email']): ?><div class="alert alert-warning small">This lead has no email address.</div><?php endif; ?>
      <div class="field"><label>Subject</label><input name="subject" required></div>
      <div class="field"><label>Message</label><textarea name="body" rows="6" required></textarea></div>
      <div class="form-actions"><button class="btn btn-primary" <?= $l['email'] ? '' : 'disabled' ?>><?= icon('send', 'sm') ?> Send email</button></div>
    </form>
    <?php endif; ?>
    <?php if (Modules::enabled('whatsapp')): ?>
    <form method="post" action="<?= e(url('/records/lead/' . $l['id'] . '/send/whatsapp')) ?>" class="tab-panel <?= Modules::enabled('email') ? '' : 'active' ?>" id="s-wa">
      <?= csrf_field() ?>
      <p class="xs subtle">Free-form text works only within 24h of the customer's last message; otherwise use an approved template.</p>
      <div class="field"><label>Message</label><textarea name="text" rows="4"></textarea></div>
      <div class="form-grid"><div class="field"><label>…or template name</label><input name="template" placeholder="e.g. lead_welcome"></div><div class="field"><label>Language</label><input name="language" value="en_US"></div></div>
      <div class="form-actions"><button class="btn btn-primary" <?= $l['phone'] ? '' : 'disabled' ?>><?= icon('message-circle', 'sm') ?> Send WhatsApp</button></div>
    </form>
    <?php endif; ?>
    <?php if (Modules::enabled('sms')): ?>
    <form method="post" action="<?= e(url('/records/lead/' . $l['id'] . '/send/sms')) ?>" class="tab-panel" id="s-sms">
      <?= csrf_field() ?>
      <div class="field"><label>Message</label><textarea name="text" rows="4" maxlength="640" required></textarea></div>
      <div class="form-actions"><button class="btn btn-primary" <?= $l['phone'] ? '' : 'disabled' ?>><?= icon('smartphone', 'sm') ?> Send SMS</button></div>
    </form>
    <?php endif; ?>
  </div>
</div></div>
<?php endif; ?>

<?php if (can('leads.delete')): ?>
<div class="modal-backdrop" id="m-erase"><div class="modal sm">
  <form method="post" action="<?= e(url('/records/lead/' . $l['id'] . '/erase')) ?>">
    <?= csrf_field() ?>
    <div class="modal-head"><h3>Erase personal data</h3><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
    <div class="modal-body"><p class="muted small">Permanently anonymises this lead's personal data (name, contact details, answers, notes, files, message contents) to fulfil a GDPR erasure request. This cannot be undone.</p>
      <div class="field"><label>Type ERASE to confirm</label><input name="confirm" required autocomplete="off"></div></div>
    <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-danger">Erase permanently</button></div>
  </form>
</div></div>
<?php endif; ?>
