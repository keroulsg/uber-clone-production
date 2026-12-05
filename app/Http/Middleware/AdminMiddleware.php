<?php

namespace App\Http\Middleware;

use App\Services\AuditLogService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated'], 401);
        }

        if (! $user->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Forbidden: admin only'], 403);
        }

        $response = $next($request);

        // Every state-changing admin call is written to the audit log with who, what and from where
        if (! $request->isMethodSafe()) {
            AuditLogService::log('admin_action', $user->id, 'admin', null, null, null, [
                'method' => $request->method(),
                'path' => $request->path(),
                'status' => $response->getStatusCode(),
                'ip' => $request->ip(),
                'input_keys' => array_keys($request->except(['password', 'password_confirmation'])),
            ]);
        }

        return $response;
    }
}
