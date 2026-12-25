<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\Response;
use App\Core\Seeder;
use App\Core\Validator;

/**
 * One-time web installer for shared hosting (no SSH needed):
 * checks requirements, tests the hosting MySQL database, writes .env, runs migrations,
 * seeds reference data and creates the first super admin. Locked once APP_INSTALLED=true.
 */
final class InstallController extends Controller
{
    protected string $layout = 'layouts/auth';

    private function guard(): void
    {
        // APP_INSTALLED alone is not enough: a hand-made .env with APP_INSTALLED=false (or a missing flag) must
        // never let a visitor re-run the installer and overwrite the live .env / APP_KEY.
        if (Config::get('app.installed') || (string) Env::get('APP_KEY', '') !== '') {
            throw new HttpException(404, 'Already installed.');
        }
    }

    /** True when the target database already holds a platform installation (super admins exist). */
    private static function databaseInUse(\PDO $pdo): bool
    {
        try {
            return (int) $pdo->query('SELECT COUNT(*) FROM super_admins')->fetchColumn() > 0;
        } catch (\PDOException) {
            return false; // table missing: fresh database
        }
    }

    public static function requirements(): array
    {
        return [
            'PHP 8.2 or newer' => version_compare(PHP_VERSION, '8.2.0', '>='),
            'PDO MySQL extension' => extension_loaded('pdo_mysql'),
            'OpenSSL extension (token encryption)' => extension_loaded('openssl'),
            'cURL extension (Meta / WhatsApp APIs)' => extension_loaded('curl'),
            'mbstring extension' => extension_loaded('mbstring'),
            'JSON extension' => function_exists('json_encode'),
            'fileinfo extension (secure uploads)' => extension_loaded('fileinfo'),
            'storage/ writable' => is_writable(BASE_PATH . '/storage'),
            'Project root writable (.env)' => is_writable(BASE_PATH) || is_writable(BASE_PATH . '/.env'),
        ];
    }

    public function show(Request $request): Response
    {
        $this->guard();
        return $this->view('install/index', [
            'title' => 'Install', 'requirements' => self::requirements(), 'suggestedUrl' => self::detectBaseUrl($request),
            'sideTitle' => 'Install your CRM platform', 'sideText' => 'Connect your hosting MySQL database and create the first super admin account. Takes about a minute.',
        ]);
    }

    /** Base URL of this request (scheme + host + sub-folder), used before APP_URL exists in .env. */
    public static function detectBaseUrl(Request $request): string
    {
        $scheme = $request->isSecure() ? 'https' : 'http';
        $host = (string) ($request->server['HTTP_HOST'] ?? 'localhost');
        if (!preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/', $host)) {
            $host = 'localhost';
        }
        $base = rtrim((string) preg_replace('#/(public/)?index\.php$#', '', (string) ($request->server['SCRIPT_NAME'] ?? '')), '/');
        $base = (string) preg_replace('#/public$#', '', $base);
        return "$scheme://$host$base";
    }

    public function install(Request $request): Response
    {
        $this->guard();
        $data = Validator::validate($request->all(), [
            'app_name' => 'required|max:80', 'app_url' => 'required|url', 'db_host' => 'required|max:190', 'db_port' => 'required|integer',
            'db_database' => 'required|max:120', 'db_username' => 'required|max:120', 'db_password' => 'nullable|max:255',
            'admin_name' => 'required|max:120', 'admin_email' => 'required|email', 'admin_password' => 'required|password|confirmed',
        ], ['admin_password' => 'Password']);
        $data['admin_password_confirmation'] = $request->str('admin_password_confirmation');

        foreach (self::requirements() as $label => $ok) {
            if (!$ok) {
                return $this->back($request, "Requirement not met: $label", 'error', '/install');
            }
        }
        $db = ['host' => $data['db_host'], 'port' => (int) $data['db_port'], 'database' => $data['db_database'], 'username' => $data['db_username'], 'password' => (string) ($data['db_password'] ?? ''), 'charset' => 'utf8mb4'];
        try {
            $pdo = DB::connect($db);
        } catch (\Throwable $e) {
            return $this->back($request, 'Could not connect to the database: ' . $e->getMessage(), 'error', '/install');
        }
        if (self::databaseInUse($pdo)) {
            return $this->back($request, 'This database already contains an installation. Restore its .env file instead of re-installing, or use an empty database.', 'error', '/install');
        }

        $key = Crypto::generateKey();
        $env = [
            'APP_NAME' => $data['app_name'], 'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => rtrim($data['app_url'], '/'),
            'APP_KEY' => $key, 'APP_INSTALLED' => 'false', 'DB_HOST' => $db['host'], 'DB_PORT' => (string) $db['port'],
            'DB_DATABASE' => $db['database'], 'DB_USERNAME' => $db['username'], 'DB_PASSWORD' => $db['password'],
            'SESSION_SECURE' => str_starts_with($data['app_url'], 'https') ? 'true' : 'false', 'SESSION_LIFETIME' => '7200',
            'UPLOAD_MAX_MB' => '10', 'CRON_KEY' => Crypto::randomToken(24),
        ];
        foreach ($env as $k => $v) {
            Env::set($k, $v);
        }
        Config::set('app.key', $key);
        Config::set('app.name', $data['app_name']);
        Config::set('app.url', $env['APP_URL']);
        DB::setPdo($pdo);

        try {
            Migrator::run();
            Seeder::all();
            \App\Core\Settings::setPlatform('branding.name', $data['app_name']);
            if (!DB::value('SELECT id FROM super_admins WHERE email = ?', [$data['admin_email']])) {
                DB::insert('super_admins', [
                    'name' => $data['admin_name'], 'email' => $data['admin_email'], 'password' => password_hash($data['admin_password'], PASSWORD_DEFAULT),
                    'status' => 'active', 'created_at' => DB::now(), 'updated_at' => DB::now(),
                ]);
            }
        } catch (\Throwable $e) {
            return $this->back($request, 'Installation failed while creating tables: ' . $e->getMessage(), 'error', '/install');
        }

        $env['APP_INSTALLED'] = 'true';
        $content = self::envFile($env);
        if (@file_put_contents(BASE_PATH . '/.env', $content, LOCK_EX) === false) {
            return $this->view('install/manual', ['title' => 'Almost done', 'envContent' => $content]);
        }
        @chmod(BASE_PATH . '/.env', 0600);
        flash('success', 'Installation complete! Sign in with your super admin account.');
        return Response::redirect(rtrim($env['APP_URL'], '/') . '/admin/login');
    }

    public static function envFile(array $env): string
    {
        $out = "# Generated by installer on " . gmdate('Y-m-d H:i') . " UTC. Keep APP_KEY safe: it decrypts stored integration tokens.\n";
        foreach ($env as $k => $v) {
            $v = (string) $v;
            $out .= $k . '=' . (preg_match('/[\s#"\'=]/', $v) ? '"' . str_replace('"', '\"', $v) . '"' : $v) . "\n";
        }
        return $out;
    }
}
