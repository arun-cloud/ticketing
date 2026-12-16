<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    /**
     * Handle an incoming request.
     *
     * Usage:
     * Route::middleware(['auth:sanctum', 'role:admin'])
     * OR
     * Route::middleware([EnsureRole::class . ':admin'])
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $role = $user->role;

        if ($role === null) {
            return response()->json(['error' => 'Access denied. Missing role.'], 403);
        }

        // Allow route usage like:
        // EnsureRole::class . ':student,staff,admin'
        // or:
        // EnsureRole::class . ':student', EnsureRole::class . ':staff'
        $roleList = $roles;
        if (count($roleList) === 1 && is_string($roleList[0]) && str_contains($roleList[0], ',')) {
            $roleList = array_map('trim', explode(',', (string) $roleList[0]));
        }

        // Normalize other role values into the module-level role set:
        // module expects: student | staff | admin
        $normalizedRole = match ($role) {
            'student' => 'student',
            'admin' => 'admin',
            default => 'staff',
        };

        if (!in_array($normalizedRole, $roleList, true)) {
            return response()->json(['error' => 'Access denied.'], 403);
        }

        return $next($request);
    }
}
