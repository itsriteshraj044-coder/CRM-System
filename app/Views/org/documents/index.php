<?php
/** Documents list with status tabs; empty state offers templates and one-click starters. */
use App\Services\Documents;

$current = $request->str('status');
if (!isset($tabs[$current])) {
    $current = '';
}
$starterBlurb = [
    'service_agreement' => 'Scope, fees, term and confidentiality for a client engagement.',
    'booking_confirmation' => 'Confirm a booking with amount, date and cancellation terms.',
    'nda' => 'A mutual non-disclosure agreement before sharing details.',
];
?>
<link rel="stylesheet" href="<?= asset('css/documents.css') ?>">
<div class="page-head">
  <div><h1>Documents</h1><p>Contracts, agreements and confirmations your clients sign online.</p></div>
  <div class="page-actions">
    <?php if (can('documents.edit')): ?><a class="btn" href="<?= e(url('/documents/templates')) ?>"><?= icon('layout-template', 'sm') ?> Templates</a><?php endif; ?>
    <?php if (can('documents.create')): ?><a class="btn btn-primary" href="<?= e(url('/documents/create')) ?>"><?= icon('plus', 'sm') ?> New document</a><?php endif; ?>
  </div>
</div>

<?php if ($isEmpty): ?>
<div class="card"><div class="empty">
  <?= icon('file-signature') ?>
  <h3>Send your first document for signature</h3>
  <p>Start from one of these templates, or write your own. Placeholders like {{client_name}} are filled in when you send.</p>
  <?php if (can('documents.create')): ?>
  <div class="doc-starters">
    <?php foreach ($templates as $t): ?>
      <div class="doc-starter">
        <h4><?= e($t['name']) ?></h4>
        <p><?= e($t['category'] ?: 'Your template') ?></p>
        <a class="btn btn-sm btn-primary" href="<?= e(url('/documents/create', ['template_id' => $t['id']])) ?>"><?= icon('plus', 'sm') ?> Use template</a>
      </div>
    <?php endforeach; ?>
    <?php foreach (Documents::STARTERS as $key => [$sName, $sCat]): ?>
      <div class="doc-starter">
        <h4><?= e($sName) ?></h4>
        <p><?= e($starterBlurb[$key] ?? $sCat) ?></p>
        <a class="btn btn-sm" href="<?= e(url('/documents/create', ['starter' => $key])) ?>"><?= icon('file-plus', 'sm') ?> Create from starter</a>
      </div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</div></div>
<?php else: ?>

<nav class="tabs" aria-label="Filter by status">
  <?php foreach ($tabs as $k => $tLabel): ?>
    <a href="<?= e(qs(['status' => $k, 'page' => null])) ?>" class="<?= $current === (string) $k ? 'active' : '' ?>"><?= e($tLabel) ?><span class="doc-count"><?= number_format($counts[$k] ?? 0) ?></span></a>
  <?php endforeach; ?>
</nav>

<div class="card">
  <form method="get" class="filters">
    <?php if ($current !== ''): ?><input type="hidden" name="status" value="<?= e($current) ?>"><?php endif; ?>
    <input type="search" name="q" value="<?= e($request->str('q')) ?>" placeholder="Search number, title, signer, client, deal…" class="grow" aria-label="Search">
    <?php if (\App\Core\Auth::scope() !== 'own'): ?>
      <select name="owner_id" data-autosubmit aria-label="Owner"><option value="">All owners</option><?php foreach ($owners as $id => $name): ?><option value="<?= (int) $id ?>" <?= selected($id, $request->str('owner_id')) ?>><?= e($name) ?></option><?php endforeach; ?></select>
    <?php endif; ?>
    <select name="sort" data-autosubmit aria-label="Sort"><?php foreach (['created' => 'Created', 'number' => 'Number', 'title' => 'Title', 'sent' => 'Sent', 'signed' => 'Signed'] as $k => $l): ?><option value="<?= $k ?>" <?= selected($k, $request->str('sort', 'created')) ?>>Sort: <?= e($l) ?></option><?php endforeach; ?></select>
    <button class="btn btn-sm" type="submit">Apply</button>
  </form>
  <?php if (!$p['data']): ?>
    <div class="empty"><?= icon('file-search') ?><h3>No documents found</h3><p>Try another search or status.</p></div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Number</th><th>Title</th><th>Client / signer</th><th>Sent</th><th>Signed</th><th>Owner</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($p['data'] as $d):
        $client = $d['customer_name'] ?: ($d['company_name'] ?: ($d['contact_name'] ?: ''));
        $signer = trim((string) $d['signer_name']) !== '' ? $d['signer_name'] : (string) $d['signer_email'];
    ?>
      <tr>
        <td><a href="<?= e(url('/documents/' . $d['id'])) ?>" class="mono"><?= e($d['number']) ?></a></td>
        <td><div class="cell-main"><div><a href="<?= e(url('/documents/' . $d['id'])) ?>"><?= e($d['title']) ?></a><?php if ($d['deal_title']): ?><div class="sub">Deal: <?= e($d['deal_title']) ?></div><?php endif; ?></div></div></td>
        <td><?= $client !== '' ? e($client) : '<span class="subtle">—</span>' ?><?php if ($signer !== '' && $signer !== $client): ?><div class="sub xs subtle"><?= e($signer) ?></div><?php endif; ?></td>
        <td class="nowrap"><?= $d['sent_at'] ? e(fmt_date($d['sent_at'])) : '—' ?></td>
        <td class="nowrap"><?= $d['signed_at'] ? e(fmt_date($d['signed_at'])) : '—' ?></td>
        <td><?= e($d['owner_name'] ?? 'Unassigned') ?></td>
        <td><?= Documents::badge($d) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?= \App\Core\View::partial('partials/pagination', ['p' => $p]) ?>
</div>
<?php endif; ?>
