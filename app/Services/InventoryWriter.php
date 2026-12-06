<?php

namespace App\Services;

use App\Models\Invontaie;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Applies one inventory upload (POST /api/invontaies) under the conflict
 * policy documented in docs/SYNC_PROTOCOL.md:
 *
 *  - identity: (inv_lemp_no, inv_pntg_no, inv_usr_no, inv_prd_no);
 *  - the server owns the revision `inv_rev`; device clocks never decide;
 *  - a revision-aware client sends inv_uuid + inv_client_rev (+ base_rev);
 *  - legacy clients (no inv_uuid) may only write lines that no up-to-date
 *    client wrote and no administrator corrected.
 *
 * The decision runs in a transaction holding a row lock; deadlocks and lock
 * timeouts are retried (inventory.write_attempts) before being reported to
 * the caller as busy (HTTP 503 + Retry-After).
 */
class InventoryWriter
{
    use DetectsConcurrencyErrors;

    public const CREATED = 'created';
    public const UPDATED = 'updated';
    public const REPLAYED = 'replayed';
    public const CONFLICT = 'conflict';
    public const CORRECTION_PROTECTED = 'correction_protected';
    public const UPGRADE_REQUIRED = 'upgrade_required';

    /**
     * @return array{0: string, 1: Invontaie}
     * @throws QueryException when the database stays busy (see isBusy())
     */
    public function apply(array $v): array
    {
        try {
            return $this->transaction($v);
        } catch (QueryException $e) {
            // Unique identity index hit by a concurrent create: the line now
            // exists, so evaluate the request again against it (once).
            if (!$this->isUniqueViolation($e)) {
                throw $e;
            }
            return $this->transaction($v);
        }
    }

    /** The database could not take the lock even after the retries. */
    public function isBusy(\Throwable $e): bool
    {
        return $this->causedByConcurrencyError($e);
    }

    protected function transaction(array $v): array
    {
        $attempts = max(1, (int) config('inventory.write_attempts', 3));
        return DB::transaction(fn () => $this->decide($v), $attempts);
    }

    /** Current line of this identity, locked until the transaction ends. */
    protected function lockLine(array $identity): ?Invontaie
    {
        return Invontaie::where($identity)->orderByDesc('inv_no')->lockForUpdate()->first();
    }

    protected function decide(array $v): array
    {
        $identity = [
            'inv_lemp_no' => (int) $v['inv_lemp_no'],
            'inv_pntg_no' => (int) $v['inv_pntg_no'],
            'inv_usr_no' => (int) $v['inv_usr_no'],
            'inv_prd_no' => (string) $v['inv_prd_no'],
        ];
        $uuid = $v['inv_uuid'] ?? null;
        $revisionAware = $uuid !== null && $uuid !== '';
        $clientRev = $revisionAware ? (int) $v['inv_client_rev'] : null;

        $existing = $this->lockLine($identity);

        $values = [
            'inv_exp' => $v['inv_exp'],
            'inv_qte' => (float) $v['inv_qte'],
            'inv_uuid' => $revisionAware ? $uuid : null,
            'inv_client_rev' => $clientRev,
            'inv_updated_at' => now(),
        ];

        if (!$existing) {
            $line = Invontaie::create($identity + $values + [
                'inv_date' => $v['inv_date'] ?? now(),
                'inv_rev' => 1,
            ]);
            return [self::CREATED, $line->fresh()];
        }

        $currentRev = (int) ($existing->inv_rev ?? 1);

        if ($revisionAware) {
            $sameWriter = $existing->inv_uuid !== null && hash_equals((string) $existing->inv_uuid, (string) $uuid);
            if ($sameWriter) {
                $applied = $existing->inv_client_rev;
                if ($applied !== null && $clientRev <= (int) $applied) {
                    // Retry of a write already applied (lost response), or an
                    // older edit arriving late: nothing changes.
                    return [self::REPLAYED, $existing];
                }
            } else {
                $baseRev = $v['base_rev'] ?? null;
                if ($baseRev === null || (int) $baseRev !== $currentRev) {
                    return [self::CONFLICT, $existing];
                }
            }
        } elseif ($existing->inv_corrected_at !== null) {
            // A legacy client cannot prove it saw the administrator's correction.
            return [self::CORRECTION_PROTECTED, $existing];
        } elseif ($existing->inv_uuid !== null) {
            // Written by an up-to-date client: a legacy client cannot prove it
            // saw that revision.
            return [self::UPGRADE_REQUIRED, $existing];
        }

        $existing->fill($values + ['inv_rev' => $currentRev + 1]);
        $existing->save();
        return [self::UPDATED, $existing->fresh()];
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        $driverCode = $e->errorInfo[1] ?? null;
        // 23000 is shared with other integrity errors: require MySQL 1062 /
        // SQLite UNIQUE when the driver code is available.
        if ($sqlState === '23505') {
            return true;
        }
        if ($sqlState === '23000') {
            return $driverCode === null || (int) $driverCode === 1062 || (int) $driverCode === 19 || (int) $driverCode === 2067;
        }
        return false;
    }
}
