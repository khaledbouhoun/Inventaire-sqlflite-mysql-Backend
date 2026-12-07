<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Server change numbers for the inventory feed.
 *
 * next() must run inside the transaction that writes the line. Incrementing
 * the single counter row locks it until that transaction ends, so change
 * numbers become visible in increasing order: a phone that has read every
 * change up to N can never later find a committed change below N. That is
 * what makes "cursor = highest number received" safe.
 *
 * Lock order everywhere: the inventory line first, then this counter.
 */
class SyncSequence
{
    public const INVENTORY = 'invontaie';

    public static function next(string $name = self::INVENTORY): int
    {
        if (DB::transactionLevel() === 0) {
            throw new RuntimeException('SyncSequence::next() must run inside the writing transaction.');
        }
        $updated = DB::table('sync_sequences')->where('name', $name)->increment('value');
        if ($updated === 0) {
            // Counter row missing (should be created by the migration).
            DB::table('sync_sequences')->insertOrIgnore(['name' => $name, 'value' => 0]);
            DB::table('sync_sequences')->where('name', $name)->increment('value');
        }
        return (int) DB::table('sync_sequences')->where('name', $name)->value('value');
    }
}
