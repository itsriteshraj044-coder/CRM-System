<?php
$alert = \App\Core\Session::getFlash('_alert');
if ($alert):
    $type = in_array($alert['type'], ['success', 'error', 'warning', 'info'], true) ? $alert['type'] : 'info';
    $ic = ['success' => 'check-circle-2', 'error' => 'alert-circle', 'warning' => 'alert-triangle', 'info' => 'info'][$type];
?>
<div class="alert alert-<?= $type ?>" <?= $type === 'success' ? 'data-autohide' : '' ?> role="alert"><?= icon($ic) ?><div><?= e($alert['message']) ?></div></div>
<?php endif; ?>
