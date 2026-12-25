<?php
/**
 * Client signing links of documents (/sign/{token}). Required from routes/web.php inside the "web" (CSRF) group,
 * without login. The token is 48 random hex characters (length re-checked in the controller); requests are rate
 * limited per IP and link.
 *
 * @var App\Core\Router $router
 */

$router->group(['middleware' => ['throttle:60,60']], function ($router) {
    $router->get('/sign/{token:[A-Za-z0-9_-]+}', [App\Controllers\PublicDocumentController::class, 'show']);
    $router->get('/sign/{token:[A-Za-z0-9_-]+}/signature', [App\Controllers\PublicDocumentController::class, 'signature']);
    $router->get('/sign/{token:[A-Za-z0-9_-]+}/pdf', [App\Controllers\PublicDocumentController::class, 'pdf']);
});
$router->group(['middleware' => ['throttle:10,60']], function ($router) {
    $router->post('/sign/{token:[A-Za-z0-9_-]+}', [App\Controllers\PublicDocumentController::class, 'sign']);
    $router->post('/sign/{token:[A-Za-z0-9_-]+}/decline', [App\Controllers\PublicDocumentController::class, 'decline']);
});
