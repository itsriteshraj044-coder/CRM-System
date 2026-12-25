<?php
/**
 * The printable document itself (rendered, already-escaped body) plus, once signed, the signature and its
 * certificate. Shared by the CRM show page and the public signing page.
 * @var array $doc @var string $html (output of DocMarkdown::render) @var array $org @var ?string $signatureUrl
 */
use App\Services\Documents;

$signed = $doc['status'] === 'signed';
?>
<article class="doc-paper" aria-label="<?= e($doc['title']) ?>">
  <header class="doc-paper-head">
    <div class="doc-brand">
      <?php if (!empty($org['logo_path'])): ?>
        <img src="<?= e(url('media/' . $org['logo_path'])) ?>" alt="<?= e($org['name']) ?>">
      <?php else: ?>
        <span class="doc-mark"><?= e(initials($org['name'])) ?></span>
      <?php endif; ?>
      <div class="doc-org"><?= e($org['name']) ?></div>
    </div>
    <div class="doc-ref">
      <div class="mono"><?= e($doc['number']) ?></div>
      <div class="mt-1"><?= Documents::badge($doc) ?></div>
    </div>
  </header>

  <div class="doc-body"><?= $html /* escaped by DocMarkdown::render */ ?></div>

  <?php if ($signed): ?>
  <section class="doc-signed" aria-label="Signature">
    <div>
      <div class="doc-sig-box">
        <?php if (!empty($signatureUrl)): ?>
          <img src="<?= e($signatureUrl) ?>" alt="Signature of <?= e($doc['signature_name_typed']) ?>">
        <?php else: ?>
          <span class="doc-sig-typed"><?= e($doc['signature_name_typed']) ?></span>
        <?php endif; ?>
      </div>
      <div class="doc-sig-label">Signed by <?= e($doc['signature_name_typed']) ?></div>
    </div>
    <div class="doc-cert">
      <h4><?= icon('shield-check', 'sm') ?> Signature certificate</h4>
      <dl>
        <dt>Document</dt><dd><?= e($doc['number']) ?> · <?= e($doc['title']) ?></dd>
        <dt>Signer</dt><dd><?= e($doc['signature_name_typed']) ?><?= !empty($doc['signer_email']) ? ' &lt;' . e($doc['signer_email']) . '&gt;' : '' ?></dd>
        <dt>Signed at</dt><dd><?= e(Documents::utc($doc['signed_at'])) ?></dd>
        <dt>Method</dt><dd><?= ($doc['signature_method'] ?? '') === 'type' ? 'Typed signature' : 'Drawn signature' ?> · agreed to sign electronically</dd>
        <dt>IP address</dt><dd><?= e($doc['signer_ip'] ?: '—') ?></dd>
        <?php if (!empty($doc['sent_at'])): ?><dt>Sent at</dt><dd><?= e(Documents::utc($doc['sent_at'])) ?></dd><?php endif; ?>
        <dt>SHA-256</dt><dd class="doc-hash"><?= e($doc['content_hash']) ?></dd>
      </dl>
    </div>
  </section>
  <?php endif; ?>
</article>
