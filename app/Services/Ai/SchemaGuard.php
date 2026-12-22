<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Schema;

/**
 * Per-process cached Schema::hasTable / Schema::hasColumn helper so code
 * deployed ahead of pending migrations degrades safely (feature treated as
 * off) instead of throwing HTTP 500.
 */
class SchemaGuard
{
    /** @var array<string, bool> */
    private static array $tables = [];

    /** @var array<string, bool> */
    private static array $columns = [];

    public static function hasTable(string $table): bool
    {
        if (! array_key_exists($table, self::$tables)) {
            try {
                self::$tables[$table] = Schema::hasTable($table);
            } catch (\Throwable) {
                self::$tables[$table] = false;
            }
        }

        return self::$tables[$table];
    }

    public static function hasColumn(string $table, string $column): bool
    {
        $key = $table.'.'.$column;
        if (! array_key_exists($key, self::$columns)) {
            if (! self::hasTable($table)) {
                self::$columns[$key] = false;
            } else {
                try {
                    self::$columns[$key] = Schema::hasColumn($table, $column);
                } catch (\Throwable) {
                    self::$columns[$key] = false;
                }
            }
        }

        return self::$columns[$key];
    }

    /** Reset cached checks (used in tests or after migrations run in-process). */
    public static function reset(): void
    {
        self::$tables = [];
        self::$columns = [];
    }
}
