<?php
declare(strict_types=1);

/**
 * "Pay now" on a shared invoice (Online Payments). Required by routes/web.php inside the "web" (CSRF) group, without
 * login; the controller re-checks the share token, the module and the gateway configuration.
 *
 * @var App\Core\Router $router
 */
$router->group(['middleware' => ['throttle:20,60']], function ($router) {
    $c = App\Controllers\PublicPaymentController::class;
    $router->post('/q/{token:[A-Za-z0-9_-]+}/pay/razorpay', [$c, 'razorpayOrder']);
    $router->post('/q/{token:[A-Za-z0-9_-]+}/pay/razorpay/verify', [$c, 'razorpayVerify']);
    $router->post('/q/{token:[A-Za-z0-9_-]+}/pay/stripe', [$c, 'stripeCheckout']);
    $router->get('/q/{token:[A-Za-z0-9_-]+}/pay/stripe/return', [$c, 'stripeReturn']);
});
