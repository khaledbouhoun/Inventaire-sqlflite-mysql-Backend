<?php

namespace App\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The unique (lemp, pntg, usr, prd) index on invontaie. */
class InventoryIdentityIndex
{
    public const NAME = 'invontaie_identity_unique';
    public const COLUMNS = ['inv_lemp_no', 'inv_pntg_no', 'inv_usr_no', 'inv_prd_no'];

    public const CREATED = 'created';
    public const ALREADY_PRESENT = 'already_present';
    public const SKIPPED_DUPLICATES = 'skipped_duplicates';
    public const NO_TABLE = 'no_table';

    public static function ensure(): string
    {
        if (!Schema::hasTable('invontaie')) {
            return self::NO_TABLE;
        }
        if (SchemaInspector::indexExists('invontaie', self::NAME)) {
            return self::ALREADY_PRESENT;
        }
        if (self::duplicateGroups(1)->isNotEmpty()) {
            return self::SKIPPED_DUPLICATES;
        }
        Schema::table('invontaie', function (Blueprint $table) {
            $table->unique(self::COLUMNS, self::NAME);
        });
        return self::CREATED;
    }

    public static function drop(): void
    {
        if (Schema::hasTable('invontaie') && SchemaInspector::indexExists('invontaie', self::NAME)) {
            Schema::table('invontaie', function (Blueprint $table) {
                $table->dropUnique(self::NAME);
            });
        }
    }

    /** Identities present more than once, with their row count. */
    public static function duplicateGroups(?int $limit = null): Collection
    {
        $q = DB::table('invontaie')
            ->select(array_merge(self::COLUMNS, [DB::raw('COUNT(*) as n')]))
            ->groupBy(self::COLUMNS)
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('inv_usr_no')->orderBy('inv_prd_no');
        if ($limit !== null) {
            $q->limit($limit);
        }
        return $q->get();
    }
}
