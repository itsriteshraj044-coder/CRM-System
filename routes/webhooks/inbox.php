<?php
declare(strict_types=1);

/**
 * Unified Inbox webhooks. Top-level routes: no session, no CSRF.
 *  - WhatsApp Cloud API (inbound messages + delivery statuses): GET verifies the subscription token, POST verifies
 *    X-Hub-Signature-256 against the Meta App Secret.
 *  - Twilio inbound SMS: {key} is the organization's unguessable SMS webhook key; POST verifies X-Twilio-Signature
 *    with that organization's Twilio Auth Token.
 */

/** @var \App\Core\Router $router */
$router->get('/webhooks/whatsapp', [\App\Controllers\Webhook\WhatsAppWebhookController::class, 'verify']);
$router->post('/webhooks/whatsapp', [\App\Controllers\Webhook\WhatsAppWebhookController::class, 'receive']);
$router->post('/webhooks/sms/twilio/{key:[A-Za-z0-9_-]+}', [\App\Controllers\Webhook\SmsWebhookController::class, 'twilio']);
