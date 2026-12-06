<?php

namespace App\Http\Controllers;

use App\Models\Invontaie;
use App\Services\InventoryWriter;
use App\Services\QuantityExpression;
use Illuminate\Http\Request;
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
                'i.inv_updated_at',
                'i.inv_corrected_at',
            ]);

        // Employees only ever see their own lines (administrators: all).
        if (!$this->isLegacy($request) && !$this->actorIsAdmin($request)) {
            $self = (int) $this->actor($request)->getKey();
            if ($request->filled('usr_no') && (int) $request->usr_no !== $self) {
                return $this->forbiddenEmployee();
            }
            $query->where('i.inv_usr_no', $self);
        }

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
            $r->inv_updated_at = $r->inv_updated_at === null ? null : Carbon::parse($r->inv_updated_at)->toIso8601String();
            $r->inv_corrected = $r->inv_corrected_at !== null;
            $r->inv_corrected_at = $r->inv_corrected_at === null ? null : Carbon::parse($r->inv_corrected_at)->toIso8601String();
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
    // 2️⃣ Store a new Invontaie (upload from the mobile app)
    // ----------------------------
    //
    // Conflict policy: see App\Services\InventoryWriter and
    // docs/SYNC_PROTOCOL.md. Authenticated employees may only write their own
    // lines (inv_usr_no is checked against the token, never trusted) and must
    // use the revision protocol (inv_uuid + inv_client_rev).
    public function store(Request $request, InventoryWriter $writer)
    {
        $legacy = $this->isLegacy($request);

        if (!$legacy) {
            $self = (int) $this->actor($request)->getKey();
            if (!$request->has('inv_usr_no')) {
                $request->merge(['inv_usr_no' => $self]);
            } elseif ((int) $request->input('inv_usr_no') !== $self) {
                return $this->forbiddenEmployee();
            }
        }

        $validated = $request->validate([
            'inv_lemp_no' => 'required|integer|exists:lemplacement,lemp_no',
            'inv_pntg_no' => 'required|integer|exists:pointage,pntg_no',
            'inv_usr_no' => 'required|integer|exists:users,usr_no',
            'inv_prd_no' => 'required|string|max:255|exists:products,prd_no',
            'inv_exp' => 'required|string|max:255',
            'inv_qte' => 'required|numeric',
            'inv_date' => 'nullable|date',
            'inv_uuid' => ($legacy ? 'nullable' : 'required') . '|string|max:64',
            // An edit id without its edit counter cannot be checked: refused.
            'inv_client_rev' => 'nullable|required_with:inv_uuid|integer|min:1',
            'base_rev' => 'nullable|integer|min:0',
        ]);

        if ($invalid = $this->checkQuantity($validated['inv_exp'], (float) $validated['inv_qte'])) {
            return $invalid;
        }

        try {
            [$outcome, $line] = $writer->apply($validated);
        } catch (\Throwable $e) {
            if ($writer->isBusy($e)) {
                return $this->busy();
            }
            throw $e;
        }

        $data = $this->presentLine($line);

        return match ($outcome) {
            InventoryWriter::CREATED => response()->json([
                'status' => 'success',
                'code' => 'created',
                'message' => 'Invontaie created successfully',
                'data' => $data,
            ], 201),
            InventoryWriter::UPDATED => response()->json([
                'status' => 'success',
                'code' => 'updated',
                'message' => 'Invontaie updated successfully',
                'data' => $data,
            ], 200),
            InventoryWriter::REPLAYED => response()->json([
                'status' => 'success',
                'code' => 'already_applied',
                'message' => 'This change was already applied',
                'data' => $data,
            ], 200),
            InventoryWriter::CORRECTION_PROTECTED => response()->json([
                'status' => 'error',
                'code' => 'correction_protected',
                'message' => 'This inventory line was corrected by an administrator. Update the application to review it.',
                'data' => $data,
            ], 409),
            InventoryWriter::UPGRADE_REQUIRED => response()->json([
                'status' => 'error',
                'code' => 'upgrade_required',
                'message' => 'This inventory line was modified by an up-to-date client. Update the application to review it.',
                'data' => $data,
            ], 409),
            default => response()->json([
                'status' => 'error',
                'code' => 'stale_revision',
                'message' => 'A newer version of this inventory line exists on the server.',
                'data' => $data,
            ], 409),
        };
    }

    /**
     * inv_qte must be the value of inv_exp: an expression the server cannot
     * evaluate, or a quantity that does not match it, is refused (422)
     * instead of being stored as a misleading count (e.g. 0).
     */
    private function checkQuantity(string $exp, float $qte)
    {
        $value = QuantityExpression::evaluate($exp);
        if ($value === null) {
            return response()->json([
                'message' => 'The quantity expression is invalid.',
                'code' => 'invalid_expression',
                'errors' => ['inv_exp' => ['The quantity expression is invalid.']],
            ], 422);
        }
        if (!QuantityExpression::matches($exp, $qte)) {
            return response()->json([
                'message' => 'The quantity does not match its expression.',
                'code' => 'quantity_mismatch',
                'errors' => ['inv_qte' => ["The quantity must be {$value} for this expression."]],
            ], 422);
        }
        return null;
    }

    private function busy()
    {
        $after = max(1, (int) config('inventory.busy_retry_after', 2));
        return response()->json([
            'status' => 'error',
            'code' => 'busy',
            'message' => 'The server is busy, please retry.',
        ], 503)->header('Retry-After', (string) $after);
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
            'inv_updated_at' => $line->inv_updated_at?->toIso8601String(),
            'inv_corrected' => $line->inv_corrected_at !== null,
            'inv_corrected_at' => $line->inv_corrected_at?->toIso8601String(),
        ];
    }


    // ----------------------------
    // 3️⃣ Show a single Invontaie
    // ----------------------------
    public function show(Request $request, $id)
    {
        $invontaie = Invontaie::find($id);

        if (!$invontaie) {
            return response()->json(['message' => 'Invontaie not found'], 404);
        }
        if (!$this->mayAccessEmployee($request, $invontaie->inv_usr_no)) {
            return $this->forbiddenEmployee();
        }

        return response()->json($invontaie);
    }

    // ----------------------------
    // 4️⃣ Administrator correction (POST /invontaies/{id}, admin only)
    // ----------------------------
    // inv_exp is required. inv_qte is recalculated from it when omitted; when
    // given it must match. An expression the server cannot evaluate is
    // refused, so a correction can never store a misleading quantity.
    // The line is marked as corrected and its revision bumped: phones holding
    // an older value get a 409, and legacy clients can no longer overwrite it.
    // Optional base_rev: refuse the correction if the line changed meanwhile.
    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'inv_exp' => 'required|string|max:255',
            'inv_qte' => 'nullable|numeric',
            'base_rev' => 'nullable|integer|min:1',
        ]);

        $evaluated = QuantityExpression::evaluate($validated['inv_exp']);
        if ($evaluated === null) {
            return response()->json([
                'message' => 'The quantity expression is invalid.',
                'code' => 'invalid_expression',
                'errors' => ['inv_exp' => ['The quantity expression is invalid.']],
            ], 422);
        }
        $qte = $validated['inv_qte'] ?? null;
        if ($qte !== null && !QuantityExpression::matches($validated['inv_exp'], (float) $qte)) {
            return response()->json([
                'message' => 'The quantity does not match its expression.',
                'code' => 'quantity_mismatch',
                'errors' => ['inv_qte' => ["The quantity must be {$evaluated} for this expression."]],
            ], 422);
        }
        $qte = $qte === null ? $evaluated : (float) $qte;
        $adminNo = $this->actor($request)?->getKey();

        try {
            $result = DB::transaction(function () use ($id, $validated, $qte, $adminNo) {
                $line = Invontaie::lockForUpdate()->find($id);
                if (!$line) {
                    return null;
                }
                $rev = (int) ($line->inv_rev ?? 1);
                if (isset($validated['base_rev']) && (int) $validated['base_rev'] !== $rev) {
                    return ['conflict', $line];
                }
                $line->fill([
                    'inv_exp' => $validated['inv_exp'],
                    'inv_qte' => $qte,
                    'inv_rev' => $rev + 1,
                    'inv_uuid' => null,
                    'inv_client_rev' => null,
                    'inv_updated_at' => now(),
                    'inv_corrected_at' => now(),
                    'inv_corrected_by' => $adminNo,
                ]);
                $line->save();
                return ['updated', $line->fresh()];
            }, max(1, (int) config('inventory.write_attempts', 3)));
        } catch (\Throwable $e) {
            if (app(InventoryWriter::class)->isBusy($e)) {
                return $this->busy();
            }
            throw $e;
        }

        if ($result === null) {
            return response()->json(['message' => 'Invontaie not found'], 404);
        }
        [$outcome, $line] = $result;
        if ($outcome === 'conflict') {
            return response()->json([
                'status' => 'error',
                'code' => 'stale_revision',
                'message' => 'The line changed since you opened it.',
                'data' => $this->presentLine($line),
            ], 409);
        }

        return response()->json([
            'message' => 'Invontaie exp updated successfully',
            'code' => 'corrected',
            'data' => $this->presentLine($line),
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
