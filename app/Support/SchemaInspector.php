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

    /**
     * MySQL/MariaDB column definition (information_schema.columns), or null
     * on other drivers / when the column does not exist.
     *
     * @return array{data_type:string,column_type:string,character_set:?string,collation:?string,nullable:bool,max_length:?int}|null
     */
    public static function mysqlColumn(string $table, string $column): ?array
    {
        $driver = DB::connection()->getDriverName();
        if ($driver !== 'mysql' && $driver !== 'mariadb') {
            return null;
        }
        $row = DB::selectOne(
            'SELECT DATA_TYPE, COLUMN_TYPE, CHARACTER_SET_NAME, COLLATION_NAME, IS_NULLABLE, CHARACTER_MAXIMUM_LENGTH
             FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
            [$table, $column]
        );
        if (!$row) {
            return null;
        }
        $row = array_change_key_case((array) $row, CASE_UPPER);
        return [
            'data_type' => strtolower((string) $row['DATA_TYPE']),
            'column_type' => strtolower((string) $row['COLUMN_TYPE']),
            'character_set' => $row['CHARACTER_SET_NAME'],
            'collation' => $row['COLLATION_NAME'],
            'nullable' => $row['IS_NULLABLE'] === 'YES',
            'max_length' => $row['CHARACTER_MAXIMUM_LENGTH'] === null ? null : (int) $row['CHARACTER_MAXIMUM_LENGTH'],
        ];
    }

    /** Names of the MySQL/MariaDB indexes that include this column. */
    public static function mysqlIndexesOn(string $table, string $column): array
    {
        $driver = DB::connection()->getDriverName();
        if ($driver !== 'mysql' && $driver !== 'mariadb') {
            return [];
        }
        return array_map(
            fn ($r) => (array) $r,
            DB::select(
                'SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, SUB_PART AS sub_part
                 FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
                [$table, $column]
            )
        );
    }
}
