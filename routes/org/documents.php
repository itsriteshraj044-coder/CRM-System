<?php
/**
 * Documents & E-Signature (feature module "documents"). Required from routes/web.php inside the authenticated
 * organization group; permissions (documents.*) are checked in the controllers.
 *
 * @var App\Core\Router $router
 */

$router->group(['middleware' => ['module:documents']], function ($router) {
    $tpl = App\Controllers\Org\DocumentTemplateController::class;
    $router->get('/documents/templates', [$tpl, 'index']);
    $router->get('/documents/templates/create', [$tpl, 'create']);
    $router->post('/documents/templates', [$tpl, 'store']);
    $router->post('/documents/templates/starter', [$tpl, 'starter']);
    $router->get('/documents/templates/{id}/edit', [$tpl, 'edit']);
    $router->post('/documents/templates/{id}', [$tpl, 'update']);
    $router->post('/documents/templates/{id}/delete', [$tpl, 'destroy']);

    $doc = App\Controllers\Org\DocumentController::class;
    $router->get('/documents', [$doc, 'index']);
    $router->get('/documents/create', [$doc, 'create']);
    $router->post('/documents', [$doc, 'store']);
    $router->get('/documents/{id}', [$doc, 'show']);
    $router->get('/documents/{id}/edit', [$doc, 'edit']);
    $router->post('/documents/{id}', [$doc, 'update']);
    $router->post('/documents/{id}/delete', [$doc, 'destroy']);
    $router->post('/documents/{id}/send', [$doc, 'send']);
    $router->post('/documents/{id}/void', [$doc, 'void']);
    $router->post('/documents/{id}/duplicate', [$doc, 'duplicate']);
    $router->get('/documents/{id}/signature', [$doc, 'signature']);
    $router->get('/documents/{id}/pdf', [$doc, 'pdf']);
});
