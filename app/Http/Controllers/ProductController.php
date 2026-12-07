<?php

namespace App\Http\Controllers;

use App\Imports\ProductsImport;
use App\Rules\Utf8Text;
use Illuminate\Http\Request;
use App\Models\Product;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

use Maatwebsite\Excel\Facades\Excel; // <-- use Facade here


class ProductController extends Controller
{
    // Get all products

    public function index()
    {
        $products = $this->castProducts(
            DB::table('products')->select('prd_no', 'prd_nom', 'prd_qte', 'prd_qr')->get()
        );
        return response()->json($products);
    }

    // Mirror the Product model casts (prd_no/prd_nom string, prd_qte float).
    private function castProducts($rows)
    {
        foreach ($rows as $r) {
            $r->prd_no = (string) $r->prd_no;
            $r->prd_nom = $r->prd_nom === null ? null : (string) $r->prd_nom;
            $r->prd_qte = $r->prd_qte === null ? null : (float) $r->prd_qte;
        }
        return $rows;
    }

    public function limit(Request $request)
    {
        $limit = (int) $request->query('limit', 100);
        $offset = (int) $request->query('offset', 0);

        $maxLimit = 1000;
        if ($limit < 1) {
            $limit = 1;
        } elseif ($limit > $maxLimit) {
            $limit = $maxLimit;
        }

        if ($offset < 0) {
            $offset = 0;
        }

        $total = DB::table('products')->count();
        $products = $this->castProducts(
            DB::table('products')
                ->select('prd_no', 'prd_nom', 'prd_qte', 'prd_qr')
                ->skip($offset)->take($limit)->get()
        );

        return response()->json([
            'data' => $products,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
        ]);
    }

    // Import products from Excel
    // public function import(Request $request)
    // {
    //     $request->validate([
    //         'file' => 'required|mimes:xlsx,csv',
    //     ]);

    //     Excel::import(new ProductsImport, $request->file('file'));

    //     return response()->json(['message' => 'Products imported successfully']);
    // }

