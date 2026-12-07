<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Remote deletions and the change feed (docs/SYNC_PROTOCOL.md, "Deletions").
 *
 *  - invontaie.inv_deleted_at / inv_deleted_by: a deleted line becomes a
 *    tombstone instead of disappearing, so every phone can learn about the
 *    deletion and an outdated copy cannot recreate it silently;
 *  - invontaie.inv_seq + table sync_sequences: a server-assigned, strictly
 *    increasing change number used as the phones' sync cursor.
 *
 * Additive only: no row is removed or changed except inv_seq, which is set
 * once on existing rows (inv_seq = inv_no, so the feed starts complete).
 * down() is intentionally empty: dropping the tombstones would let deleted
 * lines come back.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('invontaie')) {
            return;
        }

        Schema::table('invontaie', function (Blueprint $table) {
            if (!Schema::hasColumn('invontaie', 'inv_deleted_at')) {
                $table->timestamp('inv_deleted_at')->nullable();
            }
            if (!Schema::hasColumn('invontaie', 'inv_deleted_by')) {
                $table->unsignedBigInteger('inv_deleted_by')->nullable();
            }
            if (!Schema::hasColumn('invontaie', 'inv_seq')) {
                $table->unsignedBigInteger('inv_seq')->nullable();
            }
        });

        if (!Schema::hasTable('sync_sequences')) {
            Schema::create('sync_sequences', function (Blueprint $table) {
                $table->string('name', 64)->primary();
                $table->unsignedBigInteger('value')->default(0);
            });
        }

        DB::transaction(function () {
            // Existing lines enter the feed in their creation order.
            DB::table('invontaie')->whereNull('inv_seq')->update(['inv_seq' => DB::raw('inv_no')]);
            $max = (int) DB::table('invontaie')->max('inv_seq');
            $row = DB::table('sync_sequences')->where('name', 'invontaie')->first();
            if (!$row) {
                DB::table('sync_sequences')->insert(['name' => 'invontaie', 'value' => $max]);
            } elseif ((int) $row->value < $max) {
                DB::table('sync_sequences')->where('name', 'invontaie')->update(['value' => $max]);
            }
        });

        $index = 'invontaie_usr_seq_index';
        if (!\App\Support\SchemaInspector::indexExists('invontaie', $index)) {
            Schema::table('invontaie', fn (Blueprint $t) => $t->index(['inv_usr_no', 'inv_seq'], $index));
        }
        $index = 'invontaie_seq_index';
        if (!\App\Support\SchemaInspector::indexExists('invontaie', $index)) {
            Schema::table('invontaie', fn (Blueprint $t) => $t->index(['inv_seq'], $index));
        }
    }

    public function down(): void
    {
        // Intentionally empty (see above).
    }
};
