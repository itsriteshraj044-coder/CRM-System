<?php
declare(strict_types=1);

/**
 * Online Payments settings (feature "online_payments", permission payments.manage checked in the controller).
 * Required by routes/web.php inside the authenticated organization group.
 *
 * @var App\Core\Router $router
 */
$router->group(['middleware' => ['module:online_payments']], function ($router) {
    $c = App\Controllers\Org\PaymentGatewayController::class;
    $router->get('/payment-gateways', [$c, 'index']);
    $router->post('/payment-gateways/{gateway:(razorpay|stripe)}', [$c, 'save']);
    $router->post('/payment-gateways/{gateway:(razorpay|stripe)}/test', [$c, 'test']);
    $router->post('/payment-gateways/{gateway:(razorpay|stripe)}/disconnect', [$c, 'disconnect']);
});
