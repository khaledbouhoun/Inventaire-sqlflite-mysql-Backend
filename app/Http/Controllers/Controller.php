<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    /** Request served under the legacy (shared key only) transition mode. */
    protected function isLegacy(Request $request): bool
    {
        return $request->attributes->get('legacy_client') === true;
    }

    /** The authenticated employee (null for legacy requests). */
    protected function actor(Request $request): ?User
    {
        return $this->isLegacy($request) ? null : $request->user();
    }

    protected function actorIsAdmin(Request $request): bool
    {
        return (bool) $this->actor($request)?->isAdmin();
    }

    /**
     * May the caller see / write data of employee $usrNo?
     * Legacy requests keep their former access during the transition.
     */
    protected function mayAccessEmployee(Request $request, $usrNo): bool
    {
        if ($this->isLegacy($request)) {
            return true;
        }
        $actor = $this->actor($request);
        return $actor !== null && ($actor->isAdmin() || (int) $actor->getKey() === (int) $usrNo);
    }

    protected function forbiddenEmployee(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'forbidden_employee',
            'message' => 'These records belong to another employee.',
        ], 403);
    }
}
