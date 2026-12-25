<?php
/**
 * Quotes & Invoices (feature module "sales_docs"). Required from routes/web.php inside the authenticated
 * organization group; permissions (quotes.* / invoices.*) are checked in the controllers.
 *
 * @var App\Core\Router $router
 */

$router->group(['middleware' => ['module:sales_docs']], function ($router) {
    foreach (['quotes' => App\Controllers\Org\QuoteController::class, 'invoices' => App\Controllers\Org\InvoiceController::class] as $seg => $class) {
        $router->get("/$seg", [$class, 'index']);
        $router->get("/$seg/create", [$class, 'create']);
        $router->post("/$seg", [$class, 'store']);
        $router->get("/$seg/{id}", [$class, 'show']);
        $router->get("/$seg/{id}/edit", [$class, 'edit']);
        $router->get("/$seg/{id}/pdf", [$class, 'pdf']);
        $router->post("/$seg/{id}", [$class, 'update']);
        $router->post("/$seg/{id}/delete", [$class, 'destroy']);
        $router->post("/$seg/{id}/status", [$class, 'status']);
        $router->post("/$seg/{id}/send", [$class, 'send']);
    }
    $router->post('/sales-docs/settings', [App\Controllers\Org\SalesDocSettingsController::class, 'save']);
    $router->post('/quotes/{id}/convert', [App\Controllers\Org\QuoteController::class, 'convert']);
    $router->post('/invoices/{id}/payments', [App\Controllers\Org\InvoiceController::class, 'recordPayment']);
    $router->post('/invoices/{id}/payments/{paymentId}/delete', [App\Controllers\Org\InvoiceController::class, 'deletePayment']);
});
