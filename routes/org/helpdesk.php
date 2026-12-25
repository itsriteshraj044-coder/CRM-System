<?php
declare(strict_types=1);

/**
 * Helpdesk / support tickets (feature module "helpdesk"). Required by routes/web.php inside the authenticated
 * organization group, so $router is in scope and every route here already has the web + auth middleware.
 */

/** @var \App\Core\Router $router */
$router->group(['middleware' => ['module:helpdesk']], function ($router) {
    $router->get('/tickets', [\App\Controllers\Org\TicketController::class, 'index'], 'tickets');
    $router->get('/tickets/create', [\App\Controllers\Org\TicketController::class, 'create']);
    $router->post('/tickets', [\App\Controllers\Org\TicketController::class, 'store']);
    $router->post('/tickets/settings', [\App\Controllers\Org\TicketController::class, 'settings']);
    $router->get('/tickets/{id}', [\App\Controllers\Org\TicketController::class, 'show']);
    $router->post('/tickets/{id}', [\App\Controllers\Org\TicketController::class, 'update']);
    $router->post('/tickets/{id}/reply', [\App\Controllers\Org\TicketController::class, 'reply']);
    $router->post('/tickets/{id}/delete', [\App\Controllers\Org\TicketController::class, 'destroy']);
});
