<?php
/**
 * @var array $org @var array $portal @var string $slug @var array $identity @var string[] $sections
 * @var array $invoices @var array $quotes @var array $tickets @var array $documents @var bool $canCreateTicket
 */
use App\Services\Helpdesk;
use App\Services\SalesDocs;

$base = '/portal/' . $slug;
$outstanding = [];
foreach ($invoices as $inv) {
    $bal = SalesDocs::balance($inv);
    if ($bal > 0 && $inv['status'] !== 'paid') {
        $outstanding[$inv['currency']] = ($outstanding[$inv['currency']] ?? 0) + $bal;
    }
}
$openTickets = count(array_filter($tickets, fn ($t) => in_array($t['status'], Helpdesk::OPEN_STATUSES, true)));
$docLabel = fn (string $s): string => ucwords(str_replace('_', ' ', $s));
?>
<section class="portal-hero">
  <h1><?= e($identity['name'] !== '' ? 'Hello, ' . $identity['name'] : $portal['headline']) ?></h1>
  <p><?= e($portal['welcome']) ?></p>
</section>

<?php if (!$sections): ?>
  <div class="card"><div class="empty"><?= icon('inbox') ?><h3>Nothing to show yet</h3><p>There is no information available in the portal at the moment.</p></div></div>
<?php else: ?>
<div class="portal-summary">
  <?php if (in_array('invoices', $sections, true)): ?>
    <?php if ($outstanding): foreach ($outstanding as $cur => $amt): ?>
      <span class="pill"><?= icon('receipt', 'sm') ?> Balance due: <strong><?= e(money($amt, $cur)) ?></strong></span>
    <?php endforeach; else: ?>
      <span class="pill"><?= icon('check-circle-2', 'sm') ?> No balance due</span>
    <?php endif; ?>
  <?php endif; ?>
  <?php if (in_array('tickets', $sections, true)): ?><span class="pill"><?= icon('life-buoy', 'sm') ?> <?= (int) $openTickets ?> open ticket<?= $openTickets === 1 ? '' : 's' ?></span><?php endif; ?>
</div>

