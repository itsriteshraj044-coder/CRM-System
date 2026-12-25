<?php
use App\Services\Inbox;

/** @var array $threads @var ?array $thread @var array $messages @var array $filters */
$t = $thread;
$threadUrl = fn (int $id) => url('/inbox/' . $id, $filters);
$listUrl = fn (array $merge) => url('/inbox', array_filter(array_merge($filters, $merge), fn ($v) => $v !== '' && $v !== null));
$nameOf = fn (array $r) => $r['record_name'] ?: ($r['display_name'] ?: Inbox::displayAddress($r['channel'], $r['address']));
$statusColors = ['sent' => '#10b981', 'delivered' => '#10b981', 'read' => '#0ea5e9', 'queued' => '#64748b', 'failed' => '#ef4444', 'received' => '#22c55e'];
?>
<style>
  .ibx { display: grid; grid-template-columns: minmax(280px, 360px) minmax(0, 1fr); gap: 16px; height: calc(100vh - 190px); min-height: 520px; }
  .ibx > .card { display: flex; flex-direction: column; min-height: 0; overflow: hidden; }
  .ibx-tools { padding: 16px 16px 10px; display: flex; flex-direction: column; gap: 10px; border-bottom: 1px solid var(--border); }
  .ibx-tools input[type=search] { height: 40px; border-radius: 999px; }
  .ibx-tools .tabs { margin: 0; gap: 6px; }
  .ibx-tools .tabs a { height: 34px; padding: 0 13px; font-size: 12.5px; }
  .ibx-tools .seg { align-self: flex-start; max-width: 100%; overflow-x: auto; }
  .ibx-tools .seg a { height: 30px; font-size: 12.5px; padding: 0 11px; gap: 5px; }
  .ibx-list { overflow-y: auto; flex: 1; padding: 6px; }
  .ibx-item { display: flex; gap: 11px; padding: 11px 12px; border-radius: 16px; text-decoration: none; color: var(--text); align-items: flex-start; }
  .ibx-item:hover { background: var(--surface-3); }
  .ibx-item.active { background: var(--surface); box-shadow: var(--shadow-sm); }
  .ibx-item .avatar { position: relative; overflow: visible; }
  .ibx-ch { position: absolute; right: -4px; bottom: -4px; width: 18px; height: 18px; border-radius: 50%; display: grid; place-items: center; color: #fff; border: 2px solid var(--surface-2); }
  .ibx-ch .icon { width: 10px; height: 10px; }
  .ibx-item .ibx-main { min-width: 0; flex: 1; }
  .ibx-row { display: flex; justify-content: space-between; gap: 8px; align-items: baseline; }
  .ibx-name { font-weight: 650; font-size: 13.5px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .ibx-time { font-size: 11.5px; color: var(--text-3); white-space: nowrap; }
  .ibx-prev { font-size: 12.5px; color: var(--text-2); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; margin-top: 2px; }
  .ibx-item.unread .ibx-name, .ibx-item.unread .ibx-prev { color: var(--text); font-weight: 700; }
  .ibx-count { min-width: 20px; height: 20px; padding: 0 6px; border-radius: 999px; background: var(--ink); color: var(--on-ink); font-size: 11px; font-weight: 700; display: inline-grid; place-items: center; }
  .ibx-head { display: flex; gap: 12px; align-items: center; justify-content: space-between; padding: 14px 18px; border-bottom: 1px solid var(--border); flex-wrap: wrap; }
  .ibx-head .who { display: flex; gap: 11px; align-items: center; min-width: 0; }
  .ibx-head .who h2 { font-size: 16px; margin: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .ibx-head .acts { display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
  .ibx-head select { height: 36px; width: auto; min-width: 150px; font-size: 12.5px; border-radius: 999px; }
  .ibx-back { display: none; }
  .ibx-chip { display: inline-flex; align-items: center; gap: 5px; padding: 3px 10px; border-radius: 999px; background: var(--surface-3); font-size: 12px; font-weight: 600; color: var(--text); text-decoration: none; }
  .ibx-chip:hover { background: var(--border); }
  .ibx-msgs { flex: 1; overflow-y: auto; padding: 18px; display: flex; flex-direction: column; gap: 10px; background: var(--surface-2); }
  .ibx-day { align-self: center; font-size: 11.5px; color: var(--text-3); font-weight: 650; padding: 3px 12px; background: var(--surface); border-radius: 999px; margin: 6px 0; }
  .ibx-msg { max-width: min(78%, 620px); display: flex; flex-direction: column; gap: 3px; }
  .ibx-msg.in { align-self: flex-start; }
  .ibx-msg.out { align-self: flex-end; align-items: flex-end; }
  .ibx-bubble { padding: 10px 14px; border-radius: 18px; font-size: 13.5px; line-height: 1.5; white-space: pre-wrap; word-break: break-word; }
  .ibx-msg.in .ibx-bubble { background: var(--surface); border: 1px solid var(--border); border-bottom-left-radius: 6px; }
  .ibx-msg.out .ibx-bubble { background: var(--ink); color: var(--on-ink); border-bottom-right-radius: 6px; }
  .ibx-msg.failed .ibx-bubble { background: color-mix(in srgb, var(--danger) 12%, var(--surface)); color: var(--text); border: 1px dashed color-mix(in srgb, var(--danger) 55%, transparent); }
  .ibx-subj { font-weight: 700; display: block; margin-bottom: 4px; }
  .ibx-meta { font-size: 11px; color: var(--text-3); display: flex; gap: 6px; align-items: center; flex-wrap: wrap; }
  .ibx-reply { border-top: 1px solid var(--border); padding: 12px 16px 14px; }
  .ibx-reply textarea { min-height: 70px; max-height: 240px; resize: vertical; }
  .ibx-reply .ibx-reply-bar { display: flex; justify-content: space-between; gap: 10px; align-items: center; margin-top: 8px; flex-wrap: wrap; }
  .ibx-note { display: flex; gap: 10px; align-items: flex-start; padding: 10px 14px; border-radius: 14px; font-size: 12.5px; margin-bottom: 10px; background: color-mix(in srgb, var(--warning) 14%, var(--surface)); color: color-mix(in srgb, var(--warning) 55%, var(--text)); }
  .ibx-note.ok { background: color-mix(in srgb, var(--success) 12%, var(--surface)); color: color-mix(in srgb, var(--success) 70%, var(--text)); }
  .ibx-note .icon { width: 16px; height: 16px; flex-shrink: 0; margin-top: 1px; }
  .ibx-tpl { display: grid; grid-template-columns: 2fr 1fr; gap: 8px; margin-bottom: 8px; }
  .ibx-tpl input { height: 38px; }
  .ibx-tpl .full { grid-column: 1 / -1; }
  .ibx-event { align-self: center; max-width: 86%; font-size: 12px; color: var(--text-2); background: color-mix(in srgb, var(--warning) 12%, var(--surface)); border-radius: 12px; padding: 6px 12px; display: flex; gap: 6px; align-items: center; text-align: center; }
  .ibx-event .icon { width: 14px; height: 14px; flex-shrink: 0; }
  .ibx-hook { position: relative; }
  .ibx-hook summary { list-style: none; cursor: pointer; }
  .ibx-hook summary::-webkit-details-marker { display: none; }
  .ibx-hook-box { position: absolute; right: 0; top: calc(100% + 6px); z-index: 20; width: min(440px, 90vw); background: var(--surface); border: 1px solid var(--border); border-radius: 14px; box-shadow: var(--shadow-md, 0 8px 24px rgba(0,0,0,.12)); padding: 12px 14px; display: grid; gap: 6px; }
  .ibx-hook-box input { height: 36px; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; }
  .ibx-empty { flex: 1; display: grid; place-items: center; text-align: center; color: var(--text-3); padding: 30px; }
  @media (max-width: 860px) {
    .ibx { grid-template-columns: 1fr; height: auto; min-height: 0; }
    .ibx > .card { min-height: 70vh; }
    .ibx.has-thread .ibx-side, .ibx:not(.has-thread) .ibx-conv { display: none; }
    .ibx-back { display: inline-flex; }
    .ibx-msg { max-width: 90%; }
    .ibx-msgs { max-height: 62vh; }
  }
</style>

<div class="page-head">
  <div><h1>Inbox</h1><p>Every email, WhatsApp and SMS conversation in one place.</p></div>
  <div class="page-actions">
    <?php if ($unread['threads']): ?><span class="pill"><?= icon('mail-open', 'sm') ?> <?= (int) $unread['threads'] ?> unread conversation<?= $unread['threads'] === 1 ? '' : 's' ?></span><?php endif; ?>
    <?php if (!empty($smsWebhook)): ?>
      <details class="ibx-hook">
        <summary class="btn btn-sm"><?= icon('smartphone', 'sm') ?> Inbound SMS setup</summary>
        <div class="ibx-hook-box">
          <label for="ibx-sms-hook" class="small" style="font-weight:650">Twilio “A message comes in” webhook (HTTP POST)</label>
          <input id="ibx-sms-hook" readonly value="<?= e($smsWebhook) ?>" onclick="this.select()">
          <div class="xs subtle">Paste this into your Twilio number's Messaging configuration. Requests are verified with the Auth Token saved under Integrations → SMS Gateway (Twilio). Keep the URL private.</div>
        </div>
      </details>
    <?php endif; ?>
  </div>
</div>

<div class="ibx <?= $t ? 'has-thread' : '' ?>">
  <section class="card ibx-side" aria-label="Conversations">
    <div class="ibx-tools">
      <form method="get" action="<?= e(url('/inbox')) ?>">
        <?php foreach (['channel', 'box'] as $k): if (!empty($filters[$k])): ?><input type="hidden" name="<?= $k ?>" value="<?= e($filters[$k]) ?>"><?php endif; endforeach; ?>
        <input type="search" name="q" value="<?= e($search) ?>" placeholder="Search name, number, email or message…" aria-label="Search conversations">
      </form>
      <nav class="tabs" aria-label="Channel">
        <a href="<?= e($listUrl(['channel' => '', 'page' => null])) ?>" class="<?= $channel === '' ? 'active' : '' ?>">All</a>
        <?php foreach (Inbox::CHANNELS as $k => [$label, $ic]): ?>
          <a href="<?= e($listUrl(['channel' => $k, 'page' => null])) ?>" class="<?= $channel === $k ? 'active' : '' ?>"><?= icon($ic, 'sm') ?> <?= e($label) ?></a>
        <?php endforeach; ?>
      </nav>
      <div class="seg" role="tablist" aria-label="Folder">
        <?php foreach (App\Controllers\Org\InboxController::BOXES as $k => $label): ?>
          <a href="<?= e($listUrl(['box' => $k, 'page' => null])) ?>" class="<?= $box === $k ? 'active' : '' ?>"><?= e($label) ?><?php if ($k === 'unread' && $unread['threads']): ?> <span class="ibx-count"><?= (int) $unread['threads'] ?></span><?php endif; ?></a>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="ibx-list">
      <?php if (!$threads): ?>
        <div class="empty"><?= icon('inbox') ?><h3><?= $search !== '' ? 'No matches' : 'No conversations' ?></h3><p><?= $search !== '' ? 'Try another search.' : 'Messages you send to leads, contacts and customers, and WhatsApp messages they send you, appear here.' ?></p></div>
      <?php endif; ?>
      <?php foreach ($threads as $r): [$chLabel, $chIcon, $chColor] = Inbox::CHANNELS[$r['channel']]; $name = $nameOf($r); $isUnread = (int) ($r['my_unread'] ?? 0) > 0; ?>
        <a href="<?= e($threadUrl((int) $r['id'])) ?>" class="ibx-item <?= $t && (int) $t['id'] === (int) $r['id'] ? 'active' : '' ?> <?= $isUnread ? 'unread' : '' ?>">
          <span class="avatar"><?= e(initials($name)) ?><span class="ibx-ch" style="background:<?= e($chColor) ?>" title="<?= e($chLabel) ?>"><?= icon($chIcon) ?></span></span>
          <span class="ibx-main">
            <span class="ibx-row"><span class="ibx-name"><?= e($name) ?></span><span class="ibx-time" title="<?= e(fmt_datetime($r['last_message_at'])) ?>"><?= e($r['last_message_at'] ? time_ago($r['last_message_at']) : '') ?></span></span>
            <span class="ibx-row"><span class="ibx-prev"><?= $r['last_direction'] === 'outbound' ? '<span class="subtle">You: </span>' : '' ?><?= e($r['last_preview'] ?? '') ?></span><?php if ($isUnread): ?><span class="ibx-count"><?= (int) $r['my_unread'] ?></span><?php endif; ?></span>
            <?php if ($r['assignee_name']): ?><span class="xs subtle"><?= icon('user-check', 'sm') ?> <?= e($r['assignee_name']) ?></span><?php endif; ?>
          </span>
        </a>
      <?php endforeach; ?>
      <?php if ($page > 1 || $more): ?>
        <div class="flex between" style="padding:10px 6px">
          <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($listUrl(['page' => $page - 1])) ?>"><?= icon('chevron-left', 'sm') ?> Newer</a><?php else: ?><span></span><?php endif; ?>
          <?php if ($more): ?><a class="btn btn-sm" href="<?= e($listUrl(['page' => $page + 1])) ?>">Older <?= icon('chevron-right', 'sm') ?></a><?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  </section>

  <section class="card ibx-conv" aria-label="Conversation">
    <?php if (!$t): ?>
      <div class="ibx-empty"><div><?= icon('messages-square') ?><h3 style="margin:10px 0 4px;color:var(--text)">Select a conversation</h3><p class="small">Pick a thread on the left to read and reply.</p></div></div>
    <?php else:
      [$chLabel, $chIcon, $chColor] = Inbox::CHANNELS[$t['channel']];
      $name = $nameOf($t);
      $closed = $t['status'] === 'closed';
      $canManage = can('inbox.reply');
    ?>
      <div class="ibx-head">
        <div class="who">
          <a href="<?= e($listUrl([])) ?>" class="btn btn-sm btn-icon btn-ghost ibx-back" aria-label="Back to conversations"><?= icon('arrow-left', 'sm') ?></a>
          <span class="avatar"><?= e(initials($name)) ?></span>
          <div style="min-width:0">
            <h2><?= e($name) ?></h2>
            <div class="flex flex-wrap gap-sm xs subtle" style="align-items:center;margin-top:3px">
              <span class="badge" style="--badge:<?= e($chColor) ?>"><?= e($chLabel) ?></span>
              <span><?= e(Inbox::displayAddress($t['channel'], $t['address'])) ?></span>
              <?php if ($t['record_exists'] && isset(Inbox::RELATED[$t['related_type']])): [$relLabel, $relUrl, $relIcon] = Inbox::RELATED[$t['related_type']]; ?>
                <a class="ibx-chip" href="<?= e(url($relUrl . (int) $t['related_id'])) ?>"><?= icon($relIcon, 'sm') ?> <?= e($relLabel) ?>: <?= e($t['record_name']) ?></a>
              <?php else: ?>
                <span class="ibx-chip" title="No lead, contact or customer has this address"><?= icon('link-2-off', 'sm') ?> Not linked</span>
              <?php endif; ?>
              <?php if ($closed): ?><span class="badge" style="--badge:#64748b">Closed</span><?php endif; ?>
            </div>
          </div>
        </div>
        <div class="acts">
          <?php if ($canManage): ?>
            <form method="post" action="<?= e(url('/inbox/' . (int) $t['id'] . '/assign')) ?>" class="inline-form">
              <?= csrf_field() ?>
              <select name="assigned_to" aria-label="Assign conversation" onchange="this.form.submit()">
                <option value="">Unassigned</option>
                <?php foreach ($users as $u): ?><option value="<?= (int) $u['id'] ?>" <?= selected($u['id'], $t['assigned_to']) ?>><?= (int) $u['id'] === (int) user()['id'] ? 'Me (' . e($u['name']) . ')' : e($u['name']) ?></option><?php endforeach; ?>
              </select>
              <noscript><button class="btn btn-sm">Assign</button></noscript>
            </form>
            <form method="post" action="<?= e(url('/inbox/' . (int) $t['id'] . '/status')) ?>" class="inline-form">
              <?= csrf_field() ?><input type="hidden" name="status" value="<?= $closed ? 'open' : 'closed' ?>">
              <button class="btn btn-sm"><?= $closed ? icon('rotate-ccw', 'sm') . ' Reopen' : icon('check-circle-2', 'sm') . ' Close' ?></button>
            </form>
          <?php elseif ($t['assignee_name']): ?>
            <span class="pill"><?= icon('user-check', 'sm') ?> <?= e($t['assignee_name']) ?></span>
          <?php endif; ?>
          <form method="post" action="<?= e(url('/inbox/' . (int) $t['id'] . '/read')) ?>" class="inline-form">
            <?= csrf_field() ?><input type="hidden" name="unread" value="1">
            <button class="btn btn-sm btn-ghost" title="Mark as unread"><?= icon('mail', 'sm') ?><span class="hide-sm"> Mark unread</span></button>
          </form>
        </div>
      </div>

      <div class="ibx-msgs" id="ibx-msgs">
        <?php if (!$messages): ?><div class="ibx-empty small">No messages yet.</div><?php endif; ?>
        <?php $day = null; foreach ($messages as $m):
          $d = fmt_date($m['created_at'], 'M d, Y');
          if (($m['kind'] ?? '') === 'event'): ?>
          <?php if ($d !== $day): $day = $d; ?><div class="ibx-day"><?= e($d) ?></div><?php endif; ?>
          <div class="ibx-event" role="note"><?= icon($m['type'] === 'opt_out' ? 'ban' : 'info') ?><span><?= e($m['body'] ?? 'System note') ?> · <?= e(fmt_date($m['created_at'], 'g:i A')) ?></span></div>
          <?php continue; endif;
          $in = $m['direction'] === 'inbound';
          $failed = $m['status'] === 'failed';
          $text = Inbox::plainText($m['body'], $m['channel']);
        ?>
          <?php if ($d !== $day): $day = $d; ?><div class="ibx-day"><?= e($d) ?></div><?php endif; ?>
          <div class="ibx-msg <?= $in ? 'in' : 'out' ?> <?= $failed ? 'failed' : '' ?>">
            <div class="ibx-bubble"><?php if ($m['channel'] === 'email' && $m['subject']): ?><span class="ibx-subj"><?= e($m['subject']) ?></span><?php endif; ?><?= $text !== '' ? e($text) : '<span class="subtle">(empty message)</span>' ?></div>
            <div class="ibx-meta">
              <?php if (!$in): ?><span><?= e($m['user_name'] ?? 'System') ?></span>·<?php endif; ?>
              <span title="<?= e(fmt_datetime($m['created_at'])) ?>"><?= e(fmt_date($m['created_at'], 'g:i A')) ?></span>
              <?php if (!$in): ?>· <span style="color:<?= e($statusColors[$m['status']] ?? '#64748b') ?>;font-weight:650"><?= e(ucfirst($m['status'])) ?></span><?php endif; ?>
              <?php if ($failed && $m['error']): ?><span title="<?= e($m['error']) ?>">— <?= e(str_limit($m['error'], 80)) ?></span><?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="ibx-reply">
        <?php if (!$reply['ok']): ?>
          <div class="ibx-note"><?= icon('lock') ?><div><?= e($reply['reason']) ?></div></div>
        <?php else: ?>
          <?php if ($t['channel'] === 'whatsapp'): ?>
            <?php if ($windowLeft > 0): ?>
              <div class="ibx-note ok"><?= icon('clock') ?><div>Customer service window open for <strong><?= e($windowLeft >= 3600 ? floor($windowLeft / 3600) . 'h ' . floor(($windowLeft % 3600) / 60) . 'm' : max(1, (int) floor($windowLeft / 60)) . 'm') ?></strong> — free-form replies are allowed until 24 hours after the customer's last message.</div></div>
            <?php else: ?>
              <div class="ibx-note"><?= icon('alarm-clock-off') ?><div>WhatsApp only allows free-form messages within <strong>24 hours of the customer's last message</strong>. <?= $t['last_inbound_at'] ? 'Their last message was ' . e(time_ago($t['last_inbound_at'])) . '.' : 'This customer has not messaged you yet.' ?> You can still send an approved <strong>message template</strong>; once they reply, the window reopens.</div></div>
            <?php endif; ?>
          <?php endif; ?>
          <form method="post" action="<?= e(url('/inbox/' . (int) $t['id'] . '/reply')) ?>" id="ibx-form">
            <?= csrf_field() ?>
            <?php if ($t['channel'] === 'email'): ?>
              <input name="subject" maxlength="200" placeholder="Subject (defaults to Re: last subject)" value="<?= e(old('subject')) ?>" style="height:38px;margin-bottom:8px" aria-label="Subject">
            <?php endif; ?>
            <?php if ($t['channel'] === 'whatsapp' && $windowLeft <= 0): ?>
              <div class="ibx-tpl">
                <input name="template" required maxlength="120" pattern="[a-z0-9_]+" placeholder="Approved template name, e.g. follow_up" value="<?= e(old('template')) ?>" aria-label="Template name">
                <input name="language" maxlength="20" placeholder="Language (en_US)" value="<?= e(old('language')) ?>" aria-label="Template language">
                <input name="params" class="full" maxlength="1000" placeholder="Body parameters, comma separated (optional)" value="<?= e(old('params')) ?>" aria-label="Template parameters">
              </div>
              <?= error_for('template') ?>
            <?php else: ?>
              <textarea name="body" id="ibx-body" required maxlength="<?= $t['channel'] === 'whatsapp' ? 4096 : 20000 ?>" placeholder="Reply by <?= e($chLabel) ?> to <?= e($name) ?>…" aria-label="Message"><?= e(old('body')) ?></textarea>
              <?= error_for('body') ?>
            <?php endif; ?>
            <div class="ibx-reply-bar">
              <span class="xs subtle"><?= $t['channel'] === 'whatsapp' && $windowLeft <= 0 ? 'Templates must be approved in WhatsApp Manager.' : 'Ctrl + Enter to send' ?></span>
              <button class="btn btn-primary btn-sm"><?= icon('send', 'sm') ?> <?= $t['channel'] === 'whatsapp' && $windowLeft <= 0 ? 'Send template' : 'Send' ?></button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>
  </section>
</div>

<?php \App\Core\View::push('scripts'); ?>
<script>
(function () {
  var box = document.getElementById('ibx-msgs');
  if (box) { box.scrollTop = box.scrollHeight; }
  var body = document.getElementById('ibx-body');
  if (body) {
    body.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) { e.preventDefault(); document.getElementById('ibx-form').requestSubmit(); }
    });
  }
})();
</script>
<?php \App\Core\View::endPush(); ?>
