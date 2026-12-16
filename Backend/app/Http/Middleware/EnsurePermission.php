<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    /**
     * Usage:
     * Route::middleware(['auth:sanctum', EnsurePermission::class . ':admin.users.manage'])->group(...)
     */
    public function handle(Request $request, Closure $next, ...$permissions): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $permissionList = $permissions;
        if (count($permissionList) === 1 && is_string($permissionList[0]) && str_contains($permissionList[0], ',')) {
            $permissionList = array_map('trim', explode(',', (string) $permissionList[0]));
        }

        foreach ($permissionList as $permissionName) {
            if (is_string($permissionName) && $permissionName !== '' && $user->hasPermission($permissionName)) {
                return $next($request);
            }
        }

        return response()->json(['error' => 'Access denied.'], 403);
    }
}
