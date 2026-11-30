<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The `pointage` table existed in production before it had a migration.
 * The hasTable() guard keeps this migration safe to run on those databases.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pointage')) {
            return;
        }

        Schema::create('pointage', function (Blueprint $table) {
            $table->id('pntg_no');
            $table->string('pntg_nom');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pointage');
    }
};
