<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\GestQr;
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

        // Filter by User
        if ($request->has('usr_no')) {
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
            $gestqr = DB::transaction(function () use ($lemp, $usr, $prd, $date) {

                // 2. Lock rows to calculate next gqr_no safely
                $maxNo = DB::table('gestqr')
                    ->where('gqr_lemp_no', $lemp)
                    ->where('gqr_usr_no', $usr)
                    ->lockForUpdate() // Critical for concurrency
                    ->max('gqr_no');

                $nextNo = $maxNo ? $maxNo + 1 : 1;

                // 3. Check for duplicates (same product, same user, same location)
                $exists = DB::table('gestqr')
                    ->where('gqr_lemp_no', $lemp)
                    ->where('gqr_usr_no', $usr)
                    ->where('gqr_prd_no', $prd)
                    ->exists();

                if ($exists) {
                    throw new Exception("This product already exists for this user and emplacement.", 409);
                }

                // 4. Create Record
                return GestQr::create([
                    'gqr_no' => $nextNo,
                    'gqr_lemp_no' => $lemp,
                    'gqr_usr_no' => $usr,
                    'gqr_prd_no' => $prd,
                    'gqr_date' => $date,
                ]);
            });

            return response()->json([
                'status' => 'success',
                'message' => 'Record created successfully',
                'data' => $gestqr,
            ], 201);
        } catch (Exception $e) {
            // Return specific status code if set (like 409 conflict), else 400
            $status = $e->getCode() && is_int($e->getCode()) && $e->getCode() > 200 ? $e->getCode() : 400;

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], $status);
        }
    }

    // ----------------------------
    // 3️⃣ Show a single record
    // ----------------------------
    public function show($lemp, $usr)
    {
        $gestqr = GestQr::where('gqr_lemp_no', $lemp)
            ->where('gqr_usr_no', $usr)
            ->with(['lemplacement', 'user', 'product'])
            ->get();

        if ($gestqr->isEmpty()) {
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

        return response()->json($payload);
    }


    // ----------------------------
    // 4️⃣ Delete a record
    // ----------------------------
    public function destroy($lemp, $usr, $no)
    {
        $deleted = GestQr::where('gqr_lemp_no', $lemp)
            ->where('gqr_usr_no', $usr)
            ->where('gqr_no', $no)
            ->delete();

        if ($deleted === 0) {
            return response()->json(['message' => 'Record not found'], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Record deleted successfully'
        ]);
    }
}
