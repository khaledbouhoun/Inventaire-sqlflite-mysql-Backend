<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The `pointage` and `invontaie` tables were created by hand in production
 * (see invontaie.sql) and never had a migration. This migration only creates
 * them when they are missing (fresh installs, CI, tests). On an existing
 * database it does nothing, so it can never touch production data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('pointage')) {
            Schema::create('pointage', function (Blueprint $table) {
                $table->id('pntg_no');
                $table->string('pntg_nom');
            });
        }

        if (!Schema::hasTable('invontaie')) {
            Schema::create('invontaie', function (Blueprint $table) {
                $table->id('inv_no');
                $table->unsignedBigInteger('inv_lemp_no');
                $table->unsignedBigInteger('inv_pntg_no');
                $table->unsignedBigInteger('inv_usr_no');
                $table->string('inv_prd_no');
                $table->string('inv_exp');
                $table->double('inv_qte')->default(0);
                $table->dateTime('inv_date')->useCurrent();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: these tables may predate this migration and hold
        // production data. Dropping them on rollback would destroy it.
    }
};
