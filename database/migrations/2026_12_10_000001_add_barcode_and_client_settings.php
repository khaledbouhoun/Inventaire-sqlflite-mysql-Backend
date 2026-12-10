<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Barcode client mode.
 *
 *  - products.prd_barcode: the barcode already printed on the product,
 *    imported from the CSV (column chosen in the Windows import). Nullable,
 *    indexed (the phones look products up by it). Existing rows keep NULL.
 *  - app_settings: key/value settings shared by every client. First key:
 *    client_mode = "qr" (default, employees generate QR labels) or
 *    "barcode" (no QR generation; products are scanned by their barcode).
 *
 * Additive only: no existing column or row is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('products') && !Schema::hasColumn('products', 'prd_barcode')) {
            Schema::table('products', function (Blueprint $table) {
                $table->string('prd_barcode', 191)->nullable();
                $table->index('prd_barcode', 'products_prd_barcode_index');
            });
        }

        if (!Schema::hasTable('app_settings')) {
            Schema::create('app_settings', function (Blueprint $table) {
                $table->string('setting_key', 64)->primary();
                $table->text('setting_value')->nullable();
                $table->timestamp('updated_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'prd_barcode')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropIndex('products_prd_barcode_index');
                $table->dropColumn('prd_barcode');
            });
        }
    }
};
