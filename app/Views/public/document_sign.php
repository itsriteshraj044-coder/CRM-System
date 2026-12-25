<?php
/**
 * Client signing page of a document (no login). Rendered inside the document's organization context.
 * @var array $doc @var array $org @var string $html @var bool $canSign @var bool $integrityOk @var bool $expired @var ?string $signatureUrl
 */
use App\Core\View;
use App\Services\Documents;

$brandName = $org['custom_crm_name'] ?: $org['name'];
$token = $doc['public_token'];
echo View::partial('partials/head', [
    'title' => $doc['title'], 'brandName' => $org['name'],
    'primary' => $org['primary_color'] ?: (string) \App\Core\Settings::platform('branding.primary_color', '#4f46e5'),
    'favicon' => $org['favicon_path'] ?: null,
]);
?>
<body>
<link rel="stylesheet" href="<?= asset('css/documents.css') ?>">
<main class="doc-public">
  <div class="doc-public-bar">
    <div class="small muted"><?= e($doc['title']) ?> from <strong><?= e($org['name']) ?></strong></div>
    <div class="doc-public-actions">
      <button type="button" class="btn btn-sm" onclick="window.print()"><?= icon('printer', 'sm') ?> Print</button>
      <a class="btn btn-sm" href="<?= e(url('/sign/' . $token . '/pdf')) ?>" download><?= icon('download', 'sm') ?> Download PDF</a>
    </div>
  </div>
  <?= View::partial('partials/alerts') ?>

  <?php if ($doc['status'] === 'signed'): ?>
    <div class="alert alert-success doc-no-print"><?= icon('check-circle-2') ?><div>This document was signed by <?= e($doc['signature_name_typed']) ?> on <?= e(Documents::utc($doc['signed_at'])) ?>. You can print or save this copy for your records.</div></div>
  <?php elseif ($doc['status'] === 'declined'): ?>
    <div class="alert alert-info doc-no-print"><?= icon('info') ?><div>This document was declined. Contact <?= e($brandName) ?> if you would like a revised version.</div></div>
  <?php elseif ($expired): ?>
    <div class="alert alert-warning doc-no-print"><?= icon('clock') ?><div>This signing link expired on <?= e(Documents::utc($doc['expires_at'])) ?>. Please ask <?= e($brandName) ?> to send you a new one.</div></div>
  <?php elseif (!$integrityOk): ?>
    <div class="alert alert-error doc-no-print"><?= icon('alert-triangle') ?><div>This document has changed since it was sent to you, so it cannot be signed. Please ask <?= e($brandName) ?> for a new copy.</div></div>
  <?php endif; ?>

  <?= View::partial('org/documents/_paper', ['doc' => $doc, 'html' => $html, 'org' => $org, 'signatureUrl' => $signatureUrl]) ?>

  <?php if ($canSign): ?>
  <section class="card doc-sign-card" aria-labelledby="sign-title">
    <div class="card-body">
      <h2 id="sign-title">Sign this document</h2>
      <p class="muted small">Type your full name, then draw your signature (or switch to a typed signature).</p>
      <form method="post" action="<?= e(url('/sign/' . $token)) ?>" data-sign-form>
        <?= csrf_field() ?>
        <input type="hidden" name="hash" value="<?= e($doc['content_hash']) ?>">
        <input type="hidden" name="sign_mode" value="type" data-sign-mode>
        <input type="hidden" name="signature" value="" data-signature>
        <div class="field"><label class="req" for="signer-name">Your full name</label>
          <input id="signer-name" name="signer_name" maxlength="120" required autocomplete="name" value="<?= e($doc['signer_name'] ?? '') ?>" data-signer-name></div>

        <div class="sig-modes" role="tablist" aria-label="Signature method" data-sig-modes hidden>
          <button type="button" class="active" data-mode="draw" role="tab" aria-selected="true">Draw</button>
          <button type="button" data-mode="type" role="tab" aria-selected="false">Type</button>
        </div>
        <div data-pane="draw" hidden>
          <div class="sig-pad-wrap">
            <canvas data-sig-pad aria-label="Signature pad: draw your signature with a mouse, pen or finger" role="img"></canvas>
            <span class="sig-pad-hint" data-sig-hint>Sign here with your mouse or finger</span>
            <button type="button" class="btn btn-sm sig-pad-clear" data-sig-clear>Clear</button>
          </div>
        </div>
        <div data-pane="type">
          <div class="sig-typed-preview" data-typed-preview aria-hidden="true"><?= e($doc['signer_name'] ?? '') ?></div>
        </div>
        <p class="xs subtle mt-1" data-sig-error role="alert" hidden style="color:var(--danger)">Please draw your signature in the box.</p>

        <label class="sig-agree"><input type="checkbox" name="agree" value="1" required>
          <span>I have read this document and agree to sign it electronically. I understand my electronic signature is legally binding, just like a handwritten one.
          <span class="xs subtle">Document fingerprint (SHA-256): <span class="doc-hash"><?= e($doc['content_hash']) ?></span></span></span></label>
        <button class="btn btn-lime" type="submit"><?= icon('pen-line', 'sm') ?> Sign document</button>
      </form>

      <details class="doc-decline">
        <summary>Decline to sign</summary>
        <form method="post" action="<?= e(url('/sign/' . $token . '/decline')) ?>">
          <?= csrf_field() ?>
          <div class="field"><label for="dec-name">Your name (optional)</label><input id="dec-name" name="name" maxlength="120"></div>
          <div class="field"><label for="dec-reason">Reason (optional)</label><textarea id="dec-reason" name="reason" maxlength="1000" rows="3" placeholder="Let the sender know why"></textarea></div>
          <button class="btn" type="submit"><?= icon('x', 'sm') ?> Decline document</button>
        </form>
      </details>
    </div>
  </section>
  <?php endif; ?>

  <p class="doc-powered xs subtle center"><?= e($brandName) ?><?= !empty($org['email']) ? ' · ' . e($org['email']) : '' ?><?= !empty($org['phone']) ? ' · ' . e($org['phone']) : '' ?></p>
</main>
<script src="<?= asset('vendor/lucide.min.js') ?>"></script>
<script>if (window.lucide) window.lucide.createIcons();</script>
<script src="<?= asset('js/documents.js') ?>"></script>
</body>
</html>
