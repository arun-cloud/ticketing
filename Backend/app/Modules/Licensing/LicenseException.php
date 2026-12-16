<?php

namespace App\Modules\Licensing;

use RuntimeException;

/**
 * Thrown by feature-coupled guards (ticket creation, approvals, bulk actions,
 * reports) when the license is not active. Carries the evaluated status so
 * the handler can render the right message. Disable, never destroy.
 */
final class LicenseException extends RuntimeException
{
    public function __construct(public readonly LicenseStatus $status)
    {
        parent::__construct('License inactive: ' . $status->state);
    }
}
