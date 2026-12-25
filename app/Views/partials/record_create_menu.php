<?php
/**
 * "Create" menu on a record page: start a quote, invoice, project, ticket or document already linked to the record.
 * @var array $link query parameters identifying the record, e.g. ['deal_id' => 5] or ['customer_id' => 9]
 */
use App\Core\Modules;

$items = [];
$add = function (string $module, string $perm, string $url, string $icon, string $label) use (&$items, $link) {
    if (Modules::enabled($module) && can($perm)) {
        $items[] = [url($url, $link), $icon, $label];
    }
};
$add('sales_docs', 'quotes.create', '/quotes/create', 'file-text', 'New quotation');
$add('sales_docs', 'invoices.create', '/invoices/create', 'receipt', 'New invoice');
$add('projects', 'projects.create', '/projects/create', 'folder-kanban', 'New project');
$add('documents', 'documents.create', '/documents/create', 'file-signature', 'New document / contract');
if (!isset($link['deal_id'])) {
    $add('helpdesk', 'tickets.create', '/tickets/create', 'life-buoy', 'New support ticket');
}
if (!$items) {
    return;
}
?>
<div class="dropdown">
  <button class="btn btn-lime" data-dropdown><?= icon('plus', 'sm') ?> Create</button>
  <div class="dropdown-menu">
    <?php foreach ($items as [$href, $ic, $label]): ?><a href="<?= e($href) ?>"><?= icon($ic, 'sm') ?> <?= e($label) ?></a><?php endforeach; ?>
  </div>
</div>
