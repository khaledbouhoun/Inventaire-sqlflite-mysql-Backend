<?php

use App\Support\SchemaInspector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * products.prd_qr must hold the full QR payload written by the mobile app,
 * "<prd_no> / <designation>", which exceeds 255 characters for long French
 * designations (production error SQLSTATE[22001] "Data too long for column
 * 'prd_qr'"). The schema in Git always declared TEXT; the production column
 * was created differently (VARCHAR), so it is widened here.
 *
 * Safety:
 *  - widening only (VARCHAR/TINYTEXT -> TEXT, latin1/utf8 -> utf8mb4): every
 *    existing value is kept as it is read today;
 *  - every check runs BEFORE any change (MySQL DDL is not transactional);
 *  - an index on prd_qr would make the ALTER fail: the migration then stops
 *    with a message and changes nothing (the operator decides);
 *  - nothing to do when the column is already TEXT/MEDIUMTEXT/LONGTEXT in
 *    utf8mb4 (fresh installs);
 *  - down() is intentionally empty: narrowing could truncate data.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('products') || !Schema::hasColumn('products', 'prd_qr')) {
            return;
        }
        $col = SchemaInspector::mysqlColumn('products', 'prd_qr');
        if ($col === null) {
            return; // SQLite (tests): TEXT already, no length limit.
        }

        $wideEnough = in_array($col['data_type'], ['text', 'mediumtext', 'longtext'], true);
        $utf8mb4 = $col['character_set'] === 'utf8mb4';
        if ($wideEnough && $utf8mb4) {
            return;
        }

        $indexes = SchemaInspector::mysqlIndexesOn('products', 'prd_qr');
        if (!empty($indexes)) {
            $names = implode(', ', array_map(fn ($i) => $i['name'], $indexes));
            throw new RuntimeException(
                "products.prd_qr is used by index(es) [{$names}]: converting it to TEXT needs a decision "
                . '(drop the index or give it a prefix length). Nothing was changed. See docs/PRODUCTS_ENCODING.md.'
            );
        }

        $type = $wideEnough ? strtoupper($col['data_type']) : 'TEXT';
        DB::statement(
            "ALTER TABLE `products` MODIFY `prd_qr` {$type} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL"
        );
        Log::info('products.prd_qr widened', ['from' => $col['column_type'] . ' ' . $col['character_set'], 'to' => $type . ' utf8mb4']);
    }

    public function down(): void
    {
        // Intentionally empty: narrowing prd_qr back could truncate data.
    }
};
