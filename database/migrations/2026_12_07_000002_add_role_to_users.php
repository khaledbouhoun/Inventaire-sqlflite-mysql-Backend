<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee role. Every existing user becomes an "employee"; administrators
 * are designated explicitly with `php artisan inventory:set-role <name> admin`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'usr_role')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('usr_role', 20)->default('employee');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'usr_role')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('usr_role');
            });
        }
    }
};
