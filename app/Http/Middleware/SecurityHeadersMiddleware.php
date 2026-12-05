<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeadersMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // Ensure we are working with a Symfony response object that supports headers
        if (method_exists($response, 'header') || (isset($response->headers) && method_exists($response->headers, 'set'))) {
            $headers = method_exists($response, 'header') ? null : $response->headers;

            $set = function ($key, $value) use ($response, $headers) {
                if ($headers) {
                    $headers->set($key, $value);
                } else {
                    $response->header($key, $value);
                }
            };

            // Set secure headers
            $set('X-Frame-Options', 'DENY');
            $set('X-Content-Type-Options', 'nosniff');
            $set('Referrer-Policy', 'strict-origin-when-cross-origin');
            $set('Permissions-Policy', 'geolocation=(self), camera=(), microphone=()');

            // Content-Security-Policy: safe for API and SPAs (with Vite support)
            // worker-src blob: is required by MapLibre (it builds its tile worker from a blob)
            $csp = "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; worker-src 'self' blob:; child-src 'self' blob:; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; connect-src 'self' ws: wss: http: https:; font-src 'self' data:; frame-ancestors 'none';";
            // JSON API responses never need to load anything
            if ($request->is('api/*')) {
                $csp = "default-src 'none'; frame-ancestors 'none'";
            }
            $set('Content-Security-Policy', $csp);
            $set('Cross-Origin-Resource-Policy', 'same-site');
            $set('Cross-Origin-Opener-Policy', 'same-origin');
            $set('Cache-Control', $request->is('api/*') ? 'no-store' : ($response->headers->get('Cache-Control') ?: 'no-cache, private'));

            // Strict-Transport-Security only on secure HTTPS requests
            if ($request->isSecure()) {
                $set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
            }
        }

        return $response;
    }
}
