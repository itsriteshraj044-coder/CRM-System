<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Small fluent SELECT builder with prepared parameters.
 * Column names passed to where()/orderBy() are validated through DB::ident().
 * Use whereRaw() only with developer-written SQL fragments, never user input.
 */
final class QueryBuilder
{
    private array $selects = ['*'];
    private array $joins = [];
    private array $wheres = [];
    private array $params = [];
    private array $orders = [];
    private array $groups = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private const OPS = ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE'];

    public function __construct(private string $table, private ?string $alias = null)
    {
    }

    public function select(string ...$cols): self
    {
        $this->selects = $cols;
        return $this;
    }

    public function join(string $sql): self
    {
        $this->joins[] = $sql;
        return $this;
    }

    public function where(string $col, mixed $op, mixed $value = null): self
    {
        if (func_num_args() === 2) {
            $value = $op;
            $op = '=';
        }
        $op = strtoupper((string) $op);
        if (!in_array($op, self::OPS, true)) {
            throw new \InvalidArgumentException("Invalid operator $op");
        }
        if ($value === null) {
            $this->wheres[] = DB::ident($col) . ($op === '=' ? ' IS NULL' : ' IS NOT NULL');
            return $this;
        }
        $this->wheres[] = DB::ident($col) . " $op ?";
        $this->params[] = DB::normalize($value);
        return $this;
    }

    public function whereIn(string $col, array $values): self
    {
        if (!$values) {
            $this->wheres[] = '1 = 0';
            return $this;
        }
        $this->wheres[] = DB::ident($col) . ' IN (' . implode(',', array_fill(0, count($values), '?')) . ')';
        array_push($this->params, ...array_values($values));
        return $this;
    }

    public function whereNull(string $col): self
    {
        $this->wheres[] = DB::ident($col) . ' IS NULL';
        return $this;
    }

    public function whereNotNull(string $col): self
    {
        $this->wheres[] = DB::ident($col) . ' IS NOT NULL';
        return $this;
    }

    public function whereRaw(string $sql, array $params = []): self
    {
        $this->wheres[] = "($sql)";
        array_push($this->params, ...$params);
        return $this;
    }

    /** Search across several columns with LIKE %term%. */
    public function search(array $cols, ?string $term): self
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $this;
        }
        $like = '%' . addcslashes($term, '%_\\') . '%';
        $parts = [];
        foreach ($cols as $c) {
            $parts[] = DB::ident($c) . ' LIKE ?';
            $this->params[] = $like;
        }
        $this->wheres[] = '(' . implode(' OR ', $parts) . ')';
        return $this;
    }

    public function orderBy(string $col, string $dir = 'ASC'): self
    {
        $dir = strtoupper($dir) === 'DESC' ? 'DESC' : 'ASC';
        $this->orders[] = DB::ident($col) . " $dir";
        return $this;
    }

    public function orderByRaw(string $sql): self
    {
        $this->orders[] = $sql;
        return $this;
    }

    public function groupBy(string $sql): self
    {
        $this->groups[] = $sql;
        return $this;
    }

    public function limit(int $n): self
    {
        $this->limit = max(0, $n);
        return $this;
    }

    public function offset(int $n): self
    {
        $this->offset = max(0, $n);
        return $this;
    }

    private function from(): string
    {
        return DB::ident($this->table) . ($this->alias ? ' ' . DB::ident($this->alias) : '');
    }

    private function whereSql(): string
    {
        return $this->wheres ? ' WHERE ' . implode(' AND ', $this->wheres) : '';
    }

    public function toSql(): string
    {
        $sql = 'SELECT ' . implode(', ', $this->selects) . ' FROM ' . $this->from();
        if ($this->joins) {
            $sql .= ' ' . implode(' ', $this->joins);
        }
        $sql .= $this->whereSql();
        if ($this->groups) {
            $sql .= ' GROUP BY ' . implode(', ', $this->groups);
        }
        if ($this->orders) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orders);
        }
        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;
            if ($this->offset !== null) {
                $sql .= ' OFFSET ' . $this->offset;
            }
        }
        return $sql;
    }

    public function params(): array
    {
        return $this->params;
    }

    public function get(): array
    {
        return DB::select($this->toSql(), $this->params);
    }

    public function first(): ?array
    {
        $clone = clone $this;
        $clone->limit = 1;
        return DB::first($clone->toSql(), $clone->params);
    }

    public function value(string $col): mixed
    {
        $row = (clone $this)->select(DB::ident($col))->first();
        return $row ? array_values($row)[0] : null;
    }

    public function pluck(string $col): array
    {
        return DB::column((clone $this)->select(DB::ident($col))->toSql(), $this->params);
    }

    public function count(): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $this->from() . ($this->joins ? ' ' . implode(' ', $this->joins) : '') . $this->whereSql();
        if ($this->groups) {
            $sql = 'SELECT COUNT(*) FROM (SELECT 1 FROM ' . $this->from() . ($this->joins ? ' ' . implode(' ', $this->joins) : '') . $this->whereSql() . ' GROUP BY ' . implode(', ', $this->groups) . ') t';
        }
        return (int) DB::value($sql, $this->params);
    }

    public function exists(): bool
    {
        return $this->first() !== null;
    }

    /** @return array{data: array, total: int, page: int, per_page: int, pages: int} */
    public function paginate(int $page, int $perPage = 25): array
    {
        $perPage = max(1, min(200, $perPage));
        $total = $this->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $data = (clone $this)->limit($perPage)->offset(($page - 1) * $perPage)->get();
        return compact('data', 'total', 'page', 'pages') + ['per_page' => $perPage];
    }

    /** DELETE using the current WHERE clauses (requires at least one). */
    public function delete(): int
    {
        if (!$this->wheres) {
            throw new \LogicException('Refusing to delete without conditions.');
        }
        return DB::query('DELETE FROM ' . DB::ident($this->table) . $this->whereSql(), $this->params)->rowCount();
    }

    /** UPDATE using the current WHERE clauses (requires at least one). */
    public function update(array $data): int
    {
        if (!$this->wheres) {
            throw new \LogicException('Refusing to update without conditions.');
        }
        $set = implode(', ', array_map(fn ($c) => DB::ident($c) . ' = ?', array_keys($data)));
        $values = array_map([DB::class, 'normalize'], array_values($data));
        return DB::query('UPDATE ' . DB::ident($this->table) . " SET $set" . $this->whereSql(), [...$values, ...$this->params])->rowCount();
    }
}
