<?php

namespace App\Modules\Licensing;

use App\Modules\Licensing\Services\ClockGuard;
use App\Modules\Licensing\Services\IntegrityCheck;
use App\Modules\Licensing\Services\LicenseStore;
use App\Modules\Licensing\Services\RemoteStatus;
use App\Modules\Licensing\Services\TamperLog;

/**
 * The heart of the gate. Loads the installed license from its copies, verifies
 * the signature, and checks product, host, code integrity, vendor lock and
 * expiry. Returns a LicenseStatus the rest of the app reads from.
 *
 * Singleton: the evaluation is memoised for the request so scattered feature
 * checks are cheap. Disable, never destroy.
 */
class LicenseService
{
    private const KEY = 'license.key';

    private ?LicenseStatus $cached = null;

    public function __construct(
        private readonly LicenseStore $store,
        private readonly RemoteStatus $remote,
        private readonly ClockGuard $clock,
        private readonly TamperLog $log,
        private readonly IntegrityCheck $integrity,
    ) {
    }

    /**
     * Secure by default. The developer bypass applies ONLY when BOTH hold:
     *   - APP_ENV is local or testing, AND
     *   - the app is being served from a local host (localhost/127.0.0.1) or a
     *     console command — i.e. a developer's machine.
     * Only then does LICENSE_ENFORCE (default off) decide.
     *
     * So no single .env edit disables a live install: setting APP_ENV=local on
     * the client's server does nothing, because its web requests arrive on the
     * licensed domain (not localhost) and are still enforced. An APP_ENV of
     * "prod"/"staging"/anything non-local enforces outright.
     */
    public function enforced(): bool
    {
        if (app()->environment(['local', 'testing']) && ! $this->servedFromRealHost()) {
            return (bool) config('license.enforce', false);
        }

        return true;
    }

