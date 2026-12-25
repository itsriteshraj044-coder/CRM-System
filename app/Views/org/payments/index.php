<?php
/**
 * Online Payments settings. Secrets are never rendered: only whether one is saved.
 * @var array $gateways gateway => [label, row, key_id, saved, mode, configured, webhook_url] @var array $recent
 */
$attemptColors = ['created' => '#8f948c', 'paid' => '#1f9d6b', 'failed' => '#e2483d', 'expired' => '#d98a0b'];
$modeBadge = fn (?string $mode): string => $mode === 'test' ? badge('Test mode', '#d98a0b') : ($mode === 'live' ? badge('Live', '#1f9d6b') : '');
$status = function (array $g): string {
    if (!$g['row']) {
        return '<span class="flex gap-sm small"><span class="status-dot off"></span> Not configured</span>';
    }
    if (!$g['row']['is_active']) {
        return '<span class="flex gap-sm small"><span class="status-dot warn"></span> Saved, inactive</span>';
    }
    return $g['configured']
        ? '<span class="flex gap-sm small"><span class="status-dot ok"></span> Accepting payments</span>'
        : '<span class="flex gap-sm small"><span class="status-dot warn"></span> Incomplete</span>';
};
$savedHint = fn (bool $saved): string => $saved ? 'Saved. Leave blank to keep it.' : 'Not saved yet.';
?>
<div class="page-head">
  <div><h1>Payment gateways</h1><p>Let clients pay invoices online. A “Pay now” button appears on the shared link of every unpaid invoice once a gateway is active.</p></div>
</div>

<div class="grid grid-2">
<?php foreach ($gateways as $gw => $g): $r = $g['row']; $logo = $gw === 'razorpay' ? '#0c2451' : '#635bff'; ?>
  <div class="card"><div class="card-body integration-card">
    <div class="integration-logo" style="background:<?= $logo ?>"><?= icon($gw === 'razorpay' ? 'indian-rupee' : 'credit-card') ?></div>
    <div style="flex:1;min-width:0">
      <div class="flex between flex-wrap"><h3><?= e($g['label']) ?> <?= $modeBadge($g['mode']) ?></h3><?= $status($g) ?></div>
      <?php if ($gw === 'razorpay'): ?>
        <p class="small muted">Razorpay Dashboard → Account &amp; Settings → API Keys. Clients pay with UPI, cards, netbanking and wallets through Razorpay Checkout.</p>
      <?php else: ?>
        <p class="small muted">Stripe Dashboard → Developers → API keys. Clients are sent to a Stripe-hosted Checkout page; no publishable key is needed.</p>
      <?php endif; ?>

      <form method="post" action="<?= e(url('/payment-gateways/' . $gw)) ?>" autocomplete="off"><?= csrf_field() ?>
        <div class="form-grid">
          <?php if ($gw === 'razorpay'): ?>
            <div class="field"><label class="small" for="rzp-key">Key ID</label><input id="rzp-key" name="key_id" value="<?= e(old('key_id', $g['key_id'])) ?>" placeholder="rzp_live_…" spellcheck="false"><?= error_for('key_id') ?></div>
            <div class="field"><label class="small" for="rzp-secret">Key secret</label><input id="rzp-secret" type="password" name="key_secret" autocomplete="new-password" spellcheck="false"><div class="field-help"><?= $savedHint($g['saved']['key_secret']) ?></div><?= error_for('key_secret') ?></div>
          <?php else: ?>
            <div class="field"><label class="small" for="st-key">Secret key</label><input id="st-key" type="password" name="secret_key" placeholder="sk_live_…" autocomplete="new-password" spellcheck="false"><div class="field-help"><?= $savedHint($g['saved']['secret_key']) ?></div><?= error_for('secret_key') ?></div>
          <?php endif; ?>
          <div class="field"><label class="small" for="<?= $gw ?>-whsec">Webhook secret</label><input id="<?= $gw ?>-whsec" type="password" name="webhook_secret" placeholder="<?= $gw === 'stripe' ? 'whsec_…' : '' ?>" autocomplete="new-password" spellcheck="false"><div class="field-help"><?= $savedHint($g['saved']['webhook_secret']) ?></div><?= error_for('webhook_secret') ?></div>
        </div>
        <div class="flex between">
          <label class="switch"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" <?= checked(!$r || $r['is_active']) ?>><span class="track"></span> Active</label>
          <div class="flex">
            <?php if ($r): ?><button class="btn btn-sm" type="submit" formaction="<?= e(url('/payment-gateways/' . $gw . '/test')) ?>">Test connection</button><?php endif; ?>
            <button class="btn btn-primary btn-sm" type="submit">Save</button>
          </div>
        </div>
      </form>

      <?php if ($g['webhook_url']): ?>
        <div class="field mt-1">
          <label class="small" for="<?= $gw ?>-wh">Webhook URL</label>
          <div class="copy-field"><input id="<?= $gw ?>-wh" readonly value="<?= e($g['webhook_url']) ?>"><button class="btn" data-copy="<?= $gw ?>-wh" type="button" aria-label="Copy webhook URL"><?= icon('copy', 'sm') ?></button></div>
          <div class="field-help">
            <?php if ($gw === 'razorpay'): ?>
              Razorpay → Settings → Webhooks → Add: paste this URL, choose a secret (enter the same one above) and enable <code>payment.captured</code>, <code>order.paid</code> and <code>payment.failed</code>.
            <?php else: ?>
              Stripe → Developers → Webhooks → Add endpoint: paste this URL, select <code>checkout.session.completed</code>, <code>checkout.session.async_payment_succeeded</code> and <code>checkout.session.expired</code>, then copy the signing secret (whsec_…) above.
            <?php endif; ?>
            <?= !$g['saved']['webhook_secret'] ? ' <strong>Webhooks are rejected until the webhook secret is saved.</strong>' : '' ?>
            <?= $r['last_webhook_at'] ? ' Last webhook received ' . e(time_ago($r['last_webhook_at'])) . '.' : '' ?>
          </div>
        </div>
        <form method="post" action="<?= e(url('/payment-gateways/' . $gw . '/disconnect')) ?>" class="mt-1" data-confirm="Remove the <?= e($g['label']) ?> credentials? Clients will no longer be able to pay with <?= e($g['label']) ?>."><?= csrf_field() ?><button class="link-btn small text-danger">Disconnect</button></form>
      <?php else: ?>
        <p class="xs subtle mt-1">The webhook URL to paste into the <?= e($g['label']) ?> dashboard appears here after you save.</p>
      <?php endif; ?>
    </div>
  </div></div>
<?php endforeach; ?>
</div>

<div class="card mt-2">
  <div class="card-head"><h3>Recent online payments</h3></div>
  <?php if (!$recent): ?>
    <div class="card-body"><p class="muted small">No online payments have been started yet.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Invoice</th><th>Gateway</th><th>Amount</th><th>Status</th><th>Reference</th><th>Started</th></tr></thead>
    <tbody>
    <?php foreach ($recent as $a): ?>
      <tr>
        <td><a href="<?= e(url('/invoices/' . $a['document_id'])) ?>"><?= e($a['number']) ?></a></td>
        <td><?= e(\App\Services\OnlinePayments::GATEWAYS[$a['gateway']] ?? $a['gateway']) ?></td>
        <td><?= e(money($a['amount'], $a['currency'])) ?></td>
        <td><?= badge(ucfirst($a['status']), $attemptColors[$a['status']] ?? '#8f948c') ?></td>
        <td class="xs"><code><?= e($a['gateway_payment_id'] ?? '—') ?></code></td>
        <td class="small muted"><?= e(time_ago($a['created_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
