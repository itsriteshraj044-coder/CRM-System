<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap/app.php';

$kernel = new App\Core\Kernel();
$response = $kernel->handle(App\Core\Request::capture());
$response->send();

// Finish the HTTP response first, then run deferred work (e.g. Meta webhook processing)
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} elseif (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
}
App\Core\Deferred::run();
