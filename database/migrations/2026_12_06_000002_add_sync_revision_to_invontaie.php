<?php

use App\Support\SchemaInspector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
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
 */
return new class extends Migration
{
    private const UUID_INDEX = 'invontaie_inv_uuid_index';

    public function up(): void
    {
        if (!Schema::hasTable('invontaie')) {
            return;
        }

        Schema::table('invontaie', function (Blueprint $table) {
            if (!Schema::hasColumn('invontaie', 'inv_qte')) {
                // NULL (unknown), never 0: a 0 would look like a real count.
                $table->double('inv_qte')->nullable();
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

        // The unique business-identity index is added by its own migration
        // (2026_12_07_000004), which never fails and never deletes or merges
        // rows: see docs/SYNC_PROTOCOL.md, "Duplicate lines".
    }

    public function down(): void
    {
        if (!Schema::hasTable('invontaie')) {
            return;
        }
        if ($this->indexExists(self::UUID_INDEX)) {
            Schema::table('invontaie', function (Blueprint $table) {
                $table->dropIndex(self::UUID_INDEX);
            });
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
        return SchemaInspector::indexExists('invontaie', $name);
    }
};
