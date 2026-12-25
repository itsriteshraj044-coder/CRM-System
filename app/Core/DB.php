<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOStatement;

/**
 * Thin PDO wrapper. Every query goes through prepared statements.
 * Identifiers (table / column names) are validated with ident() before interpolation.
 */
final class DB
{
    private static ?PDO $pdo = null;

    public static function connect(?array $cfg = null): PDO
    {
        $cfg ??= Config::get('app.db');
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $cfg['host'], $cfg['port'], $cfg['database'], $cfg['charset'] ?? 'utf8mb4');
        $pdo = new PDO($dsn, $cfg['username'], $cfg['password'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_STRINGIFY_FETCHES  => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        return $pdo;
    }

    public static function pdo(): PDO
    {
        return self::$pdo ??= self::connect();
    }

    public static function setPdo(?PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function query(string $sql, array $params = []): PDOStatement
    {
        $stmt = self::pdo()->prepare($sql);
        foreach (array_values(array_is_list($params) ? $params : []) as $i => $v) {
            $stmt->bindValue($i + 1, $v, self::type($v));
        }
        if (!array_is_list($params)) {
            foreach ($params as $k => $v) {
                $stmt->bindValue(':' . ltrim((string) $k, ':'), $v, self::type($v));
            }
        }
        $stmt->execute();
        return $stmt;
    }

    private static function type(mixed $v): int
    {
        return match (true) {
            is_int($v)  => PDO::PARAM_INT,
            is_bool($v) => PDO::PARAM_BOOL,
            $v === null => PDO::PARAM_NULL,
            default     => PDO::PARAM_STR,
        };
    }

    public static function select(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll();
    }

    public static function first(string $sql, array $params = []): ?array
    {
        $row = self::query($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public static function value(string $sql, array $params = []): mixed
    {
        $v = self::query($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public static function column(string $sql, array $params = []): array
    {
        return self::query($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function insert(string $table, array $data): int
    {
        $cols = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            self::ident($table),
            implode(', ', array_map([self::class, 'ident'], $cols)),
            implode(', ', array_fill(0, count($cols), '?'))
        );
        self::query($sql, array_map([self::class, 'normalize'], array_values($data)));
        return (int) self::pdo()->lastInsertId();
    }

    /** INSERT ... ON DUPLICATE KEY UPDATE for the given update columns. */
    public static function upsert(string $table, array $data, array $updateCols): void
    {
        $cols = array_keys($data);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s) ON DUPLICATE KEY UPDATE %s',
            self::ident($table),
            implode(', ', array_map([self::class, 'ident'], $cols)),
            implode(', ', array_fill(0, count($cols), '?')),
            implode(', ', array_map(fn ($c) => self::ident($c) . ' = VALUES(' . self::ident($c) . ')', $updateCols))
        );
        self::query($sql, array_map([self::class, 'normalize'], array_values($data)));
    }

    /** UPDATE table SET ... WHERE col = ? AND ... (where is an associative array). */
    public static function update(string $table, array $data, array $where): int
    {
        if (!$data) {
            return 0;
        }
        $set = implode(', ', array_map(fn ($c) => self::ident($c) . ' = ?', array_keys($data)));
        [$w, $wp] = self::whereClause($where);
        $stmt = self::query("UPDATE " . self::ident($table) . " SET $set WHERE $w", [...array_map([self::class, 'normalize'], array_values($data)), ...$wp]);
        return $stmt->rowCount();
    }

    public static function delete(string $table, array $where): int
    {
        [$w, $wp] = self::whereClause($where);
        return self::query('DELETE FROM ' . self::ident($table) . " WHERE $w", $wp)->rowCount();
    }

    private static function whereClause(array $where): array
    {
        if (!$where) {
            throw new \InvalidArgumentException('Refusing to run UPDATE/DELETE without a WHERE clause.');
        }
        $parts = [];
        $params = [];
        foreach ($where as $col => $val) {
            if ($val === null) {
                $parts[] = self::ident($col) . ' IS NULL';
            } else {
                $parts[] = self::ident($col) . ' = ?';
                $params[] = $val;
            }
        }
        return [implode(' AND ', $parts), $params];
    }

    public static function normalize(mixed $v): mixed
    {
        if (is_array($v)) {
            return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($v instanceof \DateTimeInterface) {
            return $v->format('Y-m-d H:i:s');
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        return $v;
    }

    /** Validate & quote an identifier (supports table.column and "col AS alias" is NOT allowed). */
    public static function ident(string $name): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/', $name)) {
            throw new \InvalidArgumentException("Invalid identifier: $name");
        }
        return implode('.', array_map(fn ($p) => "`$p`", explode('.', $name)));
    }

    /** @var callable[] side effects waiting for the outermost DB::transaction() to commit */
    private static array $afterCommit = [];

    public static function transaction(callable $fn): mixed
    {
        $pdo = self::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            self::$afterCommit = [];
            throw $e;
        }
        $callbacks = self::$afterCommit;
        self::$afterCommit = [];
        foreach ($callbacks as $cb) {
            $cb();
        }
        return $result;
    }

    /**
     * Runs $fn once the current transaction has committed (immediately when none is open). Use it for side
     * effects that must not happen if the data is rolled back: automations, emails, outgoing webhooks.
     */
    public static function afterCommit(callable $fn): void
    {
        if (self::pdo()->inTransaction()) {
            self::$afterCommit[] = $fn;
            return;
        }
        $fn();
    }

    public static function table(string $table, ?string $alias = null): QueryBuilder
    {
        return new QueryBuilder($table, $alias);
    }

    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }
}
