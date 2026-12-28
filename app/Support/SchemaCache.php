<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Schema::hasTable and hasColumn each ask the database's information schema, which is slow
 * and was being asked on every page view and every Tasks refresh. A table or column that
 * exists keeps existing, so a "yes" is remembered for ten minutes. A "no" is never
 * remembered, so a table added by a migration is seen at once.
 */
class SchemaCache
{
    public static function hasTable(string $table): bool
    {
        return self::remember("table:$table", fn () => Schema::hasTable($table));
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return self::remember("column:$table.$column", fn () => Schema::hasColumn($table, $column));
    }

    private static function remember(string $key, callable $check): bool
    {
        $key = 'schema-exists:'.$key;
        if (Cache::get($key) === true) {
            return true;
        }
        $exists = $check();
        if ($exists) {
            Cache::put($key, true, 600);
        }

        return $exists;
    }
}
