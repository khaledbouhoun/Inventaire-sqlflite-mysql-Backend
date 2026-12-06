<?php

namespace App\Http\Controllers;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use App\Models\Invontaie;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class InvontaieController extends Controller
{
    // ----------------------------
    // 1️⃣ Get all Invontaies
    // ----------------------------
    public function index(Request $request)
    {
        // Single joined query (no Eloquent hydration / eager-load round trips).
        $query = DB::table('invontaie as i')
            ->leftJoin('lemplacement as l', 'l.lemp_no', '=', 'i.inv_lemp_no')
            ->leftJoin('pointage as p', 'p.pntg_no', '=', 'i.inv_pntg_no')
            ->leftJoin('users as u', 'u.usr_no', '=', 'i.inv_usr_no')
            ->leftJoin('products as pr', 'pr.prd_no', '=', 'i.inv_prd_no')
            ->select([
                'i.inv_no',
                'l.lemp_no as inv_lemp_no',
                'l.lemp_nom as inv_lemp_nom',
                'p.pntg_no as inv_pntg_no',
                'p.pntg_nom as inv_pntg_nom',
                'u.usr_no as inv_usr_no',
                'u.usr_nom as inv_usr_nom',
                'pr.prd_no as inv_prd_no',
                'pr.prd_nom as inv_prd_nom',
                'i.inv_exp',
                'i.inv_qte',
                'i.inv_rev',
                'i.inv_date',
            ]);

        if ($request->filled('lemp_no')) {
            $query->where('i.inv_lemp_no', $request->lemp_no);
        }
        if ($request->filled('usr_no')) {
            $query->where('i.inv_usr_no', $request->usr_no);
        }
        if ($request->filled('pntg_no')) {
            $query->where('i.inv_pntg_no', $request->pntg_no);
        }
        if ($request->filled('date_from')) {
            $query->whereDate('i.inv_date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('i.inv_date', '<=', $request->date_to);
        }

        $rows = $query->get();
        // Keep the same JSON types the Eloquent models produced.
        foreach ($rows as $r) {
            $r->inv_no = (int) $r->inv_no;
            $r->inv_lemp_no = $r->inv_lemp_no === null ? null : (int) $r->inv_lemp_no;
            $r->inv_pntg_no = $r->inv_pntg_no === null ? null : (int) $r->inv_pntg_no;
            $r->inv_usr_no = $r->inv_usr_no === null ? null : (int) $r->inv_usr_no;
            $r->inv_prd_no = $r->inv_prd_no === null ? null : (string) $r->inv_prd_no;
            $r->inv_qte = $r->inv_qte === null ? null : (float) $r->inv_qte;
            $r->inv_rev = $r->inv_rev === null ? 1 : (int) $r->inv_rev;
            // Same 'Y-m-d H:i:s' format DATE_FORMAT produced, but portable (MySQL + SQLite).
            $r->inv_date = $r->inv_date === null ? null : Carbon::parse($r->inv_date)->format('Y-m-d H:i:s');
        }

        return response()->json($rows);
    }


    public function filtering(Request $request)
    {
        // 1. Get all distinct pointage IDs used in this location
        $pointageQuery = Invontaie::query();
        if ($request->filled('lemp_no')) {
            $pointageQuery->where('inv_lemp_no', $request->lemp_no);
        }
        $pointageIds = $pointageQuery->distinct()->pluck('inv_pntg_no')
            ->map(fn ($id) => (int) $id)->sort()->values();

        if ($pointageIds->isEmpty()) {
            return response()->json([]);
        }

        // 2. Build dynamic CASE WHEN for each pointage (IDs cast to int above)
        $cases = $pointageIds->map(function ($id) {
            return "SUM(CASE WHEN inv_pntg_no = {$id} THEN inv_qte ELSE 0 END) as sum_pntg_{$id}";
        })->implode(",\n");

        $selectRaw = "inv_prd_no,\n" . $cases;

        // 3. Main query
        $query = Invontaie::query()
            ->selectRaw($selectRaw)
            ->groupBy('inv_prd_no')
            ->with('product');

        if ($request->filled('lemp_no')) {
            $query->where('inv_lemp_no', $request->lemp_no);
        }

        $result = $query->get()->map(function ($item) use ($pointageIds) {
            $row = [
                'invfiltr_prd_no'  => $item->inv_prd_no,
                'invfiltr_prd_nom' => optional($item->product)->prd_nom,
            ];
            foreach ($pointageIds as $id) {
                $row["invfiltr_pntg_{$id}"] = $item->{"sum_pntg_{$id}"} ?? 0;
            }
            // Difference between first and last pointage (if at least 2 exist)
            if ($pointageIds->count() >= 2) {
                $first = $item->{"sum_pntg_{$pointageIds->first()}"} ?? 0;
                $last  = $item->{"sum_pntg_{$pointageIds->last()}"} ?? 0;
                $row['invfiltr_diff'] = abs($first - $last);
            }
            return $row;
        });

        return response()->json($result);
    }


    // ----------------------------
    // 2️⃣ Store a new Invontaie
    // ----------------------------
    //
    // Conflict policy (documented in docs/SYNC_PROTOCOL.md):
    //  * A line is identified by (inv_lemp_no, inv_pntg_no, inv_usr_no, inv_prd_no).
    //  * The server owns a revision counter `inv_rev`. Device clocks are NEVER
    //    used to decide which write wins (inv_date is informational only).
    //  * A revision-aware client sends `inv_uuid` (stable id of its local
    //    record), `inv_client_rev` (local edit counter) and `base_rev` (the
    //    server revision its edit was based on, null when it never saw one).
    //      - no line yet                          -> created (201)
    //      - last writer is the same inv_uuid     -> newer client_rev applied,
    //                                                same/older one is a replay (200, already_applied)
    //      - otherwise base_rev == inv_rev        -> applied (200)
    //      - otherwise                            -> 409 stale_revision + current server line
    //  * Legacy APKs (no inv_uuid) keep last-write-wins on lines that were never
    //    written by a revision-aware client; on other lines they get a 409, so
    //    an old offline phone can no longer silently overwrite newer counts.
    public function store(Request $request)
    {
        $validated = $request->validate([
            'inv_lemp_no' => 'required|integer|exists:lemplacement,lemp_no',
            'inv_pntg_no' => 'required|integer|exists:pointage,pntg_no',
            'inv_usr_no' => 'required|integer|exists:users,usr_no',
            'inv_prd_no' => 'required|string|max:255|exists:products,prd_no',
            'inv_exp' => 'required|string|max:255',
            'inv_qte' => 'required|numeric',
            'inv_date' => 'nullable|date',
            'inv_uuid' => 'nullable|string|max:64',
            'inv_client_rev' => 'nullable|integer|min:1',
            'base_rev' => 'nullable|integer|min:0',
        ]);

        try {
            [$outcome, $line] = $this->applyInventoryWrite($validated);
        } catch (QueryException $e) {
            // Unique identity index hit by a concurrent create: the line now
            // exists, so evaluate the request again against it (once).
            if (!$this->isUniqueViolation($e)) {
                throw $e;
            }
            [$outcome, $line] = $this->applyInventoryWrite($validated);
        }

        $data = $this->presentLine($line);

        return match ($outcome) {
            'created' => response()->json([
                'status' => 'success',
                'code' => 'created',
                'message' => 'Invontaie created successfully',
                'data' => $data,
            ], 201),
            'updated' => response()->json([
                'status' => 'success',
                'code' => 'updated',
                'message' => 'Invontaie updated successfully',
                'data' => $data,
            ], 200),
            'replayed' => response()->json([
                'status' => 'success',
                'code' => 'already_applied',
                'message' => 'This change was already applied',
                'data' => $data,
            ], 200),
            default => response()->json([
                'status' => 'error',
                'code' => 'stale_revision',
                'message' => 'A newer version of this inventory line exists on the server.',
                'data' => $data,
            ], 409),
        };
    }

    /**
     * @return array{0: string, 1: Invontaie} outcome (created|updated|replayed|conflict) and the line
     */
    private function applyInventoryWrite(array $v): array
    {
        return DB::transaction(function () use ($v) {
            $identity = [
                'inv_lemp_no' => (int) $v['inv_lemp_no'],
                'inv_pntg_no' => (int) $v['inv_pntg_no'],
                'inv_usr_no' => (int) $v['inv_usr_no'],
                'inv_prd_no' => (string) $v['inv_prd_no'],
            ];
            $uuid = $v['inv_uuid'] ?? null;
            $clientRev = isset($v['inv_client_rev']) ? (int) $v['inv_client_rev'] : null;
            $revisionAware = $uuid !== null && $uuid !== '';

            $existing = Invontaie::where($identity)
                ->orderByDesc('inv_no')
                ->lockForUpdate()
                ->first();

            $values = [
                'inv_exp' => $v['inv_exp'],
                'inv_qte' => (float) $v['inv_qte'],
                'inv_uuid' => $revisionAware ? $uuid : null,
                'inv_client_rev' => $revisionAware ? $clientRev : null,
                'inv_updated_at' => now(),
            ];

            if (!$existing) {
                $line = Invontaie::create($identity + $values + [
                    'inv_date' => $v['inv_date'] ?? now(),
                    'inv_rev' => 1,
                ]);
                return ['created', $line->fresh()];
            }

            $currentRev = (int) ($existing->inv_rev ?? 1);

            if ($revisionAware) {
                $sameWriter = $existing->inv_uuid !== null && hash_equals((string) $existing->inv_uuid, (string) $uuid);
                if ($sameWriter) {
                    $applied = $existing->inv_client_rev;
                    if ($clientRev !== null && $applied !== null && $clientRev <= (int) $applied) {
                        // Retry of a write that was already applied (e.g. the
                        // response was lost), or an older edit arriving late.
                        return ['replayed', $existing];
                    }
                } else {
                    $baseRev = $v['base_rev'] ?? null;
                    if ($baseRev === null || (int) $baseRev !== $currentRev) {
                        return ['conflict', $existing];
                    }
                }
            } elseif ($existing->inv_uuid !== null) {
                // Legacy client cannot prove it saw the current revision.
                return ['conflict', $existing];
            }

            $existing->fill($values + ['inv_rev' => $currentRev + 1]);
            $existing->save();
            return ['updated', $existing->fresh()];
        });
    }

    private function isUniqueViolation(QueryException $e): bool
    {
        $sqlState = $e->errorInfo[0] ?? null;
        return $sqlState === '23000' || $sqlState === '23505';
    }

    private function presentLine(Invontaie $line): array
    {
        return [
            'inv_no' => (int) $line->inv_no,
            'inv_lemp_no' => (int) $line->inv_lemp_no,
            'inv_pntg_no' => (int) $line->inv_pntg_no,
            'inv_usr_no' => (int) $line->inv_usr_no,
            'inv_prd_no' => (string) $line->inv_prd_no,
            'inv_exp' => $line->inv_exp,
            'inv_qte' => $line->inv_qte === null ? null : (float) $line->inv_qte,
            'inv_date' => $line->inv_date,
            'inv_rev' => (int) ($line->inv_rev ?? 1),
            'inv_uuid' => $line->inv_uuid,
            'inv_client_rev' => $line->inv_client_rev === null ? null : (int) $line->inv_client_rev,
        ];
    }


    // ----------------------------
    // 3️⃣ Show a single Invontaie
    // ----------------------------
    public function show($id)
    {
        $invontaie = Invontaie::find($id);

        if (!$invontaie) {
            return response()->json(['message' => 'Invontaie not found'], 404);
        }

        return response()->json($invontaie);
    }

    // ----------------------------
    // 4️⃣ Update a Invontaie
    // ----------------------------
    // Back-office correction. The route parameter is {id}, so implicit model
    // binding never matched before (the update silently did nothing); the line
    // is now loaded explicitly. A correction bumps the server revision and
    // clears the device writer, so a phone holding an older value gets a 409
    // instead of overwriting the correction.
    public function update(Request $request, $id)
    {
        $validatedData = $request->validate([
            'inv_exp' => 'required|string|max:255',
            'inv_qte' => 'nullable|numeric',
        ]);

        $invontaie = DB::transaction(function () use ($id, $validatedData) {
            $line = Invontaie::lockForUpdate()->find($id);
            if (!$line) {
                return null;
            }
            $changes = ['inv_exp' => $validatedData['inv_exp']];
            if (array_key_exists('inv_qte', $validatedData) && $validatedData['inv_qte'] !== null) {
                $changes['inv_qte'] = (float) $validatedData['inv_qte'];
            }
            $line->fill($changes + [
                'inv_rev' => (int) ($line->inv_rev ?? 1) + 1,
                'inv_uuid' => null,
                'inv_client_rev' => null,
                'inv_updated_at' => now(),
            ]);
            $line->save();
            return $line->fresh();
        });

        if (!$invontaie) {
            return response()->json(['message' => 'Invontaie not found'], 404);
        }

        // إرجاع استجابة JSON ناجحة
        return response()->json([
            'message' => 'Invontaie exp updated successfully',
            'data' => $invontaie
        ], 200);
    }

    // ----------------------------
    // 5️⃣ Delete a Invontaie
    // ----------------------------
    public function destroy($id)
    {
        $invontaie = Invontaie::find($id);

        if (!$invontaie) {
            return response()->json(['message' => 'Invontaie not found'], 404);
        }

        $invontaie->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Invontaie deleted successfully'
        ]);
    }
}
