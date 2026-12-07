<?php

use App\Support\InventoryIdentityIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Unique business identity (emplacement, round, user, product) on invontaie.
 *
 * Never fails and never deletes or merges rows. When the table already holds
 * duplicate identities the index is NOT created and a warning is logged; list
 * them with `php artisan inventory:duplicates`, decide, then create the index
 * with `php artisan inventory:identity-index`. No rollback is ever needed.
 * The API stays correct without the index (writes take a row lock).
 */
return new class extends Migration
{
    public function up(): void
    {
        $result = InventoryIdentityIndex::ensure();
        if ($result === InventoryIdentityIndex::SKIPPED_DUPLICATES) {
            Log::warning('invontaie: duplicate (lemp, pntg, usr, prd) identities exist; the unique index '
                . InventoryIdentityIndex::NAME . ' was NOT created and no row was changed. '
                . 'Run `php artisan inventory:duplicates`, then `php artisan inventory:identity-index`.');
        }
    }

    public function down(): void
    {
        InventoryIdentityIndex::drop();
    }
};
