<?php
/**
 * Test runner:  php tests/run.php [filter]
 * Uses a separate database (env CRM_TEST_DB, default "crm_test") on the DB_* server from .env,
 * rebuilt from migrations on every run. Each tests/Feature/*Test.php returns
 * ['test name' => function (TestClient $c, array $fx) { ... }]. $fx holds the fixtures from fixtures().
 */
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap/app.php';
require __DIR__ . '/TestClient.php';

use App\Core\Config;
use App\Core\DB;

$filter = $argv[1] ?? '';
$db = getenv('CRM_TEST_DB') ?: 'crm_test';
$cfg = Config::get('app.db');
$cfg['database'] = $db;
Config::set('app.db', $cfg);
Config::set('app.url', 'http://crm.test');
Config::set('app.debug', true);
Config::set('app.installed', true);

// Fresh schema
$root = new PDO("mysql:host={$cfg['host']};port={$cfg['port']}", $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec("DROP DATABASE IF EXISTS `$db`");
$root->exec("CREATE DATABASE `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
DB::setPdo(DB::connect($cfg));
App\Core\Migrator::run();
App\Core\Seeder::all();

App\Services\Comm\Mailer::$fakeOutbox = [];

/** Shared fixtures: super admin, two organizations with admins and sales users. */
function fixtures(): array
{
    static $fx = null;
    if ($fx) {
        return $fx;
    }
    DB::insert('super_admins', ['name' => 'Root', 'email' => 'root@platform.test', 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'created_at' => DB::now(), 'updated_at' => DB::now()]);
    $growth = (int) DB::value("SELECT id FROM plans WHERE slug = 'business'");
    $re = (int) DB::value("SELECT id FROM industry_templates WHERE slug = 'real-estate'");
    $a = App\Services\OrgProvisioner::create(['name' => 'Org A', 'plan_id' => $growth, 'industry_template_id' => $re, 'admin_name' => 'Admin A', 'admin_email' => 'admin@a.test', 'admin_password' => 'Secret123']);
    $b = App\Services\OrgProvisioner::create(['name' => 'Org B', 'plan_id' => $growth, 'admin_name' => 'Admin B', 'admin_email' => 'admin@b.test', 'admin_password' => 'Secret123']);
    $mk = function (int $org, string $role, string $email, string $name) {
        $rid = (int) DB::value('SELECT id FROM roles WHERE organization_id = ? AND slug = ?', [$org, $role]);
        return DB::insert('users', ['organization_id' => $org, 'role_id' => $rid, 'name' => $name, 'email' => $email, 'password' => password_hash('Secret123', PASSWORD_DEFAULT), 'status' => 'active', 'calendar_token' => bin2hex(random_bytes(12)), 'created_at' => DB::now(), 'updated_at' => DB::now()]);
    };
    $fx = [
        'admin_id' => 1,
        'orgA' => $a['organization_id'], 'adminA' => $a['admin_user_id'],
        'orgB' => $b['organization_id'], 'adminB' => $b['admin_user_id'],
        'salesA' => $mk($a['organization_id'], 'sales-executive', 'sales1@a.test', 'Sam Sales'),
        'salesA2' => $mk($a['organization_id'], 'sales-executive', 'sales2@a.test', 'Sara Sales'),
        'managerA' => $mk($a['organization_id'], 'sales-manager', 'manager@a.test', 'Max Manager'),
        'salesB' => $mk($b['organization_id'], 'sales-executive', 'sales@b.test', 'Bob Sales'),
    ];
    return $fx;
}

$files = glob(__DIR__ . '/Feature/*Test.php') ?: [];
sort($files);
$passed = $failed = 0;
$failures = [];
$fx = fixtures();
foreach ($files as $file) {
    $tests = require $file;
    foreach ($tests as $name => $fn) {
        $label = basename($file, '.php') . ' › ' . $name;
        if ($filter && stripos($label, $filter) === false) {
            continue;
        }
        $client = new TestClient();
        App\Core\Session::reset();
        try {
            $fn($client, $fx);
            $passed++;
            echo "  \033[32m✓\033[0m $label\n";
        } catch (Throwable $e) {
            $failed++;
            $failures[] = [$label, $e];
            echo "  \033[31m✗ $label\033[0m\n     " . $e->getMessage() . "\n";
            if (!$e instanceof RuntimeException || str_contains(get_class($e), 'Error')) {
                echo '     at ' . $e->getFile() . ':' . $e->getLine() . "\n";
            }
        }
        App\Core\Tenant::set(null);
    }
}
echo "\n" . ($failed ? "\033[31m" : "\033[32m") . "$passed passed, $failed failed\033[0m (" . Assert::$count . " assertions)\n";
exit($failed ? 1 : 0);
