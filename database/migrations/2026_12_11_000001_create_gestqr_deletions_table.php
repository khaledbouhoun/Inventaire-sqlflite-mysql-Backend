<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Trace of the QR records deleted through the API (back-office).
 *
 * A QR record is deleted for good (no tombstone column on gestqr), so a
 * phone could not tell "the administrator deleted it" from "the row
 * disappeared" (manual DELETE in the database, old backup restored). This
 * table keeps one row per deleted (emplacement, user, product); it is
 * removed again when a new QR record is created for the same identity.
 *
 * Additive only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('gestqr_deletions')) {
            Schema::create('gestqr_deletions', function (Blueprint $table) {
                $table->unsignedBigInteger('gqd_lemp_no');
                $table->unsignedBigInteger('gqd_usr_no');
                $table->string('gqd_prd_no', 191);
                $table->timestamp('gqd_deleted_at')->nullable();
                $table->unsignedBigInteger('gqd_deleted_by')->nullable();
                $table->primary(['gqd_lemp_no', 'gqd_usr_no', 'gqd_prd_no'], 'gestqr_deletions_identity');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gestqr_deletions');
    }
};
