<?php

namespace App\Support;

use App\Modules\Licensing\LicenseService;

/**
 * Lightweight runtime assurance placed at the top of value-bearing controllers.
 *
 * This is deliberately REDUNDANT with the global EnsureLicensed middleware:
 * if that single middleware is ever removed or bypassed, these in-controller
 * calls still refuse to run a locked application (HTTP 423). There is no one
 * switch to flip — enforcement lives in several independent places.
 *
 * No-op when enforcement is off (local/testing), so day-to-day development and
 * the test suite are unaffected. Its real strength is realised once the files
 * holding these calls are encoded (see vendor HARDENING/02-ioncube-encoding).
 */
final class RuntimeGuard
{
    /** Throws LicenseException (rendered as 423) when the app is not active. */
    public static function ensure(?string $feature = null): void
    {
        app(LicenseService::class)->assertActive($feature);
    }
}
