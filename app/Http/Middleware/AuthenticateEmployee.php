<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Identifies the employee behind a request from their personal Sanctum token
 * (Authorization: Bearer ...). The shared X-API-KEY is NOT an identity.
 *
 * Requests without a token are refused (401 token_required), unless the
 * transition switch inventory.legacy_clients is on: then they are served as
 * "legacy" (old APKs, old Windows back-office) and logged, so the rollout can
 * be followed until the switch is turned off.
 */
class AuthenticateEmployee
{
    public function handle(Request $request, Closure $next)
    {
        $token = $request->bearerToken();

        if ($token !== null && $token !== '') {
            $user = Auth::guard('sanctum')->user();
            if (!$user) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'invalid_token',
                    'message' => 'Session expired or invalid: please log in again.',
                ], 401);
            }
            Auth::setUser($user);
            $request->setUserResolver(fn () => $user);
            return $next($request);
        }

        if (config('inventory.legacy_clients')) {
            $request->attributes->set('legacy_client', true);
            Log::info('legacy_client_request', [
                'method' => $request->method(),
                'path' => $request->path(),
                'ip' => $request->ip(),
                'device' => $request->header('X-Device-Id'),
            ]);
            return $next($request);
        }

        return response()->json([
            'status' => 'error',
            'code' => 'token_required',
            'message' => 'Authentication required: please update the application and log in.',
        ], 401);
    }
}