<div class="portal-grid">
  <?php if (in_array('invoices', $sections, true)): ?>
  <section class="card" id="invoices">
    <div class="card-head"><h2><?= icon('receipt') ?> Invoices</h2></div>
    <div class="card-body">
      <?php if (!$invoices): ?><p class="portal-empty">You have no invoices yet.</p><?php else: ?>
      <div class="table-wrap"><table class="portal-table">
        <thead><tr><th>Invoice</th><th class="hide-sm">Due</th><th>Status</th><th class="num">Total</th><th class="num">Balance due</th></tr></thead>
        <tbody>
        <?php foreach ($invoices as $d): ?>
          <tr>
            <td><a href="<?= e(SalesDocs::shareUrl($d)) ?>" target="_blank" rel="noopener"><?= e($d['number']) ?></a><div class="xs subtle"><?= e(SalesDocs::date($d['issue_date'])) ?></div></td>
            <td class="hide-sm"><?= e(SalesDocs::date($d['due_date'])) ?></td>
            <td><?= SalesDocs::badge($d) ?></td>
            <td class="num"><?= e(money($d['total'], $d['currency'])) ?></td>
            <td class="num"><strong><?= e(money(SalesDocs::balance($d), $d['currency'])) ?></strong></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if (in_array('quotes', $sections, true)): ?>
  <section class="card" id="quotes">
    <div class="card-head"><h2><?= icon('file-text') ?> Quotations</h2></div>
    <div class="card-body">
      <?php if (!$quotes): ?><p class="portal-empty">You have no quotations yet.</p><?php else: ?>
      <div class="table-wrap"><table class="portal-table">
        <thead><tr><th>Quotation</th><th class="hide-sm">Valid until</th><th>Status</th><th class="num">Total</th></tr></thead>
        <tbody>
        <?php foreach ($quotes as $d): ?>
          <tr>
            <td><a href="<?= e(SalesDocs::shareUrl($d)) ?>" target="_blank" rel="noopener"><?= e($d['number']) ?></a><div class="xs subtle"><?= e(SalesDocs::date($d['issue_date'])) ?></div></td>
            <td class="hide-sm"><?= e(SalesDocs::date($d['valid_until'])) ?></td>
            <td><?= SalesDocs::badge($d) ?></td>
            <td class="num"><?= e(money($d['total'], $d['currency'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if (in_array('tickets', $sections, true)): ?>
  <section class="card" id="tickets">
    <div class="card-head"><h2><?= icon('life-buoy') ?> Support tickets</h2></div>
    <div class="card-body">
      <?php if (!$tickets): ?><p class="portal-empty">You have no support tickets.</p><?php else: ?>
      <div class="table-wrap"><table class="portal-table">
        <thead><tr><th>Ticket</th><th>Status</th><th class="num hide-sm">Updated</th></tr></thead>
        <tbody>
        <?php foreach ($tickets as $t): [$stLabel, $stColor] = Helpdesk::STATUSES[$t['status']] ?? [ucfirst($t['status']), '#8f948c']; ?>
          <tr>
            <td><a href="<?= e(url($base . '/tickets/' . $t['id'])) ?>"><?= e($t['subject']) ?></a><div class="xs subtle"><?= e($t['number']) ?></div></td>
            <td><?= badge($stLabel, $stColor) ?></td>
            <td class="num hide-sm small muted"><?= e(time_ago($t['updated_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>

      <?php if ($canCreateTicket): ?>
      <details id="new-ticket" class="mt-2"<?= !$tickets ? ' open' : '' ?>>
        <summary class="btn btn-sm" style="width:max-content"><?= icon('plus', 'sm') ?> New ticket</summary>
        <form method="post" action="<?= e(url($base . '/tickets')) ?>" class="mt-2">
          <?= csrf_field() ?>
          <div class="field"><label for="nt-subject">Subject <span class="req">*</span></label><input id="nt-subject" name="subject" maxlength="190" required></div>
          <div class="field"><label for="nt-desc">How can we help? <span class="req">*</span></label><textarea id="nt-desc" name="description" rows="5" maxlength="20000" required></textarea></div>
          <button class="btn btn-primary" type="submit"><?= icon('send', 'sm') ?> Submit ticket</button>
        </form>
      </details>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>

  <?php if (in_array('documents', $sections, true)): ?>
  <section class="card" id="documents">
    <div class="card-head"><h2><?= icon('pen-tool') ?> Documents</h2></div>
    <div class="card-body">
      <?php if (!$documents): ?><p class="portal-empty">You have no documents to review.</p><?php else: ?>
      <div class="table-wrap"><table class="portal-table">
        <thead><tr><th>Document</th><th>Status</th><th class="num"></th></tr></thead>
        <tbody>
        <?php foreach ($documents as $doc): $st = (string) ($doc['signer_status'] ?? $doc['status'] ?? ''); ?>
          <tr>
            <td><?= e($doc['title']) ?><?php if (!empty($doc['doc_date'])): ?><div class="xs subtle"><?= e(fmt_date((string) $doc['doc_date'])) ?></div><?php endif; ?></td>
            <td><?= $st !== '' ? badge($docLabel($st), in_array($st, ['signed', 'completed'], true) ? '#1f9d6b' : '#2f80d1') : '' ?></td>
            <td class="num"><a class="btn btn-sm" href="<?= e(url('/sign/' . rawurlencode((string) $doc['token']))) ?>" target="_blank" rel="noopener"><?= in_array($st, ['signed', 'completed'], true) ? 'View' : 'Review &amp; sign' ?></a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php endif; ?>
    </div>
  </section>
  <?php endif; ?>
</div>
<?php endif; ?>
