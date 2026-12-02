<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Refuses oversized JSON bodies early. Multipart uploads are limited by their own validation rules. */
class LimitJsonBodySize
{
    public function handle(Request $request, Closure $next): Response
    {
        $limit = (int) config('security.max_json_kb', 256) * 1024;
        $length = (int) $request->header('Content-Length', 0);
        if (! $request->isMethodSafe() && ! str_starts_with((string) $request->header('Content-Type'), 'multipart/')
            && ($length > $limit || strlen($request->getContent()) > $limit)) {
            return response()->json(['success' => false, 'message' => 'Request body too large', 'code' => 'PAYLOAD_TOO_LARGE'], 413);
        }

        return $next($request);
    }
}
