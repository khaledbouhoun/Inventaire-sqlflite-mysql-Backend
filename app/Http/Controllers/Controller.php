<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    /** Request served under the legacy (shared key only) transition mode. */
    protected function isLegacy(Request $request): bool
    {
        return $request->attributes->get('legacy_client') === true;
    }

    /** The authenticated employee (null for legacy requests). */
    protected function actor(Request $request): ?User
    {
        return $this->isLegacy($request) ? null : $request->user();
    }

    protected function actorIsAdmin(Request $request): bool
    {
        return (bool) $this->actor($request)?->isAdmin();
    }

    /**
     * May the caller see / write data of employee $usrNo?
     * Legacy requests keep their former access during the transition.
     */
    protected function mayAccessEmployee(Request $request, $usrNo): bool
    {
        if ($this->isLegacy($request)) {
            return true;
        }
        $actor = $this->actor($request);
        return $actor !== null && ($actor->isAdmin() || (int) $actor->getKey() === (int) $usrNo);
    }

    /**
     * Barcode client mode: employees may not generate QR labels.
     * 422 (not 403) on purpose: installed phones treat any other 403 as a
     * rejected session and stop syncing; a 422 only marks that one QR
     * record as refused ("À vérifier") and the inventory keeps syncing.
     */
    protected function qrGenerationDisabled(): JsonResponse
    {
        $message = 'QR generation is turned off for this client (barcode mode).';
        return response()->json([
            'status' => 'error',
            'code' => 'qr_generation_disabled',
            'message' => $message,
            'errors' => ['client_mode' => [$message]],
        ], 422);
    }

    protected function forbiddenEmployee(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'forbidden_employee',
            'message' => 'These records belong to another employee.',
        ], 403);
    }

    /**
     * Deleting a product, emplacement or round that inventory lines or QR
     * records still use would orphan the lines (they then synchronized with
     * an empty identity and were dropped from the phones) or cascade-delete
     * the employees' QR records. Such deletions are refused (409 in_use)
     * until the references are dealt with explicitly. Deleted inventory
     * lines (tombstones) do not count.
     *
     * @param array<string,string> $references table => column
     */
    protected function refusalIfInUse(string $what, array $references, $value)
    {
        $counts = [];
        foreach ($references as $table => $column) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($table) || !\Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
                continue;
            }
            $q = \Illuminate\Support\Facades\DB::table($table)->where($column, $value);
            if ($table === 'invontaie' && \Illuminate\Support\Facades\Schema::hasColumn('invontaie', 'inv_deleted_at')) {
                $q->whereNull('inv_deleted_at');
            }
            $n = $q->count();
            if ($n > 0) {
                $counts[$table] = $n;
            }
        }
        if ($counts === []) {
            return null;
        }
        $labels = ['invontaie' => 'inventory line(s)', 'gestqr' => 'QR record(s)', 'users' => 'user(s)'];
        $parts = array_map(fn ($t) => $counts[$t] . ' ' . $labels[$t], array_keys($counts));
        return response()->json([
            'status' => 'error',
            'code' => 'in_use',
            'message' => "This {$what} is still used by " . implode(', ', $parts) . '. Nothing was deleted.',
            'usage' => $counts,
        ], 409);
    }
}
