<?php
/** @var App\Core\Router $router  REST API v1 – Bearer API keys, JSON in/out, tenant-scoped, RBAC-checked. */

use App\Controllers\Api\V1Controller as Api;

$router->group(['prefix' => '/api/v1', 'middleware' => ['api']], function ($router) {
    $router->get('/me', [Api::class, 'me']);
    $router->get('/reference', [Api::class, 'reference']);

    $router->get('/leads', [Api::class, 'leads']);
    $router->post('/leads', [Api::class, 'createLead']);
    $router->get('/leads/{id}', [Api::class, 'lead']);
    $router->put('/leads/{id}', [Api::class, 'updateLead']);
    $router->post('/leads/{id}', [Api::class, 'updateLead']);
    $router->delete('/leads/{id}', [Api::class, 'deleteLead']);
    $router->post('/leads/{id}/notes', [Api::class, 'addLeadNote']);

    $router->get('/contacts', [Api::class, 'contacts']);
    $router->post('/contacts', [Api::class, 'createContact']);
    $router->get('/contacts/{id}', [Api::class, 'contact']);

    $router->get('/deals', [Api::class, 'deals']);
    $router->post('/deals', [Api::class, 'createDeal']);
    $router->get('/deals/{id}', [Api::class, 'deal']);
    $router->put('/deals/{id}', [Api::class, 'updateDeal']);

    $router->get('/tasks', [Api::class, 'tasks']);
    $router->post('/tasks', [Api::class, 'createTask']);
});
