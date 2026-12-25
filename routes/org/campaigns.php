<?php
declare(strict_types=1);

/**
 * Campaigns & message templates (feature module "campaigns"). Required by routes/web.php inside the authenticated
 * organization group; permissions (campaigns.view/create/edit/delete/send) are checked in the controller.
 */

/** @var \App\Core\Router $router */
$router->group(['middleware' => ['module:campaigns']], function ($router) {
    $c = \App\Controllers\Org\CampaignController::class;
    $router->get('/campaigns', [$c, 'index'], 'campaigns');
    $router->get('/campaigns/create', [$c, 'create']);
    $router->post('/campaigns', [$c, 'store']);
    $router->get('/campaigns/audience', [$c, 'audience']);

    $router->get('/campaigns/templates', [$c, 'templates']);
    $router->get('/campaigns/templates/create', [$c, 'createTemplate']);
    $router->post('/campaigns/templates', [$c, 'storeTemplate']);
    $router->get('/campaigns/templates/{id}/edit', [$c, 'editTemplate']);
    $router->post('/campaigns/templates/{id}', [$c, 'updateTemplate']);
    $router->post('/campaigns/templates/{id}/delete', [$c, 'destroyTemplate']);

    $router->get('/campaigns/{id}', [$c, 'show']);
    $router->get('/campaigns/{id}/edit', [$c, 'edit']);
    $router->post('/campaigns/{id}', [$c, 'update']);
    $router->post('/campaigns/{id}/send', [$c, 'send']);
    $router->post('/campaigns/{id}/cancel', [$c, 'cancel']);
    $router->post('/campaigns/{id}/delete', [$c, 'destroy']);
});
