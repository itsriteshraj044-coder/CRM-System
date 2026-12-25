<?php
declare(strict_types=1);

/**
 * Payment gateway webhooks (Online Payments): no session, no CSRF. {key} is the organization's unguessable webhook
 * key shown on /payment-gateways; each request is verified with that organization's webhook secret.
 *
 * @var App\Core\Router $router
 */
$router->post('/webhooks/razorpay/{key:[A-Za-z0-9_-]+}', [App\Controllers\Webhook\PaymentWebhookController::class, 'razorpay']);
$router->post('/webhooks/stripe/{key:[A-Za-z0-9_-]+}', [App\Controllers\Webhook\PaymentWebhookController::class, 'stripe']);
