<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Gzip-compresses large JSON responses when the client accepts gzip.
 * Skips responses that are already encoded, streamed, small, or when
 * PHP output compression (zlib / ob_gzhandler) is already active.
 */
class GzipResponse
{
    private const MIN_BYTES = 1024;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (!function_exists('gzencode')
            || $response instanceof StreamedResponse
            || $response instanceof BinaryFileResponse
            || $response->headers->has('Content-Encoding')
            || stripos((string) $request->header('Accept-Encoding'), 'gzip') === false
            || filter_var(ini_get('zlib.output_compression'), FILTER_VALIDATE_BOOLEAN)
            || in_array('ob_gzhandler', ob_list_handlers(), true)
        ) {
            return $response;
        }

        $type = (string) $response->headers->get('Content-Type');
        if (stripos($type, 'json') === false) {
            return $response;
        }

        $content = $response->getContent();
        if ($content === false || strlen($content) < self::MIN_BYTES) {
            return $response;
        }

        $compressed = gzencode($content, 5);
        if ($compressed === false) {
            return $response;
        }

        $response->setContent($compressed);
        $response->headers->set('Content-Encoding', 'gzip');
        $response->headers->set('Content-Length', (string) strlen($compressed));
        $vary = $response->headers->get('Vary');
        $response->headers->set('Vary', $vary ? $vary . ', Accept-Encoding' : 'Accept-Encoding');

        return $response;
    }
}
