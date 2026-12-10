<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deletions of QR records made through the API (see the gestqr_deletions
 * migration). Phones use them to tell an administrator's deletion (remove
 * the local copy) from a row that vanished without trace (send it again).
 */
class GestQrTombstones
{
    private static ?bool $available = null;

    /** False until the migration ran (the API keeps working without it). */
    public static function available(): bool
    {
        return self::$available ??= Schema::hasTable('gestqr_deletions');
    }

    /** For tests that recreate the schema. */
    public static function reset(): void
    {
        self::$available = null;
    }

    public static function record(int $lemp, int $usr, string $prd, ?int $by = null): void
    {
        if (!self::available()) {
            return;
        }
        DB::table('gestqr_deletions')->updateOrInsert(
            ['gqd_lemp_no' => $lemp, 'gqd_usr_no' => $usr, 'gqd_prd_no' => $prd],
            ['gqd_deleted_at' => now(), 'gqd_deleted_by' => $by],
        );
    }

    public static function clear(int $lemp, int $usr, string $prd): void
    {
        if (!self::available()) {
            return;
        }
        DB::table('gestqr_deletions')
            ->where('gqd_lemp_no', $lemp)
            ->where('gqd_usr_no', $usr)
            ->where('gqd_prd_no', $prd)
            ->delete();
    }

    /** Product numbers deleted for (emplacement, user). */
    public static function productsFor(int $lemp, int $usr): array
    {
        if (!self::available()) {
            return [];
        }
        return DB::table('gestqr_deletions')
            ->where('gqd_lemp_no', $lemp)
            ->where('gqd_usr_no', $usr)
            ->pluck('gqd_prd_no')
            ->map(fn ($p) => (string) $p)
            ->all();
    }
}
