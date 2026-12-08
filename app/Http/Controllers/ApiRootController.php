<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;

/**
 * GET /api: public information about the API service.
 *
 * Browsers get a branded HTML page; clients that ask for JSON get JSON.
 * "Status" means only that this application answered the request: it is not
 * a health check of the database or of authenticated endpoints. Nothing about
 * the environment, configuration or routes is disclosed.
 */
class ApiRootController extends Controller
{
    public function __invoke(Request $request)
    {
        $baseUrl = url('/api');

        if ($request->wantsJson() || !$request->accepts('text/html')) {
            return response()->json([
                'name'     => 'Inventaire API',
                'service'  => 'api',
                'status'   => 'online',
                'message'  => 'Backend API is running.',
                'base_url' => $baseUrl,
            ]);
        }

        return response()->view('api.index', ['baseUrl' => $baseUrl]);
    }
}
