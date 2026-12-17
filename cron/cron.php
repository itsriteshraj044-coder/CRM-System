<?php
/**
 * Cron entry point. Add ONE cron job in hPanel (every 5 minutes):
//   Every 5 minutes:  /usr/bin/php /home/USER/domains/DOMAIN/public_html/cron/cron.php >/dev/null 2>&1
 * (or the URL variant: https://DOMAIN/cron/run?key=CRON_KEY)
 */
declare(strict_types=1);

if (!defined('BASE_PATH')) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(403);
        exit('CLI only');
    }
    require dirname(__DIR__) . '/bootstrap/app.php';
}
$force = in_array('--force', $argv ?? [], true);
$res = App\Services\Cron::run($force);
if (PHP_SAPI === 'cli') {
    echo gmdate('c'), ' ', json_encode($res, JSON_UNESCAPED_SLASHES), "\n";
}
