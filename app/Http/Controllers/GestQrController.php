<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\GestQr;
use App\Models\Product;
use App\Rules\Utf8Text;
use App\Services\GestQrTombstones;
use App\Services\InventoryWriter;
use App\Support\ClientMode;
use Illuminate\Support\Facades\DB;
use Exception;
use Illuminate\Support\Carbon;

class GestQrController extends Controller
{
    // ----------------------------
    // 1️⃣ Get records (With Dynamic Filtering)
    // ----------------------------
    // Usage Examples:
    // All: GET /api/gestqr
    // Filter: GET /api/gestqr?usr_no=1&lemp_no=5
    // Range:  GET /api/gestqr?date_from=2025-01-01&date_to=2025-01-31
    public function index(Request $request)
    {
        // Single joined query instead of Eloquent eager loading + accessors.
        $query = DB::table('gestqr as g')
            ->leftJoin('lemplacement as l', 'l.lemp_no', '=', 'g.gqr_lemp_no')
            ->leftJoin('users as u', 'u.usr_no', '=', 'g.gqr_usr_no')
            ->leftJoin('products as p', 'p.prd_no', '=', 'g.gqr_prd_no')
            ->select([
                'g.gqr_no',
                'g.gqr_lemp_no',
                'l.lemp_nom as gqr_lemp_nom',
                'g.gqr_usr_no',
                'u.usr_nom as gqr_usr_nom',
                'g.gqr_prd_no',
                'p.prd_nom as gqr_prd_nom',
                'p.prd_qr as gqr_prd_qr',
                'g.gqr_date',
            ]);

        // Filter by Emplacement
        if ($request->has('lemp_no')) {
            $query->where('g.gqr_lemp_no', $request->lemp_no);
        }

        // Filter by User. Employees only ever see their own records.
        if (!$this->isLegacy($request) && !$this->actorIsAdmin($request)) {
            $self = (int) $this->actor($request)->getKey();
            if ($request->has('usr_no') && (int) $request->usr_no !== $self) {
                return $this->forbiddenEmployee();
            }
            $query->where('g.gqr_usr_no', $self);
        } elseif ($request->has('usr_no')) {
            $query->where('g.gqr_usr_no', $request->usr_no);
        }

        // Filter by Product
        if ($request->has('prd_no')) {
            $query->where('g.gqr_prd_no', $request->prd_no);
        }

        // Filter by ID Range (gqr_no)
        if ($request->has('id_from') && $request->has('id_to')) {
            $query->whereBetween('g.gqr_no', [$request->id_from, $request->id_to]);
        }

        // Filter by Date Range
        if ($request->has('date_from') && $request->has('date_to')) {
            $query->whereBetween('g.gqr_date', [$request->date_from, $request->date_to]);
        }

        $results = $query->orderBy('g.gqr_date', 'desc')
            ->orderBy('g.gqr_no', 'asc')
            ->orderBy('g.gqr_lemp_no', 'asc')
            ->get();

        $tz = config('app.timezone');
        foreach ($results as $r) {
            $r->gqr_no = (int) $r->gqr_no;
            $r->gqr_lemp_no = (int) $r->gqr_lemp_no;
            $r->gqr_usr_no = (int) $r->gqr_usr_no;
            $r->gqr_prd_no = (string) $r->gqr_prd_no;
            $r->gqr_date = $r->gqr_date
                ? Carbon::parse($r->gqr_date, $tz)->toIso8601String()
                : null;
        }

        if ($results->isEmpty()) {
            return response()->json([], 404);
        }

        return response()->json($results->values());
    }

