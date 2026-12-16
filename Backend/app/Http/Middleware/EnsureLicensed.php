<?php

namespace App\Http\Middleware;

use App\Modules\Licensing\LicenseService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Global license gate for the API. When the license is not active it
 * short-circuits with HTTP 423 (Locked) and a clear JSON body — it never
 * deletes or corrupts anything. A small allowlist stays reachable so the
 * client can sign in, read the license state, and export their own data.
 */
class EnsureLicensed
{
    /**
     * Paths (relative to /api) that must work even while locked.
     *
     * @var string[]
     */
    private array $allow = [
        'health',
        'auth/token',     // sign in (to reach the lock screen + export)
        'auth/logout',
        'me',             // load current user on the lock screen
        'admin/me/permissions', // admin app loads this before the lock screen
        'system/command', // vendor lock/unlock intake
        'system/status', // read license state
        'system/export',  // read-only data export while locked
    ];

    public function __construct(private readonly LicenseService $license)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->license->enforced()) {
            return $next($request);
        }

        if ($this->isAllowed($request)) {
            return $next($request);
        }

        $status = $this->license->status();
        if ($status->allowed()) {
            return $next($request);
        }

        // Neutral wording: users see only that the system is unavailable.
        return response()->json([
            'error' => [
                'code' => 'service_unavailable',
                'message' => __('This system is currently unavailable. Please contact the system administrator.'),
            ],
        ], Response::HTTP_LOCKED); // 423
    }

    private function isAllowed(Request $request): bool
    {
        $path = ltrim($request->path(), '/');          // e.g. "api/tickets"
        $path = preg_replace('#^api/#', '', $path) ?? $path;

        // Exact matches only: allowing "me" must not also open "me/avatar".
        return in_array($path, $this->allow, true);
    }
}
