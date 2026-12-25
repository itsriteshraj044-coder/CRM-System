<?php
/**
 * Customer Portal (client-facing, no staff login). Required from routes/web.php inside the "web" (CSRF) group.
 * The controller answers 404 for unknown slugs, disabled portals and organizations without the module.
 * Sign-in requests are additionally rate limited per IP and per email address inside the controller.
 *
 * @var App\Core\Router $router
 */

use App\Controllers\PortalController;

$router->group(['middleware' => ['throttle:120,60']], function ($router) {
    $router->get('/portal/{slug:[a-z0-9-]+}', [PortalController::class, 'show']);
    $router->get('/portal/{slug:[a-z0-9-]+}/home', [PortalController::class, 'home']);
    $router->get('/portal/{slug:[a-z0-9-]+}/tickets/{ticket}', [PortalController::class, 'ticket']);
    $router->post('/portal/{slug:[a-z0-9-]+}/logout', [PortalController::class, 'logout']);
});
$router->group(['middleware' => ['throttle:30,60']], function ($router) {
    $router->post('/portal/{slug:[a-z0-9-]+}/login', [PortalController::class, 'sendLink']);
    $router->get('/portal/{slug:[a-z0-9-]+}/auth/{token:[A-Za-z0-9]+}', [PortalController::class, 'confirm']);
    $router->post('/portal/{slug:[a-z0-9-]+}/auth/{token:[A-Za-z0-9]+}', [PortalController::class, 'auth']);
    $router->post('/portal/{slug:[a-z0-9-]+}/tickets', [PortalController::class, 'storeTicket']);
    $router->post('/portal/{slug:[a-z0-9-]+}/tickets/{ticket}/reply', [PortalController::class, 'reply']);
});
