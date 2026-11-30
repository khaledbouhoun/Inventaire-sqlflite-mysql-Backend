<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The `invontaie` table existed in production before it had a migration
 * (it was previously shipped as a phpMyAdmin dump). The hasTable() guard
 * keeps this migration safe to run on those databases.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invontaie')) {
            return;
        }

        Schema::create('invontaie', function (Blueprint $table) {
            $table->id('inv_no');
            $table->unsignedBigInteger('inv_lemp_no');
            $table->unsignedBigInteger('inv_pntg_no');
            $table->unsignedBigInteger('inv_usr_no');
            $table->string('inv_prd_no');
            $table->string('inv_exp');
            $table->decimal('inv_qte', 10, 2)->default(0);
            $table->dateTime('inv_date')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invontaie');
    }
};
