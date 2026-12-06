<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Administrator-only routes (user management, corrections, deletions,
 * imports). Runs after AuthenticateEmployee.
 */
class RequireAdmin
{
    public function handle(Request $request, Closure $next)
    {
        // Transition mode only: legacy clients keep their former access.
        if ($request->attributes->get('legacy_client') === true) {
            return $next($request);
        }

        $user = $request->user();
        if (!$user || !$user->isAdmin()) {
            return response()->json([
                'status' => 'error',
                'code' => 'admin_required',
                'message' => 'This action is reserved to administrators.',
            ], 403);
        }
        return $next($request);
    }
}
