<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks lines corrected by an administrator, so clients that cannot prove
 * they saw the correction (legacy APKs) can never overwrite it. Additive.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('invontaie')) {
            return;
        }
        Schema::table('invontaie', function (Blueprint $table) {
            if (!Schema::hasColumn('invontaie', 'inv_corrected_at')) {
                $table->dateTime('inv_corrected_at')->nullable();
            }
            if (!Schema::hasColumn('invontaie', 'inv_corrected_by')) {
                $table->unsignedBigInteger('inv_corrected_by')->nullable();
            }
        });
    }

    public function down(): void
    {
        // Intentionally empty: dropping the marker would let legacy clients
        // overwrite administrator corrections again.
    }
};
