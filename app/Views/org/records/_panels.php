<?php
/**
 * Shared record panels: interaction logger, timeline, notes, files and send modals.
 * @var string $type  lead|contact|company|customer|deal
 * @var int    $id
 * @var array  $record
 */
use App\Core\Auth;
use App\Core\DB;
use App\Core\Tenant;
use App\Services\Activity;
use App\Controllers\Org\RecordController;

$def = RecordController::TYPES[$type];
$canEdit = can($def[2] . '.edit');
$canSend = can('communication.send');
$timeline = Activity::timeline($type, (int) $id);
$notes = DB::select('SELECT n.*, u.name AS user_name FROM notes n LEFT JOIN users u ON u.id = n.user_id WHERE n.organization_id = ? AND n.notable_type = ? AND n.notable_id = ? ORDER BY n.is_pinned DESC, n.created_at DESC', [Tenant::id(), $type, $id]);
$files = DB::select('SELECT a.*, u.name AS user_name FROM attachments a LEFT JOIN users u ON u.id = a.user_id WHERE a.organization_id = ? AND a.attachable_type = ? AND a.attachable_id = ? ORDER BY a.created_at DESC', [Tenant::id(), $type, $id]);
$email = RecordController::recordEmail($type, $record);
$phone = RecordController::recordPhone($type, $record);
$base = '/records/' . $type . '/' . (int) $id;
?>
<?php if ($canEdit): ?>
<div class="card mb-2">
  <div class="card-body">
    <form method="post" action="<?= e(url($base . '/notes')) ?>">
      <?= csrf_field() ?>
      <div class="flex flex-wrap mb-1">
        <div class="seg" role="radiogroup" aria-label="Interaction type">
          <?php foreach (['note' => 'Note', 'call' => 'Call', 'email' => 'Email', 'meeting' => 'Meeting'] as $k => $l): ?>
            <label style="margin:0" class="rec-kind"><input type="radio" name="kind" value="<?= $k ?>" <?= $k === 'note' ? 'checked' : '' ?> class="sr-only"><span class="<?= $k === 'note' ? 'active' : '' ?>" style="display:inline-block;padding:5px 12px;border-radius:8px;cursor:pointer;font-weight:550;font-size:13px"><?= $l ?></span></label>
          <?php endforeach; ?>
        </div>
        <input type="text" name="outcome" placeholder="Outcome (e.g. Interested, No answer)" class="rec-extra hidden" style="max-width:240px;height:32px">
        <input type="number" name="duration" min="0" placeholder="Minutes" class="rec-extra hidden" style="max-width:110px;height:32px">
      </div>
      <textarea name="body" placeholder="Write a note or summarize the interaction…" required style="min-height:70px"></textarea>
      <div class="flex between mt-1">
        <div class="quick-actions">
          <?php if ($canSend): ?>
            <button type="button" class="btn btn-sm" data-modal-open="send-email" <?= $email ? '' : 'disabled title="No email address"' ?>><?= icon('mail', 'sm') ?> Email</button>
            <button type="button" class="btn btn-sm" data-modal-open="send-whatsapp" <?= $phone ? '' : 'disabled title="No phone number"' ?>><?= icon('message-circle', 'sm') ?> WhatsApp</button>
            <button type="button" class="btn btn-sm" data-modal-open="send-sms" <?= $phone ? '' : 'disabled title="No phone number"' ?>><?= icon('smartphone', 'sm') ?> SMS</button>
          <?php endif; ?>
          <?php if ($phone): ?><a class="btn btn-sm btn-ghost" href="tel:<?= e($phone) ?>"><?= icon('phone', 'sm') ?> Call</a><?php endif; ?>
        </div>
        <button class="btn btn-primary btn-sm" type="submit">Save</button>
      </div>
    </form>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-body">
    <div class="tabs">
      <button class="active" data-tab="tab-timeline">Timeline (<?= count($timeline) ?>)</button>
      <button data-tab="tab-notes">Notes (<?= count($notes) ?>)</button>
      <button data-tab="tab-files">Files (<?= count($files) ?>)</button>
    </div>
    <div class="tab-panel active" id="tab-timeline">
      <?php if (!$timeline): ?><div class="empty small">No activity yet.</div><?php endif; ?>
      <div class="timeline">
        <?php foreach ($timeline as $a):
            [$tl, $ic, $col] = Activity::TYPES[$a['type']] ?? [ucfirst($a['type']), 'circle', '#64748b'];
            $meta = $a['meta'] ? (json_decode((string) $a['meta'], true) ?: []) : []; ?>
          <div class="timeline-item">
            <div class="timeline-icon" style="color:<?= e($col) ?>;background:color-mix(in srgb, <?= e($col) ?> 12%, transparent)"><?= icon($ic, 'sm') ?></div>
            <div class="timeline-body">
              <div class="t"><?= e($a['title']) ?></div>
              <div class="m"><?= e($a['user_name'] ?? 'System') ?> · <?= e(fmt_datetime($a['created_at'])) ?><?php if (!empty($meta['error'])): ?> · <span class="text-danger"><?= e($meta['error']) ?></span><?php endif; ?><?php if (!empty($meta['duration_min'])): ?> · <?= (int) $meta['duration_min'] ?> min<?php endif; ?></div>
              <?php if ($a['body']): ?><div class="b"><?= e($a['body']) ?></div><?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="tab-panel" id="tab-notes">
      <?php if (!$notes): ?><div class="empty small">No notes yet.</div><?php endif; ?>
      <?php foreach ($notes as $n): ?>
        <div style="border:1px solid var(--border);border-radius:10px;padding:12px;margin-bottom:10px;<?= $n['is_pinned'] ? 'background:var(--primary-50)' : '' ?>">
          <div class="flex between">
            <div class="small muted"><?= $n['is_pinned'] ? icon('pin', 'sm') . ' ' : '' ?><?= e($n['user_name'] ?? 'System') ?> · <?= e(fmt_datetime($n['created_at'])) ?></div>
            <?php if ($canEdit || (int) $n['user_id'] === Auth::id()): ?>
            <div class="flex gap-sm">
              <?php if ($canEdit): ?><form method="post" action="<?= e(url('/notes/' . $n['id'] . '/pin')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn btn-xs btn-ghost"><?= $n['is_pinned'] ? 'Unpin' : 'Pin' ?></button></form><?php endif; ?>
              <form method="post" action="<?= e(url('/notes/' . $n['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this note?"><?= csrf_field() ?><button class="btn btn-xs btn-ghost text-danger">Delete</button></form>
            </div>
            <?php endif; ?>
          </div>
          <div style="white-space:pre-wrap;margin-top:6px"><?= e($n['body']) ?></div>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="tab-panel" id="tab-files">
      <?php if ($canEdit): ?>
        <form method="post" action="<?= e(url($base . '/attachments')) ?>" enctype="multipart/form-data" class="flex flex-wrap mb-2">
          <?= csrf_field() ?>
          <input type="file" name="file" required style="max-width:340px">
          <button class="btn btn-sm" type="submit"><?= icon('upload', 'sm') ?> Upload</button>
          <span class="xs subtle">Max <?= (int) config('app.uploads.max_size_mb') ?> MB · <?= e(implode(', ', config('app.uploads.allowed'))) ?></span>
        </form>
      <?php endif; ?>
      <?php if (!$files): ?><div class="empty small">No files uploaded.</div><?php else: ?>
      <ul class="list">
        <?php foreach ($files as $f): ?>
          <li>
            <?= icon('file', 'sm') ?>
            <div style="flex:1;min-width:0"><a href="<?= e(url('/attachments/' . $f['id'])) ?>" class="truncate"><?= e($f['original_name']) ?></a>
              <div class="xs subtle"><?= e(number_format($f['size'] / 1024, 1)) ?> KB · <?= e($f['user_name'] ?? '') ?> · <?= e(fmt_date($f['created_at'])) ?></div></div>
            <?php if ($canEdit): ?><form method="post" action="<?= e(url('/attachments/' . $f['id'] . '/delete')) ?>" class="inline-form" data-confirm="Delete this file permanently?"><?= csrf_field() ?><button class="btn btn-xs btn-ghost text-danger"><?= icon('trash-2', 'sm') ?></button></form><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div>
  </div>
