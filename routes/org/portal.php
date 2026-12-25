<?php
declare(strict_types=1);

/**
 * Customer Portal settings (feature module "portal"). Required by routes/web.php inside the authenticated
 * organization group, so $router is in scope and every route here already has the web + auth middleware.
 */

/** @var \App\Core\Router $router */
$router->group(['middleware' => ['module:portal', 'perm:portal.manage']], function ($router) {
    $router->get('/portal-settings', [\App\Controllers\Org\PortalSettingsController::class, 'index']);
    $router->post('/portal-settings', [\App\Controllers\Org\PortalSettingsController::class, 'update']);
});
