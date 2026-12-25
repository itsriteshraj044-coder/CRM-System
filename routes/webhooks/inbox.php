<?php
declare(strict_types=1);

/**
 * Unified Inbox: WhatsApp Cloud API webhook (inbound messages + delivery statuses). Top-level route: no session,
 * no CSRF; GET verifies the subscription token, POST verifies X-Hub-Signature-256 against the Meta App Secret.
 */

/** @var \App\Core\Router $router */
$router->get('/webhooks/whatsapp', [\App\Controllers\Webhook\WhatsAppWebhookController::class, 'verify']);
$router->post('/webhooks/whatsapp', [\App\Controllers\Webhook\WhatsAppWebhookController::class, 'receive']);