</div>

<?php if ($canSend): ?>
<div class="modal-backdrop" id="send-email"><div class="modal"><form method="post" action="<?= e(url($base . '/send/email')) ?>">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>Send email</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <p class="small muted">To: <strong><?= e($email ?? '—') ?></strong></p>
    <div class="field"><label>Subject</label><input name="subject" required maxlength="200"></div>
    <div class="field"><label>Message</label><textarea name="body" required style="min-height:160px"></textarea></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Send email</button></div>
</form></div></div>
<div class="modal-backdrop" id="send-whatsapp"><div class="modal"><form method="post" action="<?= e(url($base . '/send/whatsapp')) ?>">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>Send WhatsApp</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <p class="small muted">To: <strong><?= e($phone ?? '—') ?></strong>. Free-text messages only reach people who messaged you in the last 24 hours; otherwise use an approved template.</p>
    <div class="field"><label>Message</label><textarea name="text" maxlength="4000"></textarea></div>
    <div class="divider-text">or approved template</div>
    <div class="form-grid">
      <div class="field"><label>Template name</label><input name="template" placeholder="e.g. lead_welcome"></div>
      <div class="field"><label>Language</label><input name="language" value="en_US"></div>
      <div class="field span-2"><label>Body parameters (comma separated)</label><input name="params"></div>
    </div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Send</button></div>
</form></div></div>
<div class="modal-backdrop" id="send-sms"><div class="modal"><form method="post" action="<?= e(url($base . '/send/sms')) ?>">
  <?= csrf_field() ?>
  <div class="modal-head"><h3>Send SMS</h3><button type="button" class="icon-btn" data-modal-close><?= icon('x') ?></button></div>
  <div class="modal-body">
    <p class="small muted">To: <strong><?= e($phone ?? '—') ?></strong></p>
    <div class="field"><label>Message</label><textarea name="text" required maxlength="1000"></textarea></div>
  </div>
  <div class="modal-foot"><button type="button" class="btn" data-modal-close>Cancel</button><button class="btn btn-primary" type="submit">Send SMS</button></div>
</form></div></div>
<?php endif; ?>
<?php \App\Core\View::push('scripts'); ?>
<script>
document.querySelectorAll('.rec-kind input').forEach(function (r) {
  r.addEventListener('change', function () {
    document.querySelectorAll('.rec-kind span').forEach(function (s) { s.classList.remove('active'); s.style.background = ''; s.style.boxShadow = ''; });
    var span = r.nextElementSibling; span.style.background = 'var(--surface)'; span.style.boxShadow = 'var(--shadow-sm)';
    document.querySelectorAll('.rec-extra').forEach(function (x) { x.classList.toggle('hidden', r.value === 'note'); });
  });
});
document.querySelectorAll('.rec-kind input:checked').forEach(function (r) { r.dispatchEvent(new Event('change')); });
</script>
<?php \App\Core\View::endPush(); ?>
