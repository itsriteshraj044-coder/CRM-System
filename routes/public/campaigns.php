<?php
/**
 * Marketing unsubscribe link of campaign emails. Required from routes/web.php inside the "web" (CSRF) group,
 * without login. The token is base64url(org|channel|address) + "." + HMAC, verified in the controller
 * (the router's {param:regex} syntax cannot contain braces, so the exact shape is checked there).
 *
 * @var App\Core\Router $router
 */

$router->group(['middleware' => ['throttle:60,60']], function ($router) {
    $router->get('/u/{token:[A-Za-z0-9_.-]+}', [App\Controllers\UnsubscribeController::class, 'show']);
});
$router->group(['middleware' => ['throttle:20,60']], function ($router) {
    $router->post('/u/{token:[A-Za-z0-9_.-]+}', [App\Controllers\UnsubscribeController::class, 'confirm']);
});
