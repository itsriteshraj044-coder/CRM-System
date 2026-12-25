<?php
/**
 * Client share links of quotations / invoices. Required from routes/web.php inside the "web" (CSRF) group,
 * without login. The token is 48 random hex characters (length re-checked in the controller); requests are rate limited per IP and link.
 *
 * @var App\Core\Router $router
 */

$router->group(['middleware' => ['throttle:60,60']], function ($router) {
    $router->get('/q/{token:[A-Za-z0-9_-]+}', [App\Controllers\PublicSalesDocController::class, 'show']);
    $router->get('/q/{token:[A-Za-z0-9_-]+}/pdf', [App\Controllers\PublicSalesDocController::class, 'pdf']);
});
$router->group(['middleware' => ['throttle:10,60']], function ($router) {
    $router->post('/q/{token:[A-Za-z0-9_-]+}/respond', [App\Controllers\PublicSalesDocController::class, 'respond']);
});
