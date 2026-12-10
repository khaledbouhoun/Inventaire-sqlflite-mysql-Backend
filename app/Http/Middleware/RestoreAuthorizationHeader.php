<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Some shared hosts (seen on a cPanel/CloudLinux lsapi server, 2026-12-10)
 * drop the "Authorization" request header before PHP runs, whatever
 * .htaccess says. The apps therefore also send the token as
 * "X-Authorization: Bearer <token>". When Authorization is missing, this
 * copies X-Authorization into it, so Sanctum and bearerToken() work as usual.
 * A real Authorization header always wins.
 */
class RestoreAuthorizationHeader
{
    public function handle(Request $request, Closure $next)
    {
        if (!$request->headers->has('Authorization')) {
            $fallback = trim((string) $request->headers->get('X-Authorization', ''));
            if (preg_match('/^Bearer\s+\S+$/i', $fallback)) {
                $request->headers->set('Authorization', $fallback);
            }
        }

        return $next($request);
    }
}
