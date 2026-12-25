<?php
/** Document page: rendered document, actions, signing link, details and status timeline. */
use App\Services\Documents;

$base = '/documents/' . $doc['id'];
$status = $doc['status'];
$isDraft = $status === 'draft';
$canSend = can('documents.send') && in_array($status, ['draft', 'sent', 'viewed'], true) && $integrityOk;
$canVoid = can('documents.edit') && in_array($status, ['draft', 'sent', 'viewed', 'declined'], true);
$client = $doc['customer_name'] ?: ($doc['company_name'] ?: ($doc['contact_name'] ?: ''));
$link = function (?int $id, ?string $name, string $seg, string $perm): string {
    if (!$id || $name === null || trim($name) === '') {
        return '—';
    }
    return can($perm) ? '<a href="' . e(url('/' . $seg . '/' . $id)) . '">' . e($name) . '</a>' : e($name);
};
$expiresDefault = $doc['expires_at'] ? max(0, (int) ceil((strtotime($doc['expires_at'] . ' UTC') - time()) / 86400)) : ($isDraft ? 30 : 0);
$events = [
    'created_at' => ['Created', 'file-plus'], 'sent_at' => ['Sent for signature', 'send'], 'viewed_at' => ['Opened by the client', 'eye'],
    'signed_at' => ['Signed', 'badge-check'], 'declined_at' => ['Declined', 'x-circle'],
];
?>
<link rel="stylesheet" href="<?= asset('css/documents.css') ?>">
<div class="page-head">
  <div>
    <div class="breadcrumb"><a href="<?= e(url('/documents')) ?>">Documents</a> / <?= e($doc['number']) ?></div>
    <h1><?= e($doc['title']) ?> <?= Documents::badge($doc) ?></h1>
    <p><span class="mono"><?= e($doc['number']) ?></span><?= $client !== '' ? ' · ' . e($client) : '' ?><?= $doc['signer_email'] ? ' · ' . e($doc['signer_email']) : '' ?></p>
  </div>
  <div class="page-actions">
    <button type="button" class="btn" onclick="window.print()"><?= icon('printer', 'sm') ?> Print</button>
    <a class="btn" href="<?= e(url($base . '/pdf')) ?>" download><?= icon('download', 'sm') ?> Download PDF</a>
    <?php if ($canSend): ?><button type="button" class="btn btn-primary" data-modal-open="send-modal"><?= icon('send', 'sm') ?> <?= $isDraft ? 'Send for signature' : 'Resend' ?></button><?php endif; ?>
    <?php if ($isDraft && can('documents.edit')): ?><a class="btn" href="<?= e(url($base . '/edit')) ?>"><?= icon('pencil', 'sm') ?> Edit</a><?php endif; ?>
    <?php if (can('documents.create')): ?>
      <form method="post" action="<?= e(url($base . '/duplicate')) ?>" class="inline-form"><?= csrf_field() ?><button class="btn" type="submit"><?= icon('copy', 'sm') ?> Duplicate</button></form>
    <?php endif; ?>
    <?php if ($canVoid): ?>
      <form method="post" action="<?= e(url($base . '/void')) ?>" class="inline-form" data-confirm="Void <?= e($doc['number']) ?>? The signing link will stop working."><?= csrf_field() ?><button class="btn btn-ghost" type="submit"><?= icon('ban', 'sm') ?> Void</button></form>
    <?php endif; ?>
    <?php if (can('documents.delete')): ?>
      <form method="post" action="<?= e(url($base . '/delete')) ?>" class="inline-form" data-confirm="Delete <?= e($doc['number']) ?>? This cannot be undone."><?= csrf_field() ?><button class="btn btn-ghost text-danger btn-icon" type="submit" aria-label="Delete"><?= icon('trash-2', 'sm') ?></button></form>
    <?php endif; ?>
  </div>
</div>

