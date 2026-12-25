<?php
use App\Core\Config;
use App\Core\DB;
use App\Core\Env;

/** Regression tests for the security-hardening pass (installer, RBAC ceilings, cron isolation, ...). */
return [
    'installer stays locked when .env has an APP_KEY even if APP_INSTALLED is false' => function (TestClient $c, array $fx) {
        $prevKey = (string) Env::get('APP_KEY', '');
        $prevUrl = Config::get('app.url');
        Env::set('APP_KEY', $prevKey !== '' ? $prevKey : 'base64:' . base64_encode(random_bytes(32)));
        Config::set('app.installed', false);
        try {
            Assert::status(404, $c->get('/install'), 'installer must be locked by APP_KEY');
            Assert::status(404, $c->post('/install', ['app_name' => 'Evil']), 'install POST must be locked');
        } finally {
            Config::set('app.installed', true);
            Config::set('app.url', $prevUrl);
            Env::set('APP_KEY', $prevKey);
        }
    },
    'installer refuses a database that already has super admins' => function (TestClient $c, array $fx) {
        $m = new ReflectionMethod(App\Controllers\InstallController::class, 'databaseInUse');
        Assert::true($m->invoke(null, DB::pdo()) === true, 'populated database detected');
    },
];
