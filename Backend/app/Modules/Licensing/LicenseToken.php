<?php

namespace App\Modules\Licensing;

use App\Modules\Licensing\Support\Signature;
use Carbon\CarbonImmutable;

/**
 * A license key is a compact, signed token:
 *
 *     base64url(payload-json) . base64url(ed25519-signature)
 *
 * The signature covers the exact payload bytes, so changing any field (the
 * expiry, the domain, the feature list) breaks it. Only the vendor, holding
 * the private key, can mint or extend one.
 */
final class LicenseToken
{
    /**
     * @param  array<string,mixed>  $payload
     */
    private function __construct(
        public readonly array $payload,
        public readonly bool $signatureValid,
        public readonly string $raw,
    ) {
    }

    public static function decode(string $key): ?self
    {
        $key = trim($key);
        if ($key === '' || ! str_contains($key, '.')) {
            return null;
        }

        [$payloadPart, $sigPart] = explode('.', $key, 2);

        $json = Signature::b64decode($payloadPart);
        if ($json === null) {
            return null;
        }

        $payload = json_decode($json, true);
        if (! is_array($payload)) {
            return null;
        }

        $valid = Signature::verify($json, $sigPart);

        return new self($payload, $valid, $key);
    }

    public function licenseId(): string
    {
        return (string) ($this->payload['license_id'] ?? '');
    }

    public function customer(): string
    {
        return (string) ($this->payload['customer'] ?? '');
    }

    public function product(): string
    {
        return (string) ($this->payload['product'] ?? '');
    }

    /** First licensed host (kept for display). */
    public function domain(): string
    {
        return $this->domains()[0] ?? '';
    }

    /**
     * Every host the license covers: the API host plus each frontend host.
     * Accepts the `domains` list, or the older single `domain` field.
     *
     * @return string[]
     */
    public function domains(): array
    {
        $list = $this->payload['domains'] ?? ($this->payload['domain'] ?? []);
        $list = is_array($list) ? $list : [$list];

        return array_values(array_filter(array_map(
            static fn ($d) => self::normalizeHost((string) $d),
            $list
        )));
    }

    /** Signed flag: the app must verify its integrity manifest to run. */
    public function manifestRequired(): bool
    {
        return (bool) ($this->payload['manifest_required'] ?? false);
    }

    public static function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        $host = preg_replace('#^https?://#', '', $host) ?? $host;
        $host = explode('/', $host)[0];
        $host = explode(':', $host)[0];

        return preg_replace('#^www\.#', '', $host) ?? $host;
    }

    /** @return string[] */
    public function features(): array
    {
        $f = $this->payload['features'] ?? [];

        return is_array($f) ? array_values(array_map('strval', $f)) : [];
    }

    public function graceDays(): ?int
    {
        return isset($this->payload['grace_days']) ? (int) $this->payload['grace_days'] : null;
    }

    public function isPermanent(): bool
    {
        return empty($this->payload['expires_at']);
    }

    public function issuedAt(): ?CarbonImmutable
    {
        return $this->parseDate($this->payload['issued_at'] ?? null);
    }

    public function expiresAt(): ?CarbonImmutable
    {
        return $this->parseDate($this->payload['expires_at'] ?? null);
    }

    private function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