    /** True when a web request arrives on a real (non-local) host. */
    private function servedFromRealHost(): bool
    {
        if (! app()->bound('request')) {
            return false; // console/CLI: no host to judge by
        }

        $host = LicenseToken::normalizeHost((string) request()->getHost());

        return $host !== '' && ! in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    /** Store a license key string into every copy after verifying it. */
    public function install(string $key): LicenseToken
    {
        $token = LicenseToken::decode($key);
        if ($token === null || ! $token->signatureValid) {
            throw new \InvalidArgumentException('The license key is not valid (signature check failed).');
        }
        if ($token->product() !== '' && $token->product() !== (string) config('license.product')) {
            throw new \InvalidArgumentException('This license is for a different product.');
        }

        $this->store->write(self::KEY, $token->raw);
        $this->clock->touch();
        $this->log->record('installed', [
            'license_id' => $token->licenseId(),
            'customer' => $token->customer(),
            'domains' => $token->domains(),
            'permanent' => $token->isPermanent(),
        ]);
        $this->cached = null;

        return $token;
    }

    /** The authoritative installed token (validly signed, longest-lasting), healed. */
    public function token(): ?LicenseToken
    {
        $best = null;

        foreach ($this->store->values(self::KEY) as $raw) {
            $token = LicenseToken::decode($raw);
            if ($token === null || ! $token->signatureValid) {
                continue;
            }
            if ($best === null || $this->outlasts($token, $best)) {
                $best = $token;
            }
        }

        if ($best !== null) {
            $this->store->heal(self::KEY, $best->raw);
        }

        return $best;
    }

    public function status(): LicenseStatus
    {
        return $this->cached ??= $this->evaluate();
    }

    public function flush(): void
    {
        $this->cached = null;
        $this->integrity->flush();
    }

    /**
     * Guard used inside real features. No-op when enforcement is off or the
     * license is active; otherwise throws (rendered as HTTP 423).
     */
    public function assertActive(?string $feature = null): void
    {
        $status = $this->status();

        if (! $status->allowed() || ($feature !== null && $status->enforced && ! $status->hasFeature($feature))) {
            throw new LicenseException($status);
        }
    }

    public function hasFeature(string $feature): bool
    {
        return $this->status()->hasFeature($feature);
    }

    /** Host the license is checked against: the live request, else config. */
    public function currentHost(): string
    {
        // Artisan commands have no real request; HTTP requests (and the test
        // suite's simulated requests) are checked against their actual host.
        $isCli = app()->runningInConsole() && ! app()->runningUnitTests();
        if (! $isCli && app()->bound('request')) {
            $host = (string) request()->getHost();
            if ($host !== '') {
                return LicenseToken::normalizeHost($host);
            }
        }

        $configured = (string) config('license.domain', '');
        if ($configured === '') {
            $configured = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        }

        return LicenseToken::normalizeHost($configured);
    }

    private function evaluate(): LicenseStatus
    {
        $enforced = $this->enforced();
        $integrity = $this->integrity->verify();
        $details = ['host' => $this->currentHost(), 'integrity' => $integrity['state']];

        $token = $this->token();
        if ($token === null) {
            return LicenseStatus::make(LicenseStatus::MISSING, null, 'No license installed.', enforced: $enforced, details: $details);
        }

        $base = fn (string $state, ?string $reason, ?int $days = null) => LicenseStatus::make(
            $state, $token, $reason, $days, $token->isPermanent(), $token->features(), $enforced, $details
        );

        if ($token->product() !== '' && $token->product() !== (string) config('license.product')) {
            return $base(LicenseStatus::INVALID, 'License is for a different product.');
        }

        if (! $this->hostAllowed($token, $details['host'])) {
            return $base(LicenseStatus::INVALID, 'License is not valid for this host.');
        }

        // Code integrity: required by the signed license, or a present manifest
        // that no longer matches the files.
        $integrityFailed = in_array($integrity['state'], [IntegrityCheck::INVALID, IntegrityCheck::MISMATCH], true)
            || ($token->manifestRequired() && $integrity['state'] !== IntegrityCheck::OK);
        if ($integrityFailed) {
            return $base(LicenseStatus::INVALID, 'Application files do not match the signed manifest.');
        }

        if ($this->remote->lockState($token->licenseId())['locked']) {
            return $base(LicenseStatus::REVOKED, 'License suspended by the vendor.');
        }

        $this->clock->touch();
        $rolledBack = $this->clock->rolledBack();

        $expires = $token->expiresAt();
        if ($token->isPermanent() || $expires === null) {
            return $base(LicenseStatus::VALID, null);
        }

        // Expiry is measured against the trusted clock (never earlier than the
        // latest time already seen), so winding the server clock back does
        // not extend a license.
        $now = $this->clock->trustedNow();
        $graceDays = $token->graceDays() ?? (int) config('license.grace_days', 7);
        $days = (int) floor($now->diffInDays($expires, false));

        if ($now->lessThanOrEqualTo($expires)) {
            return $rolledBack
                ? $base(LicenseStatus::GRACE, 'Server clock is behind the last recorded time.', $days)
                : $base(LicenseStatus::VALID, null, $days);
        }
        if ($now->lessThanOrEqualTo($expires->addDays($graceDays))) {
            return $base(LicenseStatus::GRACE, 'License expired; in grace period.', $days);
        }

        return $base(LicenseStatus::EXPIRED, 'License expired.', $days);
    }

    private function hostAllowed(LicenseToken $token, string $host): bool
    {
        $domains = $token->domains();
        if ($domains === []) {
            return true; // unbound license (not recommended)
        }
        if (in_array($host, $domains, true)) {
            return true;
        }

        // Local development only: never in production.
        return ! app()->environment('production') && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    private function outlasts(LicenseToken $a, LicenseToken $b): bool
    {
        if ($a->isPermanent() !== $b->isPermanent()) {
            return $a->isPermanent();
        }
        $ae = $a->expiresAt();
        $be = $b->expiresAt();
        if ($ae === null || $be === null) {
            return $ae === null && $be !== null;
        }

        return $ae->greaterThan($be);
    }
}
