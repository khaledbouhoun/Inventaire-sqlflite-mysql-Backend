<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Driver-aware schema checks used by migrations and maintenance commands. */
class SchemaInspector
{
    public static function indexExists(string $table, string $name): bool
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql' || $driver === 'mariadb') {
            return !empty(DB::select(
                'SELECT 1 FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
                [$table, $name]
            ));
        }
        if ($driver === 'sqlite') {
            return !empty(DB::select(
                "SELECT 1 FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND name = ? LIMIT 1",
                [$table, $name]
            ));
        }
        return false;
    }
}
