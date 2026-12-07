<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Shared API key check (X-API-KEY header).
 *
 * The key is embedded in the mobile APK, so it is NOT a user identity: anyone
 * who extracts it from the APK can call the API. It only filters out casual
 * traffic. See SECURITY.md for the recommended per-user token strategy.
 *
 * Responses carry a machine-readable `code` so clients can tell an
 * authentication problem apart from a network problem.
 */
class CheckApiKey
{
    public function handle(Request $request, Closure $next)
    {
        $expected = (string) config('app.api_key');

        if ($expected === '') {
            // Server misconfiguration (APP_API_KEY missing in .env): not the
            // client's fault, so it is reported as a server error.
            return response()->json([
                'status'  => 'error',
                'code'    => 'server_api_key_missing',
                'message' => 'Server API key is not configured.',
            ], 500);
        }

        $apiKey = (string) $request->header('X-API-KEY', '');

        if ($apiKey === '') {
            return response()->json([
                'status'  => 'error',
                'code'    => 'missing_api_key',
                'message' => 'Unauthorized: Invalid or missing API key.',
            ], 401);
        }

        if (!hash_equals($expected, $apiKey)) {
            return response()->json([
                'status'  => 'error',
                'code'    => 'invalid_api_key',
                'message' => 'Unauthorized: Invalid or missing API key.',
            ], 401);
        }

        return $next($request);
    }
}
