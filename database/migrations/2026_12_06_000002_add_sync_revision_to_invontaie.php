<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the server-managed concurrency columns used by the offline sync
 * protocol (see docs/SYNC_PROTOCOL.md):
 *
 *  - inv_rev         server revision, incremented on every accepted write
 *  - inv_uuid        client-generated id of the local record that wrote last
 *  - inv_client_rev  that record's local edit counter (idempotent retries)
 *  - inv_updated_at  server time of the last accepted write (audit only)
 *
 * Purely additive: existing rows keep their data and start at inv_rev = 1.
 * The unique business-identity index is only added when the table holds no
 * duplicates; otherwise it is skipped and logged (no row is ever deleted).
 */
return new class extends Migration
{
    private const IDENTITY_INDEX = 'invontaie_identity_unique';
    private const UUID_INDEX = 'invontaie_inv_uuid_index';

    public function up(): void
    {
        if (!Schema::hasTable('invontaie')) {
            return;
        }

        Schema::table('invontaie', function (Blueprint $table) {
            if (!Schema::hasColumn('invontaie', 'inv_qte')) {
                $table->double('inv_qte')->default(0);
            }
            if (!Schema::hasColumn('invontaie', 'inv_rev')) {
                $table->unsignedInteger('inv_rev')->default(1);
            }
            if (!Schema::hasColumn('invontaie', 'inv_uuid')) {
                $table->string('inv_uuid', 64)->nullable();
            }
            if (!Schema::hasColumn('invontaie', 'inv_client_rev')) {
                $table->unsignedInteger('inv_client_rev')->nullable();
            }
            if (!Schema::hasColumn('invontaie', 'inv_updated_at')) {
                $table->dateTime('inv_updated_at')->nullable();
            }
        });

        if (!$this->indexExists(self::UUID_INDEX)) {
            Schema::table('invontaie', function (Blueprint $table) {
                $table->index('inv_uuid', self::UUID_INDEX);
            });
        }

        if (!$this->indexExists(self::IDENTITY_INDEX)) {
            $duplicates = DB::table('invontaie')
                ->select('inv_lemp_no', 'inv_pntg_no', 'inv_usr_no', 'inv_prd_no')
                ->groupBy('inv_lemp_no', 'inv_pntg_no', 'inv_usr_no', 'inv_prd_no')
                ->havingRaw('COUNT(*) > 1')
                ->limit(1)
                ->get();

            if ($duplicates->isEmpty()) {
                Schema::table('invontaie', function (Blueprint $table) {
                    $table->unique(
                        ['inv_lemp_no', 'inv_pntg_no', 'inv_usr_no', 'inv_prd_no'],
                        self::IDENTITY_INDEX
                    );
                });
            } else {
                Log::warning(
                    'invontaie: duplicate (lemp, pntg, usr, prd) rows found; unique index '
                    . self::IDENTITY_INDEX . ' was NOT created. Merge the duplicates manually, '
                    . 'then re-run this migration (rollback + migrate) to add it.'
                );
            }
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('invontaie')) {
            return;
        }
        foreach ([self::IDENTITY_INDEX, self::UUID_INDEX] as $index) {
            if ($this->indexExists($index)) {
                Schema::table('invontaie', function (Blueprint $table) use ($index) {
                    $table->dropIndex($index);
                });
            }
        }
        $columns = array_values(array_filter(
            ['inv_rev', 'inv_uuid', 'inv_client_rev', 'inv_updated_at'],
            fn ($c) => Schema::hasColumn('invontaie', $c)
        ));
        if ($columns) {
            Schema::table('invontaie', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }

    private function indexExists(string $name): bool
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'mysql' || $driver === 'mariadb') {
            return !empty(DB::select(
                'SELECT 1 FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ? LIMIT 1',
                ['invontaie', $name]
            ));
        }
        if ($driver === 'sqlite') {
            return !empty(DB::select(
                "SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = ? LIMIT 1",
                [$name]
            ));
        }
        return false;
    }
};
