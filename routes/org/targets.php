<?php
declare(strict_types=1);

/**
 * Sales Targets module (feature "targets"). Required by routes/web.php inside the authenticated
 * organization group, so $router is in scope and auth/tenant middleware already apply.
 */
$router->group(['middleware' => ['module:targets']], function ($router) {
    $router->get('/targets', [App\Controllers\Org\SalesTargetController::class, 'index']);
    $router->get('/targets/me.json', [App\Controllers\Org\SalesTargetController::class, 'me']);
    $router->post('/targets', [App\Controllers\Org\SalesTargetController::class, 'save']);
    $router->post('/targets/copy', [App\Controllers\Org\SalesTargetController::class, 'copy']);
    $router->post('/targets/{id}/delete', [App\Controllers\Org\SalesTargetController::class, 'destroy']);
});
