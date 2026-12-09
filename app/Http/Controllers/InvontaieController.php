<?php

namespace App\Http\Controllers;

use App\Models\Invontaie;
use App\Services\InventoryWriter;
use App\Services\QuantityExpression;
use App\Services\SyncSequence;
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
                // Identity comes from the line itself: a LEFT JOIN on a deleted
                // product/emplacement/round returned NULL here, and the phones
                // then dropped the line from their copy.
                'i.inv_lemp_no',
                'l.lemp_nom as inv_lemp_nom',
                'i.inv_pntg_no',
                'p.pntg_nom as inv_pntg_nom',
                'i.inv_usr_no',
                'u.usr_nom as inv_usr_nom',
                'i.inv_prd_no',
                'pr.prd_nom as inv_prd_nom',
                'i.inv_exp',
                'i.inv_qte',
                'i.inv_rev',
                'i.inv_date',
                'i.inv_updated_at',
                'i.inv_corrected_at',
                'i.inv_seq',
            ]);

        // ?deleted=1 (administrators; legacy clients during the transition): the deleted lines instead, for the
        // back-office "deleted lines" list and its Restore button.
        $deleted = $request->boolean('deleted');
        if ($deleted) {
            if (!$this->isLegacy($request) && !$this->actorIsAdmin($request)) {
                return response()->json(['message' => 'Administrator rights are required.', 'code' => 'admin_required'], 403);
            }
            $query->leftJoin('users as d', 'd.usr_no', '=', 'i.inv_deleted_by')
                ->addSelect(['i.inv_deleted_at', 'd.usr_nom as inv_deleted_by_nom'])
                ->whereNotNull('i.inv_deleted_at')
                ->orderByDesc('i.inv_deleted_at');
        } elseif ($request->boolean('with_deleted')) {
            // Phones (Dec 2026+): live lines AND deleted lines (tombstones,
            // inv_deleted = true). A synchronized line found in neither
            // vanished without trace (deleted outside the API): the phone
            // sends it again instead of dropping it.
            $query->addSelect('i.inv_deleted_at');
        } else {
            $query->whereNull('i.inv_deleted_at');
        }
        $withDeleted = !$deleted && $request->boolean('with_deleted');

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
            $r->inv_seq = $r->inv_seq === null ? null : (int) $r->inv_seq;
            if ($deleted) {
                $r->inv_deleted = true;
                $r->inv_deleted_at = Carbon::parse($r->inv_deleted_at)->toIso8601String();
            } elseif ($withDeleted) {
                $r->inv_deleted = $r->inv_deleted_at !== null;
                $r->inv_deleted_at = $r->inv_deleted_at === null ? null : Carbon::parse($r->inv_deleted_at)->toIso8601String();
            }
        }

        $response = response()->json($rows);
        return $withDeleted ? $response->header('X-Sync-Tombstones', '1') : $response;
    }

    // ----------------------------
    // Change feed (sync cursor): GET /api/invontaies/changes?since=N&limit=M
    // ----------------------------
    //
    // Every write and every deletion gives the line a new, strictly
    // increasing inv_seq (App\Services\SyncSequence). This returns the lines
    // changed after `since`, oldest change first, deletions included as
    // tombstones (inv_deleted = true). The client stores `next_since` only
    // after it has applied the page, so an interrupted sync resumes where it
    // stopped and a phone offline for months still receives every deletion
    // (tombstones are kept; see docs/SYNC_PROTOCOL.md).
    public function changes(Request $request)
    {
        $validated = $request->validate([
            'since' => 'nullable|integer|min:0',
            'limit' => 'nullable|integer|min:1|max:1000',
            'usr_no' => 'nullable|integer',
        ]);
        $since = (int) ($validated['since'] ?? 0);
        $limit = (int) ($validated['limit'] ?? 500);

        $query = DB::table('invontaie as i')
            ->leftJoin('lemplacement as l', 'l.lemp_no', '=', 'i.inv_lemp_no')
            ->leftJoin('pointage as p', 'p.pntg_no', '=', 'i.inv_pntg_no')
            ->leftJoin('users as u', 'u.usr_no', '=', 'i.inv_usr_no')
            ->leftJoin('products as pr', 'pr.prd_no', '=', 'i.inv_prd_no')
            ->select([
                'i.inv_no', 'i.inv_lemp_no', 'l.lemp_nom as inv_lemp_nom', 'i.inv_pntg_no', 'p.pntg_nom as inv_pntg_nom',
                'i.inv_usr_no', 'u.usr_nom as inv_usr_nom', 'i.inv_prd_no', 'pr.prd_nom as inv_prd_nom',
                'i.inv_exp', 'i.inv_qte', 'i.inv_rev', 'i.inv_date', 'i.inv_updated_at', 'i.inv_corrected_at',
                'i.inv_deleted_at', 'i.inv_seq',
            ])
            ->where('i.inv_seq', '>', $since)
            ->orderBy('i.inv_seq')
            ->limit($limit + 1);

        if (!$this->isLegacy($request) && !$this->actorIsAdmin($request)) {
            $self = (int) $this->actor($request)->getKey();
            if (isset($validated['usr_no']) && (int) $validated['usr_no'] !== $self) {
                return $this->forbiddenEmployee();
            }
            $query->where('i.inv_usr_no', $self);
        } elseif (isset($validated['usr_no'])) {
            $query->where('i.inv_usr_no', (int) $validated['usr_no']);
        }

        $rows = $query->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit)->values();

        $data = $rows->map(fn ($r) => [
            'inv_no' => (int) $r->inv_no,
            'inv_lemp_no' => (int) $r->inv_lemp_no,
            'inv_lemp_nom' => $r->inv_lemp_nom,
            'inv_pntg_no' => (int) $r->inv_pntg_no,
            'inv_pntg_nom' => $r->inv_pntg_nom,
            'inv_usr_no' => (int) $r->inv_usr_no,
            'inv_usr_nom' => $r->inv_usr_nom,
            'inv_prd_no' => (string) $r->inv_prd_no,
            'inv_prd_nom' => $r->inv_prd_nom,
            'inv_exp' => $r->inv_exp,
            'inv_qte' => $r->inv_qte === null ? null : (float) $r->inv_qte,
            'inv_rev' => $r->inv_rev === null ? 1 : (int) $r->inv_rev,
            'inv_date' => $r->inv_date === null ? null : Carbon::parse($r->inv_date)->format('Y-m-d H:i:s'),
            'inv_updated_at' => $r->inv_updated_at === null ? null : Carbon::parse($r->inv_updated_at)->toIso8601String(),
            'inv_corrected' => $r->inv_corrected_at !== null,
            'inv_deleted' => $r->inv_deleted_at !== null,
            'inv_deleted_at' => $r->inv_deleted_at === null ? null : Carbon::parse($r->inv_deleted_at)->toIso8601String(),
            'inv_seq' => (int) $r->inv_seq,
        ]);

        return response()->json([
            'data' => $data,
            'next_since' => $data->isEmpty() ? $since : $data->last()['inv_seq'],
            'has_more' => $hasMore,
        ]);
    }


    public function filtering(Request $request)
    {
        // 1. Get all distinct pointage IDs used in this location
        $pointageQuery = Invontaie::query()->whereNull('inv_deleted_at');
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
            ->whereNull('inv_deleted_at')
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
            // Server number (inv_no) of the line the phone's copy came from.
            'base_no' => 'nullable|integer|min:1',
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

        if ($outcome === InventoryWriter::DELETED) {
            return $this->deletedAnswer($line, $validated);
        }

        $data = $this->presentLine($line);

        return match ($outcome) {
            InventoryWriter::RECREATED => response()->json([
                'status' => 'success',
                'code' => 'created',
                'message' => 'Invontaie created successfully',
                'data' => $data,
            ], 201),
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

    /**
     * 409 deleted_on_server: the line was deleted on the server. With a
     * tombstone (deleted by an administrator), the deletion is final for
     * the phone: it must drop its value; only an administrator can restore
     * the line. Without one (deleted outside the API), inv_rev is null and
     * base_rev = 0 recreates it.
     */
    private function deletedAnswer(?Invontaie $line, array $identity)
    {
        $data = $line ? $this->presentLine($line) : [
            'inv_no' => null,
            'inv_lemp_no' => (int) $identity['inv_lemp_no'],
            'inv_pntg_no' => (int) $identity['inv_pntg_no'],
            'inv_usr_no' => (int) $identity['inv_usr_no'],
            'inv_prd_no' => (string) $identity['inv_prd_no'],
            'inv_exp' => null,
            'inv_qte' => null,
            'inv_rev' => null,
            'inv_deleted' => true,
            'inv_deleted_at' => null,
        ];
        return response()->json([
            'status' => 'error',
            'code' => 'deleted_on_server',
            'message' => 'This inventory line was deleted on the server. Your value was not saved.',
            'data' => $data,
        ], 409);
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
            'inv_deleted' => $line->inv_deleted_at !== null,
            'inv_deleted_at' => $line->inv_deleted_at?->toIso8601String(),
            'inv_seq' => $line->inv_seq === null ? null : (int) $line->inv_seq,
        ];
    }


    // ----------------------------
    // 3️⃣ Show a single Invontaie
    // ----------------------------
    public function show(Request $request, $id)
    {
        $invontaie = Invontaie::find($id);

        if (!$invontaie || $invontaie->inv_deleted_at !== null) {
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
                if ($line->inv_deleted_at !== null) {
                    return ['deleted', $line];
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
                    'inv_seq' => SyncSequence::next(),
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
        if ($outcome === 'deleted') {
            return response()->json([
                'status' => 'error',
                'code' => 'deleted_on_server',
                'message' => 'This line was deleted. Restore it first.',
                'data' => $this->presentLine($line),
            ], 409);
        }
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
    // ----------------------------
    // Delete (administrators): the line becomes a tombstone
    // ----------------------------
    //
    // Never a physical DELETE: the tombstone (inv_deleted_at, new inv_rev and
    // inv_seq) is what tells every phone, even one offline for weeks, that
    // the line is gone, and what stops an outdated copy from recreating it.
    // Optional base_rev: refuse (409) if the line changed since the
    // administrator looked at it. Repeating the call is harmless.
    public function destroy(Request $request, $id)
    {
        $validated = $request->validate(['base_rev' => 'nullable|integer|min:1']);
        $adminNo = $this->actor($request)?->getKey();

        try {
            $result = DB::transaction(function () use ($id, $validated, $adminNo) {
                $line = Invontaie::lockForUpdate()->find($id);
                if (!$line) {
                    return null;
                }
                if ($line->inv_deleted_at !== null) {
                    return ['already_deleted', $line];
                }
                $rev = (int) ($line->inv_rev ?? 1);
                if (isset($validated['base_rev']) && (int) $validated['base_rev'] !== $rev) {
                    return ['conflict', $line];
                }
                // inv_uuid is kept: it tells a replay of the deleted line's
                // own uploads apart from a new count (InventoryWriter).
                $line->fill([
                    'inv_deleted_at' => now(),
                    'inv_deleted_by' => $adminNo,
                    'inv_rev' => $rev + 1,
                    'inv_updated_at' => now(),
                    'inv_seq' => SyncSequence::next(),
                ]);
                $line->save();
                return ['deleted', $line->fresh()];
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
            'status' => 'success',
            'code' => $outcome,
            'message' => 'Invontaie deleted successfully',
            'data' => $this->presentLine($line),
        ]);
    }

    // POST /api/invontaies/{id}/restore (administrators): undo a deletion.
    // The value is the one the line had when it was deleted.
    public function restore(Request $request, $id)
    {
        try {
            $line = DB::transaction(function () use ($id) {
                $line = Invontaie::lockForUpdate()->find($id);
                if (!$line || $line->inv_deleted_at === null) {
                    return $line;
                }
                $line->fill([
                    'inv_deleted_at' => null,
                    'inv_deleted_by' => null,
                    // A phone's edit made before the deletion must not
                    // overwrite the restored value as "same writer".
                    'inv_uuid' => null,
                    'inv_client_rev' => null,
                    'inv_rev' => (int) ($line->inv_rev ?? 1) + 1,
                    'inv_updated_at' => now(),
                    'inv_seq' => SyncSequence::next(),
                ]);
                $line->save();
                return $line->fresh();
            }, max(1, (int) config('inventory.write_attempts', 3)));
        } catch (\Throwable $e) {
            if (app(InventoryWriter::class)->isBusy($e)) {
                return $this->busy();
            }
            throw $e;
        }
        if (!$line) {
            return response()->json(['message' => 'Invontaie not found'], 404);
        }
        return response()->json(['status' => 'success', 'code' => 'restored', 'data' => $this->presentLine($line)]);
    }
}
