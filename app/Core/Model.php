<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Base repository-style model. Subclasses declare $table, $fillable and whether
 * they are tenant scoped. Every query on a tenant model is automatically
 * constrained to organization_id = Tenant::id().
 */
abstract class Model
{
    protected static string $table;
    protected static bool $tenant = true;
    protected static bool $softDeletes = false;
    protected static bool $timestamps = true;
    /** @var string[] */
    protected static array $fillable = [];
    /** @var string[] columns decoded from JSON on read */
    protected static array $json = [];

    public static function table(): string
    {
        return static::$table;
    }

    public static function query(?string $alias = null): QueryBuilder
    {
        $q = new QueryBuilder(static::$table, $alias);
        $prefix = $alias ? $alias . '.' : '';
        if (static::$tenant) {
            $q->where($prefix . 'organization_id', Tenant::id());
        }
        if (static::$softDeletes) {
            $q->whereNull($prefix . 'deleted_at');
        }
        return $q;
    }

    public static function find(int|string|null $id): ?array
    {
        if ($id === null || $id === '' || (int) $id <= 0) {
            return null;
        }
        $row = static::query()->where('id', (int) $id)->first();
        return $row ? static::cast($row) : null;
    }

    public static function findOrFail(int|string|null $id): array
    {
        $row = static::find($id);
        if (!$row) {
            throw new HttpException(404, 'Record not found.');
        }
        return $row;
    }

    public static function all(string $order = 'id', string $dir = 'ASC'): array
    {
        return array_map([static::class, 'cast'], static::query()->orderBy($order, $dir)->get());
    }

    public static function where(array $conditions, ?string $order = null): array
    {
        $q = static::query();
        foreach ($conditions as $col => $val) {
            $q->where($col, $val);
        }
        if ($order) {
            $q->orderBy($order);
        }
        return array_map([static::class, 'cast'], $q->get());
    }

    public static function firstWhere(array $conditions): ?array
    {
        $q = static::query();
        foreach ($conditions as $col => $val) {
            $q->where($col, $val);
        }
        $row = $q->first();
        return $row ? static::cast($row) : null;
    }

    public static function create(array $data): int
    {
        $data = static::filter($data);
        if (static::$tenant) {
            $data['organization_id'] = Tenant::id();
        }
        if (static::$timestamps) {
            $data['created_at'] ??= DB::now();
            $data['updated_at'] ??= DB::now();
        }
        return DB::insert(static::$table, $data);
    }

    public static function update(int $id, array $data): int
    {
        $data = static::filter($data);
        if (!$data) {
            return 0;
        }
        if (static::$timestamps) {
            $data['updated_at'] = DB::now();
        }
        $where = ['id' => $id];
        if (static::$tenant) {
            $where['organization_id'] = Tenant::id();
        }
        return DB::update(static::$table, $data, $where);
    }

    public static function delete(int $id): int
    {
        $where = ['id' => $id];
        if (static::$tenant) {
            $where['organization_id'] = Tenant::id();
        }
        if (static::$softDeletes) {
            return DB::update(static::$table, ['deleted_at' => DB::now()], $where);
        }
        return DB::delete(static::$table, $where);
    }

    public static function count(array $conditions = []): int
    {
        $q = static::query();
        foreach ($conditions as $col => $val) {
            $q->where($col, $val);
        }
        return $q->count();
    }

    protected static function filter(array $data): array
    {
        if (!static::$fillable) {
            return $data;
        }
        return array_intersect_key($data, array_flip(static::$fillable));
    }

    public static function cast(array $row): array
    {
        foreach (static::$json as $col) {
            if (array_key_exists($col, $row) && is_string($row[$col])) {
                $row[$col] = json_decode($row[$col], true) ?? [];
            } elseif (array_key_exists($col, $row) && $row[$col] === null) {
                $row[$col] = [];
            }
        }
        return $row;
    }

    /** Key => label options for selects, e.g. Status::options('name'). */
    public static function options(string $label = 'name', string $order = 'name'): array
    {
        $out = [];
        foreach (static::query()->select('id', DB::ident($label))->orderBy($order)->get() as $r) {
            $out[$r['id']] = $r[$label];
        }
        return $out;
    }
}
