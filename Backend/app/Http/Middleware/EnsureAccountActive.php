<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks suspended accounts on every API request, even if they still hold a token
 * issued before the suspension (tokens are also revoked when an account is suspended).
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        // Resolve the caller through Sanctum (Bearer token or SPA session). Unauthenticated
        // requests pass through untouched; the route's own auth middleware handles them.
        $user = Auth::guard('sanctum')->user();

        if ($user && method_exists($user, 'isSuspended') && $user->isSuspended()) {
            return response()->json(['message' => 'This account has been suspended.', 'code' => 'account_suspended'], 403);
        }

        return $next($request);
    }
}
