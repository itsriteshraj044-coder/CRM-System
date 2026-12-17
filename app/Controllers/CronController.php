<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\Cron;

/** HTTP trigger for hosts that only support URL cron jobs: GET /cron/run?key=CRON_KEY */
final class CronController extends Controller
{
    public function run(Request $request): Response
    {
        $key = (string) Config::get('app.cron_key');
        if ($key === '' || !hash_equals($key, $request->str('key'))) {
            throw new HttpException(403, 'Invalid cron key.');
        }
        return Response::json(['ok' => true, 'ran' => Cron::run()]);
    }
}
