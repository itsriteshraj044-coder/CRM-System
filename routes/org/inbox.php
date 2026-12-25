<?php
declare(strict_types=1);

/**
 * Unified Inbox (feature module "inbox"). Required by routes/web.php inside the authenticated organization group,
 * so $router is in scope and every route here already has the web + auth middleware.
 */

/** @var \App\Core\Router $router */
$router->group(['middleware' => ['module:inbox']], function ($router) {
    $router->get('/inbox', [\App\Controllers\Org\InboxController::class, 'index'], 'inbox');
    $router->get('/inbox/unread-count', [\App\Controllers\Org\InboxController::class, 'unreadCount']);
    $router->get('/inbox/{id}', [\App\Controllers\Org\InboxController::class, 'show']);
    $router->post('/inbox/{id}/reply', [\App\Controllers\Org\InboxController::class, 'reply']);
    $router->post('/inbox/{id}/assign', [\App\Controllers\Org\InboxController::class, 'assign']);
    $router->post('/inbox/{id}/status', [\App\Controllers\Org\InboxController::class, 'status']);
    $router->post('/inbox/{id}/read', [\App\Controllers\Org\InboxController::class, 'read']);
});
