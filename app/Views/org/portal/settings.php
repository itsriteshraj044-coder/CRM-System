<?php
use App\Services\Portal;

/** @var array $settings @var array $available section => module available @var string $portalUrl */
$hints = [
    'invoices' => 'Sent, partly paid and paid invoices with the balance due',
    'quotes' => 'Sent, accepted and declined quotations',
    'tickets' => 'Their support tickets, with the public conversation (internal notes are never shown)',
    'documents' => 'Documents sent to them for e-signature',
];
$moduleNames = ['invoices' => 'Quotes & Invoices', 'quotes' => 'Quotes & Invoices', 'tickets' => 'Helpdesk', 'documents' => 'Documents & E-Sign'];
?>
<div class="page-head">
  <div>
    <h1>Customer Portal</h1>
    <p class="muted">Your clients sign in with a one-time link sent to their email address and see their own invoices, quotations, tickets and documents.</p>
  </div>
</div>

<div class="grid grid-sidebar">
  <form method="post" action="<?= e(url('/portal-settings')) ?>" class="card">
    <?= csrf_field() ?>
    <div class="card-head"><h2>Portal settings</h2></div>
    <div class="card-body">
      <div class="field">
        <label class="check"><input type="checkbox" name="enabled" value="1" <?= checked($settings['enabled']) ?>> <strong>Enable the client portal</strong></label>
        <div class="field-help">When switched off, the portal address shows "page not found".</div>
      </div>
      <div class="field">
        <label for="p-headline">Welcome headline</label>
        <input id="p-headline" name="headline" maxlength="150" value="<?= e(old('headline', $settings['headline'])) ?>">
        <?= error_for('headline') ?>
      </div>
      <div class="field">
        <label for="p-welcome">Welcome text</label>
        <textarea id="p-welcome" name="welcome" rows="3" maxlength="1000"><?= e(old('welcome', $settings['welcome'])) ?></textarea>
        <?= error_for('welcome') ?>
      </div>
      <div class="field">
        <label>Sections to show</label>
        <?php foreach (Portal::SECTIONS as $key => $label): ?>
          <label class="check"><input type="checkbox" name="sections[]" value="<?= e($key) ?>" <?= checked(in_array($key, $settings['sections'], true)) ?>>
            <span><?= e($label) ?> <span class="xs subtle">— <?= e($hints[$key]) ?><?= !$available[$key] ? ' (needs the ' . e($moduleNames[$key]) . ' module)' : '' ?></span></span></label>
        <?php endforeach; ?>
      </div>
      <div class="field">
        <label class="check"><input type="checkbox" name="allow_new_tickets" value="1" <?= checked($settings['allow_new_tickets']) ?>> Allow clients to open new support tickets</label>
      </div>
    </div>
    <div class="card-foot form-actions"><button class="btn btn-primary" type="submit"><?= icon('save', 'sm') ?> Save settings</button></div>
  </form>

  <div class="stack">
    <div class="card">
      <div class="card-head"><h2>Portal address</h2></div>
      <div class="card-body">
        <div class="copy-field"><input id="portal-url" readonly value="<?= e($portalUrl) ?>"><button class="btn" data-copy="portal-url" type="button" aria-label="Copy portal address"><?= icon('copy', 'sm') ?></button></div>
        <p class="small muted mt-1">Share this link with your clients or add it to your website and invoice emails.</p>
        <?php if ($settings['enabled']): ?><a class="btn btn-sm mt-1" href="<?= e($portalUrl) ?>" target="_blank" rel="noopener"><?= icon('external-link', 'sm') ?> Open portal</a><?php endif; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-head"><h2>Who can sign in?</h2></div>
      <div class="card-body small muted">
        <p>Anyone whose email address is on a customer or contact record. They receive a sign-in link valid for 30 minutes that works once; sessions end after 12 hours.</p>
        <p class="mt-1">Clients only see records linked to their customer / contact. Draft and void documents and internal ticket notes are never shown.</p>
      </div>
    </div>
  </div>
</div>