    public function import(Request $request)
    {
        ini_set('max_execution_time', 3600); // 60 minutes
        ini_set('memory_limit', '1024M');   // increase memory if needed

        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:csv,txt',
            'code_column' => 'nullable|string|max:100',
            'designation_column' => 'nullable|string|max:100',
            'qte_column' => 'nullable|string|max:100',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $file = $request->file('file');
        $delimiter = ProductsImport::detectDelimiter($file->getRealPath());
        $encoding = ProductsImport::detectEncoding($file->getRealPath());
        if ($encoding === null) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => ['file' => [
                    'The file encoding is not recognised (neither UTF-8 nor Windows-1252). '
                    . 'Save it from Excel as "CSV UTF-8 (délimité par des virgules)" and import it again.',
                ]],
            ], 422);
        }

        // Optional CSV header names (lowercased), defaulting to code / designation / qte.
        $import = new ProductsImport(
            $request->input('code_column'),
            $request->input('designation_column'),
            $request->input('qte_column'),
            $delimiter,
            $encoding,
        );

        try {
            Excel::import($import, $file);
            return response()->json([
                'data' => $import->results,
                // 'raw' => $import->rawRows,   // what Laravel actually read 

            ], 201);
        } catch (\Throwable $e) {
            // The exception message may contain SQL and row data: log it,
            // do not send it to the client.
            \Illuminate\Support\Facades\Log::error('products import failed', ['exception' => $e]);
            return response()->json([
                'error' => 'Import failed',
                'details' => class_basename($e),
            ], 500);
        }
    }



    // Get single product
    public function show($prd_no)
    {
        $product = Product::find($prd_no);
        if (!$product) {
            return response()->json(['message' => 'Product not found'], 404);
        }
        return response()->json($product);
    }

    // Create new product
    public function store(Request $request)
    {
        $request->validate([
            'prd_no'  => 'required|string|max:255|unique:products,prd_no',
            'prd_nom' => ['required', 'string', 'max:255', new Utf8Text()],
            'prd_qte' => 'nullable|numeric',
            'prd_qr'  => ['nullable', 'string', new Utf8Text()],
        ]);

        $product = Product::create([
            'prd_no'  => $request->prd_no,
            'prd_nom' => $request->prd_nom,
            'prd_qte' => $request->prd_qte,
            'prd_qr'  => $request->prd_qr,
        ]);

        return response()->json($product, 201);
    }

    // Update product
    public function update(Request $request, $prd_no)
    {
        // Employees may only record a product's QR value (mobile app);
        // anything else is reserved to administrators.
        if (!$this->isLegacy($request) && !$this->actorIsAdmin($request)
            && collect($request->except(['prd_qr']))->isNotEmpty()) {
            return response()->json([
                'status' => 'error',
                'code' => 'admin_required',
                'message' => 'Only the QR value of a product can be changed from the mobile application.',
            ], 403);
        }

        $product = Product::find($prd_no);
        if (!$product) {
            return response()->json(['message' => 'Product not found'], 404);
        }

        $request->validate([
            'prd_qte' => 'nullable|numeric',
            'prd_qr' => ['nullable', 'string', new Utf8Text()],
        ]);

        // prd_qr holds the full QR payload, "<prd_no> / <designation>"
        // (see docs/PRODUCTS_ENCODING.md): it is stored whole, never cut.
        // Only touched when the client sends it, so a quantity-only update
        // does not erase the recorded QR.
        $data = [];
        if ($request->has('prd_qr')) {
            $data['prd_qr'] = $request->prd_qr;
        }

        // Only touch prd_qte when the client sends it, so QR updates
        // from the mobile app never wipe the imported quantity.
        if ($request->has('prd_qte')) {
            $data['prd_qte'] = $request->prd_qte;
        }

        $product->update($data);

        return response()->json($product, 200);
    }

    // Delete product
    public function destroy($prd_no)
    {
        $product = Product::find($prd_no);
        if (!$product) {
            return response()->json(['message' => 'Product not found'], 404);
        }
        if ($inUse = $this->refusalIfInUse('product', ['invontaie' => 'inv_prd_no', 'gestqr' => 'gqr_prd_no'], $prd_no)) {
            return $inUse;
        }

        $product->delete();
        return response()->json(['message' => 'Product deleted successfully']);
    }

    public function search($searchQuery)
    {
        // 1. Récupérer la chaîne de recherche en utilisant la clé 'searchQuery'
        // Utilisation de trim() pour nettoyer les espaces superflus, y compris les guillemets.
        $searchString = trim($searchQuery, '"');

        $query = Product::query();

        // 2. Vérifier si la chaîne de recherche est présente et non vide
        if (!empty($searchString)) {

            // Nettoyer et diviser la chaîne en fragments (ex: 'ca 35 vte' -> ['ca', '35', 'vte'])
            // array_filter supprime les entrées vides résultant d'espaces multiples
            $fragments = array_filter(explode(' ', $searchString));

            // ...
            if (!empty($fragments)) {

                // Utilisation d'un groupe WHERE pour gérer la logique AND entre les fragments
                $query->where(function ($parent) use ($fragments) {

                    foreach ($fragments as $fragment) {

                        $pattern = '%' . $fragment . '%';

                        // each fragment must match -> AND
                        $parent->where(function ($q) use ($pattern) {
                            $q->where('prd_no', 'LIKE', $pattern)
                                ->orWhere('prd_nom', 'LIKE', $pattern);
                        });
                    }
                });
            }
            // ...
        }

        // 3. Exécution et retour des résultats
        $products = $query->get();

        return response()->json([
            'org' => $searchQuery,
            'triming' => $searchString,
            'data' => $products,
            'count' => $products->count(),
        ]);
    }
}
