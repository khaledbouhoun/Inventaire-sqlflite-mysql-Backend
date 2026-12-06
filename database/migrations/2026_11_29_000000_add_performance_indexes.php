<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private array $indexes = [
        'invontaie' => ['inv_lemp_no', 'inv_pntg_no', 'inv_usr_no', 'inv_prd_no', 'inv_date'],
        'gestqr' => ['gqr_lemp_no', 'gqr_usr_no', 'gqr_prd_no', 'gqr_date'],
    ];

    private function indexName(string $table, string $column): string
    {
        return "{$table}_{$column}_perf_index";
    }

    /** True when some existing index already starts with this column. */
    private function columnIsIndexed(string $table, string $column): bool
    {
        $rows = DB::select(
            'SELECT 1 FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? AND seq_in_index = 1
             LIMIT 1',
            [$table, $column]
        );
        return !empty($rows);
    }

    /** information_schema is MySQL-only; skip on other drivers (e.g. SQLite tests). */
    private function isMysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    public function up(): void
    {
        if (!$this->isMysql()) {
            return;
        }
        foreach ($this->indexes as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                if (!Schema::hasColumn($table, $column) || $this->columnIsIndexed($table, $column)) {
                    continue;
                }
                $name = $this->indexName($table, $column);
                DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$name}` (`{$column}`)");
            }
        }
    }

    public function down(): void
    {
        if (!$this->isMysql()) {
            return;
        }
        foreach ($this->indexes as $table => $columns) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            foreach ($columns as $column) {
                $name = $this->indexName($table, $column);
                $exists = DB::select(
                    'SELECT 1 FROM information_schema.statistics
                     WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
                    [$table, $name]
                );
                if (!empty($exists)) {
                    DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$name}`");
                }
            }
        }
    }
};
