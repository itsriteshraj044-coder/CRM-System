<?php
/**
 * Online Payments: "Pay now" card on an invoice's public share page.
 * Rendered by public/sales_doc only when OnlinePayments::available() returned at least one gateway.
 * @var array $doc @var array $gateways gateway => label @var array $org
 */
use App\Services\SalesDocs;

$balance = SalesDocs::balance($doc);
$amount = money($balance, $doc['currency']);
$base = url('/q/' . $doc['public_token'] . '/pay');
$primary = $org['primary_color'] ?: '#4f46e5';
?>
<section class="card sd-respond sd-pay" id="pay-now">
  <div class="card-body">
    <h2>Pay this invoice online</h2>
    <p class="muted small">Amount due<?= (float) $doc['amount_paid'] > 0 ? ' (after ' . e(money($doc['amount_paid'], $doc['currency'])) . ' already paid)' : '' ?>: <strong><?= e($amount) ?></strong><?= $doc['due_date'] ? ' · due ' . e(SalesDocs::date($doc['due_date'])) : '' ?>. Payments are processed securely by the payment provider; we never see your card details.</p>
    <div class="flex flex-wrap mt-1">
      <?php if (isset($gateways['razorpay'])): ?>
        <button type="button" class="btn btn-lime" id="rzp-pay" data-order-url="<?= e($base . '/razorpay') ?>" data-color="<?= e($primary) ?>"><?= icon('credit-card', 'sm') ?> Pay <?= e($amount) ?> now<?= count($gateways) > 1 ? ' with Razorpay' : '' ?></button>
      <?php endif; ?>
      <?php if (isset($gateways['stripe'])): ?>
        <form method="post" action="<?= e($base . '/stripe') ?>" data-no-lock><?= csrf_field() ?>
          <button type="submit" class="btn <?= isset($gateways['razorpay']) ? '' : 'btn-lime' ?>"><?= icon('credit-card', 'sm') ?> Pay <?= e($amount) ?> now<?= count($gateways) > 1 ? ' with card (Stripe)' : '' ?></button>
        </form>
      <?php endif; ?>
    </div>
    <p class="xs subtle mt-1" id="pay-status" role="status" aria-live="polite"></p>
  </div>
</section>
<?php if (isset($gateways['razorpay'])): ?>
<form method="post" action="<?= e($base . '/razorpay/verify') ?>" id="rzp-verify" hidden>
  <?= csrf_field() ?>
  <input type="hidden" name="razorpay_order_id"><input type="hidden" name="razorpay_payment_id"><input type="hidden" name="razorpay_signature">
</form>
<script src="https://checkout.razorpay.com/v1/checkout.js" defer></script>
<script>
(function () {
  var btn = document.getElementById('rzp-pay');
  var form = document.getElementById('rzp-verify');
  var status = document.getElementById('pay-status');
  if (!btn || !form) return;
  var say = function (msg) { status.textContent = msg || ''; };
  btn.addEventListener('click', function () {
    if (typeof window.Razorpay !== 'function') { say('The payment window could not be loaded. Please check your connection and try again.'); return; }
    btn.disabled = true;
    say('Preparing secure payment…');
    var fd = new FormData();
    fd.append('_token', form.querySelector('input[name="_token"]').value);
    fetch(btn.dataset.orderUrl, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
      .then(function (res) {
        var d = res.d || {};
        if (!res.ok || !d.ok) { throw new Error(d.message || 'The payment could not be started.'); }
        var rzp = new window.Razorpay({
          key: d.key_id, order_id: d.order_id, amount: d.amount, currency: d.currency,
          name: d.name, description: d.description, prefill: d.prefill || {}, theme: { color: btn.dataset.color },
          handler: function (resp) {
            say('Confirming your payment…');
            form.elements.razorpay_order_id.value = resp.razorpay_order_id || '';
            form.elements.razorpay_payment_id.value = resp.razorpay_payment_id || '';
            form.elements.razorpay_signature.value = resp.razorpay_signature || '';
            form.submit();
          },
          modal: { ondismiss: function () { btn.disabled = false; say(''); } }
        });
        rzp.on('payment.failed', function (resp) {
          btn.disabled = false;
          say((resp && resp.error && resp.error.description) ? 'Payment failed: ' + resp.error.description : 'The payment failed. Please try again.');
        });
        rzp.open();
        say('');
      })
      .catch(function (err) { btn.disabled = false; say(err && err.message ? err.message : 'The payment could not be started.'); });
  });
})();
</script>
<?php endif; ?>
