<?php
declare(strict_types=1);

/**
 * Projects module (feature "projects"). Required by routes/web.php inside the authenticated organization group,
 * so $router is in scope and every route here already has the web (CSRF) + auth middleware.
 */

/** @var \App\Core\Router $router */
$router->group(['middleware' => ['module:projects']], function ($router) {
    $p = \App\Controllers\Org\ProjectController::class;
    $w = \App\Controllers\Org\ProjectWorkController::class;

    $router->get('/projects', [$p, 'index'], 'projects');
    $router->get('/projects/create', [$p, 'create']);
    $router->post('/projects', [$p, 'store']);
    $router->get('/projects/{id}', [$p, 'show']);
    $router->get('/projects/{id}/edit', [$p, 'edit']);
    $router->post('/projects/{id}', [$p, 'update']);
    $router->post('/projects/{id}/delete', [$p, 'destroy']);

    $router->post('/projects/{id}/members', [$w, 'addMember']);
    $router->post('/projects/{id}/members/{user}/delete', [$w, 'removeMember']);

    $router->post('/projects/{id}/milestones', [$w, 'storeMilestone']);
    $router->post('/projects/{id}/milestones/{milestone}/complete', [$w, 'completeMilestone']);
    $router->post('/projects/{id}/milestones/{milestone}/delete', [$w, 'destroyMilestone']);

    $router->post('/projects/{id}/tasks', [$w, 'storeTask']);
    $router->post('/projects/{id}/tasks/move', [$w, 'moveTask']);
    $router->post('/projects/{id}/tasks/{task}', [$w, 'updateTask']);
    $router->post('/projects/{id}/tasks/{task}/delete', [$w, 'destroyTask']);

    $router->post('/projects/{id}/time', [$w, 'logTime']);
    $router->post('/projects/{id}/time/{log}/delete', [$w, 'destroyTime']);
});
