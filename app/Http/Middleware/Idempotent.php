<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes POSTs safe to retry. A client sends `Idempotency-Key: <uuid>`; the first request runs,
 * its response is stored for 24h, and any retry with the same key gets the stored response
 * (header `Idempotent-Replay: true`). Same key with a different body is a 422. A retry while
 * the first is still running is a 409. No header means no change in behaviour, so existing
 * clients keep working.
 */
class Idempotent
{
    public function handle(Request $request, Closure $next, string $required = 'optional'): Response
    {
        $key = $request->header('Idempotency-Key');

        if (!$key) {
            if ($required === 'required') {
                return response()->json(['success' => false, 'message' => 'Idempotency-Key header is required'], 400);
            }
            return $next($request);
        }

        if (!preg_match('/^[A-Za-z0-9._\-]{8,100}$/', $key)) {
            return response()->json(['success' => false, 'message' => 'Invalid Idempotency-Key'], 400);
        }

        $scope = 'idem:' . ($request->user()?->id ?? $request->ip()) . ':' . $request->method() . ':' . $request->path() . ':' . $key;
        $fingerprint = hash('sha256', $request->getContent() . json_encode($request->allFiles() ? array_keys($request->allFiles()) : []));

        $stored = Cache::get($scope);
        if ($stored) {
            if ($stored['fingerprint'] !== $fingerprint) {
                return response()->json(['success' => false, 'message' => 'Idempotency-Key was already used with a different request'], 422);
            }

            return response($stored['body'], $stored['status'], $stored['headers'])->header('Idempotent-Replay', 'true');
        }

        $lock = Cache::lock($scope . ':lock', 30);
        if (!$lock->get()) {
            return response()->json(['success' => false, 'message' => 'A request with this Idempotency-Key is still being processed'], 409);
        }

        try {
            $response = $next($request);

            // Only successful or client-error outcomes are replayed; 5xx may be retried for real
            if ($response->getStatusCode() < 500) {
                Cache::put($scope, [
                    'fingerprint' => $fingerprint,
                    'status' => $response->getStatusCode(),
                    'body' => $response->getContent(),
                    'headers' => ['Content-Type' => $response->headers->get('Content-Type', 'application/json')],
                ], now()->addHours(24));
            }

            return $response;
        } finally {
            $lock->release();
        }
    }
}
