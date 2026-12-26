<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Gzips pages and Inertia/JSON data; the asset list alone is over 1 MB of text. */
class CompressResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // Downloads and streams return false here and are left alone.
        $body = $response->getContent();
        $type = (string) $response->headers->get('Content-Type');

        if ($body !== false && strlen($body) > 2048
            && preg_match('#^(text/html|application/json)#i', $type)
            && !$response->headers->has('Content-Encoding')
            && in_array('gzip', $request->getEncodings(), true)) {
            $response->setContent(gzencode($body, 5));
            $response->headers->set('Content-Encoding', 'gzip');
            $response->headers->set('Content-Length', (string) strlen($response->getContent()));
            $response->setVary('Accept-Encoding', false);
        }

        return $response;
    }
}
