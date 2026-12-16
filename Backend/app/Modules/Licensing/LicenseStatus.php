<?php

namespace App\Modules\Licensing;

/**
 * The outcome of evaluating the installed license. Immutable snapshot read by
 * the middleware, the feature guards, the API, the status command and the
 * frontends.
 */
final class LicenseStatus
{
    public const VALID = 'valid';       // active
    public const GRACE = 'grace';       // usable, with a warning (expired in grace, clock behind)
    public const EXPIRED = 'expired';   // expiry + grace elapsed
    public const INVALID = 'invalid';   // wrong product/host, or files changed
    public const REVOKED = 'revoked';   // suspended by the vendor
    public const MISSING = 'missing';   // no license installed

    /**
     * @param  string[]  $features
     * @param  array<string,mixed>  $details
     */
    private function __construct(
        public readonly string $state,
        public readonly ?LicenseToken $token,
        public readonly ?string $reason,
        public readonly ?int $daysRemaining,
        public readonly bool $permanent,
        public readonly array $features,
        public readonly bool $enforced,
        public readonly array $details,
    ) {
    }

    public static function make(
        string $state,
        ?LicenseToken $token = null,
        ?string $reason = null,
        ?int $daysRemaining = null,
        bool $permanent = false,
        array $features = [],
        bool $enforced = true,
        array $details = [],
    ): self {
        return new self($state, $token, $reason, $daysRemaining, $permanent, $features, $enforced, $details);
    }

    public function allowed(): bool
    {
        return ! $this->enforced || in_array($this->state, [self::VALID, self::GRACE], true);
    }

    public function hasFeature(string $feature): bool
    {
        return $this->features === [] || in_array($feature, $this->features, true);
    }

    /** Shape returned to the frontends (which re-verify the signed token). */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'allowed' => $this->allowed(),
            'permanent' => $this->permanent,
            'daysRemaining' => $this->daysRemaining,
            'customer' => $this->token?->customer(),
            'licenseId' => $this->token?->licenseId(),
            'domains' => $this->token?->domains() ?? [],
            'expiresAt' => $this->token?->expiresAt()?->toIso8601String(),
            'features' => $this->features,
            'enforced' => $this->enforced,
        ];
    }
}
