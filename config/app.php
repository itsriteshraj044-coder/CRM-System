<?php
use App\Core\Env;

return [
    'name'      => Env::get('APP_NAME', 'NexaCRM'),
    'env'       => Env::get('APP_ENV', 'production'),
    'debug'     => filter_var(Env::get('APP_DEBUG', false), FILTER_VALIDATE_BOOL),
    'url'       => rtrim((string) Env::get('APP_URL', 'http://localhost'), '/'),
    'key'       => (string) Env::get('APP_KEY', ''),
    'installed' => filter_var(Env::get('APP_INSTALLED', false), FILTER_VALIDATE_BOOL),
    'timezone'  => Env::get('APP_TIMEZONE', 'UTC'),
    'version'   => '1.0.0',

    'db' => [
        'host'     => Env::get('DB_HOST', '127.0.0.1'),
        'port'     => (int) Env::get('DB_PORT', 3306),
        'database' => Env::get('DB_DATABASE', ''),
        'username' => Env::get('DB_USERNAME', ''),
        'password' => (string) Env::get('DB_PASSWORD', ''),
        'charset'  => 'utf8mb4',
    ],

    'session' => [
        'name'     => Env::get('SESSION_NAME', 'nexacrm_session'),
        'lifetime' => (int) Env::get('SESSION_LIFETIME', 7200),
        // Absolute maximum age of a staff / super admin sign-in, regardless of activity (0 = off).
        'absolute_hours' => (int) Env::get('SESSION_ABSOLUTE_HOURS', 12),
        'secure'   => (bool) Env::get('SESSION_SECURE', true),
    ],

    'uploads' => [
        'max_size_mb' => (int) Env::get('UPLOAD_MAX_MB', 10),
        'allowed'     => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'txt', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'ppt', 'pptx', 'zip'],
        'images'      => ['png', 'jpg', 'jpeg', 'gif', 'webp', 'ico'], // never svg
    ],

    // Secret used by cron.php when called over HTTP (Hostinger "URL" cron jobs).
    'cron_key' => (string) Env::get('CRON_KEY', ''),
];
