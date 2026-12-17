<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Applies database/migrations/*.sql (and *.php returning a callable) in filename order,
 * recording each in the `migrations` table. Safe to run repeatedly.
 */
final class Migrator
{
    public static function pending(): array
    {
        self::ensureTable();
        $done = array_flip(DB::column('SELECT migration FROM migrations'));
        $files = glob(BASE_PATH . '/database/migrations/*.{sql,php}', GLOB_BRACE) ?: [];
        sort($files);
        return array_values(array_filter($files, fn ($f) => !isset($done[basename($f)])));
    }

    /** @return string[] applied migration names */
    public static function run(?callable $log = null): array
    {
        $applied = [];
        foreach (self::pending() as $file) {
            $name = basename($file);
            $log && $log("Migrating: $name");
            if (str_ends_with($file, '.php')) {
                $fn = require $file;
                $fn();
            } else {
                foreach (self::split((string) file_get_contents($file)) as $stmt) {
                    DB::pdo()->exec($stmt);
                }
            }
            DB::insert('migrations', ['migration' => $name, 'applied_at' => DB::now()]);
            $applied[] = $name;
        }
        Seeder::syncPermissions();
        return $applied;
    }

    private static function ensureTable(): void
    {
        DB::pdo()->exec('CREATE TABLE IF NOT EXISTS migrations (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, migration VARCHAR(190) NOT NULL UNIQUE, applied_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /** Split a SQL file into statements (statement terminator = ';' at end of line). */
    public static function split(string $sql): array
    {
        $sql = preg_replace('/^\s*--.*$/m', '', $sql);
        $parts = preg_split('/;\s*$/m', $sql) ?: [];
        return array_values(array_filter(array_map('trim', $parts), fn ($s) => $s !== ''));
    }
}
