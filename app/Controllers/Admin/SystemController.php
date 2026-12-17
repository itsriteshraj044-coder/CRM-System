<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\InstallController;
use App\Core\Config;
use App\Core\DB;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\Response;
use App\Services\Audit;

/** Environment health, migrations and cron status. */
final class SystemController extends AdminController
{
    public function index(Request $request): Response
    {
        $migrations = [];
        $done = array_flip(DB::column('SELECT migration FROM migrations'));
        foreach (glob(BASE_PATH . '/database/migrations/*.{sql,php}', GLOB_BRACE) ?: [] as $f) {
            $migrations[basename($f)] = isset($done[basename($f)]);
        }
        ksort($migrations);
        $cron = DB::select('SELECT task, status, message, duration_ms, created_at FROM cron_runs ORDER BY id DESC LIMIT 25');
        $lastCron = DB::value('SELECT MAX(created_at) FROM cron_runs');
        $storage = self::dirSize(BASE_PATH . '/storage/uploads');
        $dbSize = (int) DB::value('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()');
        $free = @disk_free_space(BASE_PATH);
        $writable = [];
        foreach (['storage', 'storage/logs', 'storage/uploads', 'storage/sessions', 'storage/cache', 'storage/exports'] as $d) {
            $writable[$d] = is_dir(BASE_PATH . '/' . $d) && is_writable(BASE_PATH . '/' . $d);
        }
        return $this->view('admin/system/index', [
            'title' => 'System status', 'requirements' => InstallController::requirements(), 'migrations' => $migrations, 'cron' => $cron,
            'lastCron' => $lastCron, 'storage' => $storage, 'dbSize' => $dbSize, 'free' => $free === false ? null : (float) $free, 'writable' => $writable,
            'dbVersion' => (string) DB::value('SELECT VERSION()'), 'cronKey' => (string) Config::get('app.cron_key'),
            'extensions' => ['zip' => extension_loaded('zip'), 'sodium' => extension_loaded('sodium'), 'gd' => extension_loaded('gd'), 'intl' => extension_loaded('intl')],
        ]);
    }

    public static function dirSize(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $size = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $size += $f->getSize();
        }
        return $size;
    }

    public static function bytes(float|int|null $b): string
    {
        if ($b === null) {
            return '—';
        }
        $u = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        while ($b >= 1024 && $i < 4) {
            $b /= 1024;
            $i++;
        }
        return round($b, 1) . ' ' . $u[$i];
    }

    public function migrate(Request $request): Response
    {
        try {
            $applied = Migrator::run();
        } catch (\Throwable $e) {
            return $this->redirect('/admin/system', 'Migration failed: ' . $e->getMessage(), 'error');
        }
        Audit::log('system.migrate', 'system', null, $applied ? 'Applied migrations: ' . implode(', ', $applied) : 'No pending migrations');
        return $this->redirect('/admin/system', $applied ? 'Applied ' . count($applied) . ' migration(s).' : 'Database is up to date.');
    }

    public function runCron(Request $request): Response
    {
        if (!class_exists(\App\Services\Cron::class)) {
            return $this->redirect('/admin/system', 'Cron runner is not available in this build.', 'error');
        }
        try {
            $result = \App\Services\Cron::run();
        } catch (\Throwable $e) {
            return $this->redirect('/admin/system', 'Cron failed: ' . $e->getMessage(), 'error');
        }
        Audit::log('system.cron', 'system', null, 'Ran scheduled jobs manually');
        $summary = is_array($result) ? json_encode($result, JSON_UNESCAPED_SLASHES) : 'done';
        return $this->redirect('/admin/system', 'Scheduled jobs executed: ' . mb_substr((string) $summary, 0, 300));
    }
}