    // ----------------------------
    // 2️⃣ Store a new record
    // ----------------------------
    public function store(Request $request)
    {
        // Barcode client mode: no QR generation by employees.
        if (!$this->isLegacy($request) && !$this->actorIsAdmin($request) && !ClientMode::qrGenerationEnabled()) {
            return $this->qrGenerationDisabled();
        }
        // 0. The record belongs to the authenticated employee (never trusted
        //    from the body).
        if (!$this->isLegacy($request)) {
            $self = (int) $this->actor($request)->getKey();
            if (!$request->has('gqr_usr_no')) {
                $request->merge(['gqr_usr_no' => $self]);
            } elseif ((int) $request->input('gqr_usr_no') !== $self) {
                return $this->forbiddenEmployee();
            }
        }

        // 1. Validate
        $validated = $request->validate([
            'gqr_lemp_no' => 'required|integer|exists:lemplacement,lemp_no',
            'gqr_usr_no' => 'required|integer|exists:users,usr_no',
            'gqr_prd_no' => 'required|string|exists:products,prd_no|max:255',
            'gqr_date' => 'nullable|date',
        ]);

        $lemp = $validated['gqr_lemp_no'];
        $usr = $validated['gqr_usr_no'];
        $prd = $validated['gqr_prd_no'];
        $date = $validated['gqr_date'] ?? now();

        try {
            [$created, $record] = DB::transaction(function () use ($lemp, $usr, $prd, $date) {

                // 2. Lock rows to calculate next gqr_no safely
                $maxNo = DB::table('gestqr')
                    ->where('gqr_lemp_no', $lemp)
                    ->where('gqr_usr_no', $usr)
                    ->lockForUpdate() // Critical for concurrency
                    ->max('gqr_no');

                $nextNo = $maxNo ? $maxNo + 1 : 1;

                // 3. Check for duplicates (same product, same user, same location)
                $existing = GestQr::where('gqr_lemp_no', $lemp)
                    ->where('gqr_usr_no', $usr)
                    ->where('gqr_prd_no', $prd)
                    ->first();

                if ($existing) {
                    return [false, $existing];
                }

                // 4. Create Record
                // A new record replaces an earlier deletion of the same identity.
                GestQrTombstones::clear((int) $lemp, (int) $usr, (string) $prd);
                return [true, GestQr::create([
                    'gqr_no' => $nextNo,
                    'gqr_lemp_no' => $lemp,
                    'gqr_usr_no' => $usr,
                    'gqr_prd_no' => $prd,
                    'gqr_date' => $date,
                ])];
            });
        } catch (\Throwable $e) {
            // Unexpected server/database failure: 500 so clients retry later
            // (it used to be a 400, which looked like a permanent rejection).
            report($e);
            return response()->json([
                'status' => 'error',
                'code' => 'server_error',
                'message' => 'Unable to save the record, please retry.',
            ], 500);
        }

        if (!$created) {
            // Same business identity (emplacement, user, product) already
            // exists. The existing record is returned so an offline client
            // retrying an upload can verify it and mark its copy synchronized.
            return response()->json([
                'status' => 'error',
                'code' => 'duplicate',
                'message' => 'This product already exists for this user and emplacement.',
                'data' => $this->presentRecord($record),
            ], 409);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Record created successfully',
            'data' => $this->presentRecord($record),
        ], 201);
    }

    // ----------------------------
    // 2️⃣b Generate a QR: product value + QR record, in ONE transaction
    // ----------------------------
    // POST /api/gestqr/generate
    // Body: gqr_lemp_no, gqr_prd_no, prd_qr, [gqr_usr_no], [gqr_date]
    //
    // Replaces the two requests the mobile app used to send for one QR
    // generation (POST /api/products/{prd_no} + POST /api/gestqr), which
    // could half-succeed. Both rows are written, or neither.
    //
    //  201 created    the QR record was created and prd_qr stored.
    //  409 duplicate  the (emplacement, user, product) record already
    //                 existed: same contract as POST /api/gestqr (`data` is
    //                 the existing record). prd_qr is still stored, so a
    //                 retry after a lost answer completes the generation.
    //  403/422/500/503 as the other endpoints; nothing is written.
    //
    // Idempotent: sending the same request again never creates a second
    // record and leaves the product with the same QR value.
    public function generate(Request $request)
    {
        // Barcode client mode: no QR generation by employees.
        if (!$this->isLegacy($request) && !$this->actorIsAdmin($request) && !ClientMode::qrGenerationEnabled()) {
            return $this->qrGenerationDisabled();
        }
        // Same ownership rule as store(): the record belongs to the
        // authenticated employee, never to the one named in the body.
        if (!$this->isLegacy($request)) {
            $self = (int) $this->actor($request)->getKey();
            if (!$request->has('gqr_usr_no')) {
                $request->merge(['gqr_usr_no' => $self]);
            } elseif ((int) $request->input('gqr_usr_no') !== $self) {
                return $this->forbiddenEmployee();
            }
        }

        $validated = $request->validate([
            'gqr_lemp_no' => 'required|integer|exists:lemplacement,lemp_no',
            'gqr_usr_no' => 'required|integer|exists:users,usr_no',
            'gqr_prd_no' => 'required|string|exists:products,prd_no|max:255',
            'gqr_date' => 'nullable|date',
            // Full QR payload "<prd_no> / <designation>", stored whole
            // (docs/PRODUCTS_ENCODING.md), as POST /api/products/{prd_no}.
            'prd_qr' => ['required', 'string', new Utf8Text()],
        ]);

        $lemp = $validated['gqr_lemp_no'];
        $usr = $validated['gqr_usr_no'];
        $prd = $validated['gqr_prd_no'];
        $qr = $validated['prd_qr'];
        $date = $validated['gqr_date'] ?? now();

        try {
            [$created, $record, $product] = DB::transaction(function () use ($lemp, $usr, $prd, $qr, $date) {
                $product = Product::whereKey($prd)->lockForUpdate()->first();
                if (!$product) {
                    // Deleted between validation and the lock.
                    return [null, null, null];
                }
                if ($product->prd_qr !== $qr) {
                    $product->update(['prd_qr' => $qr]);
                }

                $maxNo = DB::table('gestqr')
                    ->where('gqr_lemp_no', $lemp)
                    ->where('gqr_usr_no', $usr)
                    ->lockForUpdate()
                    ->max('gqr_no');

                $existing = GestQr::where('gqr_lemp_no', $lemp)
                    ->where('gqr_usr_no', $usr)
                    ->where('gqr_prd_no', $prd)
                    ->first();
                if ($existing) {
                    return [false, $existing, $product];
                }

                // A new record replaces an earlier deletion of the same identity.

                GestQrTombstones::clear((int) $lemp, (int) $usr, (string) $prd);

                return [true, GestQr::create([
                    'gqr_no' => $maxNo ? $maxNo + 1 : 1,
                    'gqr_lemp_no' => $lemp,
                    'gqr_usr_no' => $usr,
                    'gqr_prd_no' => $prd,
                    'gqr_date' => $date,
                ]), $product];
            }, max(1, (int) config('inventory.write_attempts', 3)));
        } catch (\Throwable $e) {
            if (app(InventoryWriter::class)->isBusy($e)) {
                $after = max(1, (int) config('inventory.busy_retry_after', 2));
                return response()->json([
                    'status' => 'error',
                    'code' => 'busy',
                    'message' => 'The server is busy, please retry.',
                ], 503)->header('Retry-After', (string) $after);
            }
            report($e);
            return response()->json([
                'status' => 'error',
                'code' => 'server_error',
                'message' => 'Unable to save the record, please retry.',
            ], 500);
        }

        if ($created === null) {
            return response()->json([
                'message' => 'The selected gqr prd no is invalid.',
                'errors' => ['gqr_prd_no' => ['The selected gqr prd no is invalid.']],
            ], 422);
        }

        $productData = ['prd_no' => (string) $product->prd_no, 'prd_qr' => $product->prd_qr];

        if (!$created) {
            return response()->json([
                'status' => 'error',
                'code' => 'duplicate',
                'message' => 'This product already exists for this user and emplacement.',
                'data' => $this->presentRecord($record),
                'product' => $productData,
            ], 409);
        }

        return response()->json([
            'status' => 'success',
            'code' => 'created',
            'message' => 'QR generated',
            'data' => $this->presentRecord($record),
            'product' => $productData,
        ], 201);
    }

    // ----------------------------
    // Products already generated at an emplacement
    // ----------------------------
    // GET /api/gestqr/generated?lemp_no=N
    //
    // The same product can sit in several emplacements, so "this product
    // already has a QR" is decided per emplacement: the phone shows a product
    // as generated when ANY employee generated it at the employee's own
    // emplacement, not when it was generated somewhere else.
    // Only product codes are returned (no other employee's records).
    // Employees only get their own emplacement (another one answers an empty
    // list); administrators any.
    public function generated(Request $request)
    {
        $validated = $request->validate(['lemp_no' => 'required|integer']);
        $lemp = (int) $validated['lemp_no'];

        if (!$this->isLegacy($request) && !$this->actorIsAdmin($request)) {
            $own = $this->actor($request)?->usr_lemp;
            if ($own === null || (int) $own !== $lemp) {
                return response()->json(['lemp_no' => $lemp, 'products' => []]);
            }
        }

        $products = DB::table('gestqr')
            ->where('gqr_lemp_no', $lemp)
            ->distinct()
            ->orderBy('gqr_prd_no')
            ->pluck('gqr_prd_no')
            ->map(fn ($p) => (string) $p)
            ->values();

        return response()->json(['lemp_no' => $lemp, 'products' => $products]);
    }

    private function presentRecord(GestQr $record): array
    {
        // Keep the appended *_nom / *_qr fields the 201 response always had.
        return array_merge($record->toArray(), [
            'gqr_no' => (int) $record->gqr_no,
            'gqr_lemp_no' => (int) $record->gqr_lemp_no,
            'gqr_usr_no' => (int) $record->gqr_usr_no,
            'gqr_prd_no' => (string) $record->gqr_prd_no,
            'gqr_date' => $record->gqr_date ? Carbon::parse($record->gqr_date)->toIso8601String() : null,
        ]);
    }

    // ----------------------------
    // 3️⃣ Show a single record
    // ----------------------------
    public function show(Request $request, $lemp, $usr)
    {
        if (!$this->mayAccessEmployee($request, $usr)) {
            return $this->forbiddenEmployee();
        }
        $gestqr = GestQr::where('gqr_lemp_no', $lemp)
            ->where('gqr_usr_no', $usr)
            ->with(['lemplacement', 'user', 'product'])
            ->get();

        // ?with_deleted=1 (phones from Dec 2026): never a 404, and the QR
        // records deleted through the API are listed as tombstones
        // ({gqr_prd_no, gqr_deleted: true}) so the phone can tell them from
        // records that vanished without trace (those it sends again).
        $withDeleted = $request->boolean('with_deleted');
        if ($gestqr->isEmpty() && !$withDeleted) {
            return response()->json(['message' => 'Record not found'], 404);
        }

        // Transform each record into your payload format
        $payload = $gestqr->map(function ($item) {
            return [
                'gqr_no' => $item->gqr_no,
                'gqr_lemp_no' => $item->gqr_lemp_no,
                'gqr_lemp_nom' => $item->gqr_lemp_nom,
                'gqr_usr_no' => $item->gqr_usr_no,
                'gqr_usr_nom' => $item->gqr_usr_nom,
                'gqr_prd_no' => $item->gqr_prd_no,
                'gqr_prd_nom' => $item->gqr_prd_nom,
                'gqr_prd_qr' => $item->gqr_prd_qr,
                'gqr_date' => $item->gqr_date ? $item->gqr_date->toIso8601String() : null,
            ];
        });

        if (!$withDeleted) {
            return response()->json($payload);
        }

        $live = $gestqr->pluck('gqr_prd_no')->map(fn ($p) => (string) $p)->all();
        $tombstones = [];
        foreach (GestQrTombstones::productsFor((int) $lemp, (int) $usr) as $prd) {
            if (in_array($prd, $live, true)) {
                continue;
            }
            $tombstones[] = [
                'gqr_lemp_no' => (int) $lemp,
                'gqr_usr_no' => (int) $usr,
                'gqr_prd_no' => $prd,
                'gqr_deleted' => true,
            ];
        }

        return response()->json($payload->values()->concat($tombstones)->values())
            ->header('X-Sync-Tombstones', GestQrTombstones::available() ? '1' : '0');
    }


    // ----------------------------
    // 4️⃣ Delete a record
    // ----------------------------
    public function destroy(Request $request, $lemp, $usr, $no)
    {
        if (!$this->mayAccessEmployee($request, $usr)) {
            return $this->forbiddenEmployee();
        }
        $deleted = DB::transaction(function () use ($request, $lemp, $usr, $no) {
            $rows = GestQr::where('gqr_lemp_no', $lemp)
                ->where('gqr_usr_no', $usr)
                ->where('gqr_no', $no)
                ->get();
            foreach ($rows as $row) {
                // Kept so the phones remove their copy instead of sending it again.
                GestQrTombstones::record((int) $row->gqr_lemp_no, (int) $row->gqr_usr_no, (string) $row->gqr_prd_no, $this->actor($request)?->getKey());
            }
            return GestQr::where('gqr_lemp_no', $lemp)
                ->where('gqr_usr_no', $usr)
                ->where('gqr_no', $no)
                ->delete();
        });

        if ($deleted === 0) {
            return response()->json(['message' => 'Record not found'], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Record deleted successfully'
        ]);
    }
}