<div class="grid grid-sidebar doc-layout">
  <div>
    <?php if ($isDraft): ?>
      <div class="alert alert-info doc-preview-note"><?= icon('info') ?><div>Preview of the draft. Placeholders are filled in from the linked records now; highlighted ones are still empty or unknown. The text is locked when you send it.</div></div>
    <?php elseif (!$integrityOk): ?>
      <div class="alert alert-error"><?= icon('alert-triangle') ?><div>The stored text no longer matches the SHA-256 fingerprint taken when it was sent. The client cannot sign it. Duplicate the document to send a new version.</div></div>
    <?php endif; ?>
    <?= \App\Core\View::partial('org/documents/_paper', ['doc' => $doc, 'html' => $html, 'org' => $org, 'signatureUrl' => $signatureUrl]) ?>
  </div>

  <aside class="stack doc-aside">
    <?php if (in_array($status, ['sent', 'viewed', 'signed', 'declined'], true)): ?>
    <div class="card"><div class="card-head"><h3><?= $status === 'signed' ? 'Signed copy link' : 'Signing link' ?></h3></div><div class="card-body">
      <p class="small muted"><?= $status === 'signed' ? 'The client can open the signed copy and its certificate here.' : 'Anyone with this link can view and sign the document.' ?></p>
      <div class="copy-field"><input id="sign-link" value="<?= e($signUrl) ?>" readonly aria-label="Signing link"><button type="button" class="btn btn-sm" data-copy="sign-link" aria-label="Copy link"><?= icon('copy', 'sm') ?></button></div>
      <div class="mt-1"><a class="small" href="<?= e($signUrl) ?>" target="_blank" rel="noopener">Open client view</a></div>
    </div></div>
    <?php endif; ?>

    <div class="card"><div class="card-head"><h3>Details</h3></div><div class="card-body"><dl class="kv">
      <dt>Owner</dt><dd><?= e($doc['owner_name'] ?? 'Unassigned') ?></dd>
      <dt>Signer</dt><dd><?= e(trim($signer['name'] . ($signer['email'] !== '' ? ' <' . $signer['email'] . '>' : '')) ?: '—') ?></dd>
      <?php if ($doc['customer_id']): ?><dt>Customer</dt><dd><?= $link((int) $doc['customer_id'], $doc['customer_name'], 'customers', 'customers.view') ?></dd><?php endif; ?>
      <?php if ($doc['company_id']): ?><dt>Company</dt><dd><?= $link((int) $doc['company_id'], $doc['company_name'], 'companies', 'companies.view') ?></dd><?php endif; ?>
      <?php if ($doc['contact_id']): ?><dt>Contact</dt><dd><?= $link((int) $doc['contact_id'], $doc['contact_name'], 'contacts', 'contacts.view') ?></dd><?php endif; ?>
      <?php if ($doc['deal_id']): ?><dt>Deal</dt><dd><?= $link((int) $doc['deal_id'], $doc['deal_title'], 'deals', 'deals.view') ?></dd><?php endif; ?>
      <?php if ($doc['expires_at']): ?><dt>Expires</dt><dd><?= e(fmt_datetime($doc['expires_at'])) ?></dd><?php endif; ?>
      <?php if ($doc['decline_reason']): ?><dt>Decline reason</dt><dd><?= e($doc['decline_reason']) ?></dd><?php endif; ?>
      <?php if ($doc['content_hash']): ?><dt>SHA-256</dt><dd class="doc-hash"><?= e($doc['content_hash']) ?></dd><?php endif; ?>
    </dl></div></div>

    <div class="card"><div class="card-head"><h3>Status</h3></div><div class="card-body" style="padding-top:4px">
      <ul class="list">
        <?php foreach ($events as $col => [$eLabel, $eIcon]): if (empty($doc[$col])) continue; ?>
          <li><?= icon($eIcon, 'sm') ?><div style="min-width:0"><div class="small"><strong><?= e($eLabel) ?></strong></div><div class="xs subtle"><?= e(fmt_datetime($doc[$col])) ?></div></div></li>
        <?php endforeach; ?>
      </ul>
    </div></div>

    <?php if ($history): ?>
    <div class="card"><div class="card-head"><h3>History</h3></div><div class="card-body" style="padding-top:4px">
      <ul class="list">
        <?php foreach ($history as $h): ?>
          <li><?= icon('history', 'sm') ?><div style="min-width:0"><div class="small" style="word-break:break-word"><?= e($h['description'] ?: $h['action']) ?></div><div class="xs subtle"><?= e($h['actor_name'] ?: 'System') ?> · <?= e(time_ago($h['created_at'])) ?></div></div></li>
        <?php endforeach; ?>
      </ul>
    </div></div>
    <?php endif; ?>
  </aside>
</div>

<?php if ($canSend): ?>
<div class="modal-backdrop" id="send-modal"><div class="modal"><form method="post" action="<?= e(url($base . '/send')) ?>">
  <?= csrf_field() ?>
  <div class="modal-head"><h2><?= $isDraft ? 'Send for signature' : 'Resend signing link' ?></h2><button type="button" class="icon-btn" data-modal-close aria-label="Close"><?= icon('x') ?></button></div>
  <div class="modal-body">
    <div class="form-grid">
      <div class="field"><label for="send-name">Signer name</label><input id="send-name" name="signer_name" value="<?= e($signer['name']) ?>" maxlength="120"></div>
      <div class="field"><label for="send-email">Signer email</label><input id="send-email" type="email" name="signer_email" value="<?= e($signer['email']) ?>" maxlength="190" placeholder="client@example.com"></div>
    </div>
    <div class="field"><label for="send-exp">Link expires after (days)</label><input id="send-exp" type="number" name="expires_days" min="0" max="365" value="<?= (int) $expiresDefault ?>"><div class="field-help">0 = never expires.</div></div>
    <div class="field"><label for="send-msg">Message (optional)</label><textarea id="send-msg" name="message" rows="5" maxlength="5000" placeholder="A short note for your client"></textarea>
      <div class="field-help"><?= $isDraft ? 'Sending fills in the placeholders, locks the text and records its SHA-256 fingerprint.' : 'The locked text is not changed.' ?></div></div>
  </div>
  <div class="modal-foot">
    <button type="button" class="btn" data-modal-close>Cancel</button>
    <?php if ($isDraft): ?><button class="btn" type="submit" name="mode" value="link"><?= icon('link', 'sm') ?> Just create the link</button><?php endif; ?>
    <button class="btn btn-primary" type="submit" name="mode" value="email"><?= icon('send', 'sm') ?> Send email</button>
  </div>
</form></div></div>
<?php endif; ?>
