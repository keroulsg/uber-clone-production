<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Trusts the proxies listed in TRUSTED_PROXIES (read from config, so it also works with config:cache). */
class TrustConfiguredProxies
{
    public function handle(Request $request, Closure $next): Response
    {
        $proxies = config('security.trusted_proxies');
        if ($proxies) {
            Request::setTrustedProxies(
                $proxies === '*' ? ['0.0.0.0/0', '::/0'] : array_map('trim', explode(',', $proxies)),
                Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO
            );
        }

        return $next($request);
    }
}
