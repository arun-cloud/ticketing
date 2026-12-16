<?php

namespace App\Modules\Licensing\Services;

use App\Modules\Licensing\Support\Signature;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/**
 * The remote disable lever, in two independent channels — both signed by the
 * vendor, both "disable, never destroy":
 *
 *  1. Push: the vendor sends a signed lock/unlock command to the app
 *     (POST /api/system/command).
 *  2. Pull: the app reads a signed status.json daily from static hosting
 *     (e.g. GitHub Pages). Unreachable => no change; it only ever reacts to a
 *     signed "locked", never to a failed request.
 *
 * A lock from either channel locks the app; only a signed "unlock" (or a
 * newer signed "active" status) clears that channel. Timestamps are monotonic
 * per channel, so a captured old message cannot be replayed to flip state.
 */
class RemoteStatus
{
    private const PUSH = 'license.lock.push';
    private const REMOTE = 'license.lock.remote';

    public function __construct(private readonly LicenseStore $store, private readonly TamperLog $log)
    {
    }

    // --- push channel ------------------------------------------------------

    /**
     * Apply a signed command received over HTTP.
     *
     * @param  array{payload?:array,signature?:string}  $body
     * @return array{ok:bool, message:string}
     */
    public function applyCommand(array $body, string $expectedLicenseId): array
    {
        $payload = $body['payload'] ?? null;
        $sig = (string) ($body['signature'] ?? '');

        if (! is_array($payload) || $sig === '') {
            return ['ok' => false, 'message' => 'Malformed command.'];
        }

        $json = Signature::canonical($payload);
        if (! Signature::verify($json, $sig)) {
            $this->log->record('command_rejected', ['reason' => 'bad_signature']);

            return ['ok' => false, 'message' => 'Invalid signature.'];
        }

        $action = (string) ($payload['action'] ?? '');
        $licenseId = (string) ($payload['license_id'] ?? '');
        $issuedAt = (string) ($payload['issued_at'] ?? '');

        if (! in_array($action, ['lock', 'unlock'], true)) {
            return ['ok' => false, 'message' => 'Unknown action.'];
        }
        if ($expectedLicenseId !== '' && $licenseId !== $expectedLicenseId) {
            return ['ok' => false, 'message' => 'Command is for a different license.'];
        }

        // Anti-replay: must be newer than the command we already hold.
        $current = $this->resolve(self::PUSH);
        if ($current !== null) {
            $prevAt = (string) ($current['payload']['issued_at'] ?? '');
            if ($prevAt !== '' && ! $this->isNewer($issuedAt, $prevAt)) {
                return ['ok' => false, 'message' => 'Stale command ignored.'];
            }
        }

        $doc = json_encode(['payload' => $payload, 'signature' => $sig], JSON_UNESCAPED_SLASHES);
        $this->store->write(self::PUSH, $doc);
        $this->log->record($action === 'lock' ? 'locked' : 'unlocked', ['channel' => 'push', 'at' => $issuedAt]);

        return ['ok' => true, 'message' => $action === 'lock' ? 'Application locked.' : 'Application unlocked.'];
    }

    // --- pull channel ------------------------------------------------------

    public function pull(string $expectedLicenseId): void
    {
        $url = (string) config('license.status_url', '');
        if ($url === '') {
            return;
        }

        try {
            $res = Http::timeout((int) config('license.remote_timeout', 8))->get($url);
            if (! $res->ok()) {
                return;
            }
            $body = $res->json();
        } catch (\Throwable) {
            return; // unreachable => keep running
        }

        if (! is_array($body) || ! isset($body['payload'], $body['signature'])) {
            return;
        }

        $json = Signature::canonical($body['payload']);
        if (! Signature::verify($json, (string) $body['signature'])) {
            $this->log->record('status_rejected', ['reason' => 'bad_signature']);

            return;
        }

        $updatedAt = (string) ($body['payload']['updated_at'] ?? '');
        $current = $this->resolve(self::REMOTE);
        if ($current !== null) {
            $prevAt = (string) ($current['payload']['updated_at'] ?? '');
            if ($prevAt !== '' && ! $this->isNewer($updatedAt, $prevAt)) {
                return; // not newer than what we have
            }
        }

        $doc = json_encode(['payload' => $body['payload'], 'signature' => $body['signature']], JSON_UNESCAPED_SLASHES);
        $this->store->write(self::REMOTE, $doc);

        $state = $this->remoteStateFor($body['payload'], $expectedLicenseId);
        $this->log->record('status_pulled', ['state' => $state, 'at' => $updatedAt]);
    }

    // --- combined view -----------------------------------------------------

    /** @return array{locked:bool, channel:?string, at:?string} */
    public function lockState(string $expectedLicenseId): array
    {
        $push = $this->resolve(self::PUSH);
        if ($push !== null && ($push['payload']['action'] ?? '') === 'lock') {
            return ['locked' => true, 'channel' => 'push', 'at' => (string) ($push['payload']['issued_at'] ?? '')];
        }

        $remote = $this->resolve(self::REMOTE);
        if ($remote !== null && $this->remoteStateFor($remote['payload'], $expectedLicenseId) === 'locked') {
            return ['locked' => true, 'channel' => 'remote', 'at' => (string) ($remote['payload']['updated_at'] ?? '')];
        }

        return ['locked' => false, 'channel' => null, 'at' => null];
    }

    /**
     * The raw signed document that currently establishes a lock, so a client
     * (e.g. the frontend) can verify it independently of this backend. Returns
     * null when not locked.
     */
    public function rawLockDoc(string $expectedLicenseId): ?string
    {
        $push = $this->resolve(self::PUSH);
        if ($push !== null && ($push['payload']['action'] ?? '') === 'lock') {
            return json_encode(['payload' => $push['payload'], 'signature' => $push['signature']], JSON_UNESCAPED_SLASHES);
        }

        $remote = $this->resolve(self::REMOTE);
        if ($remote !== null && $this->remoteStateFor($remote['payload'], $expectedLicenseId) === 'locked') {
            return json_encode(['payload' => $remote['payload'], 'signature' => $remote['signature']], JSON_UNESCAPED_SLASHES);
        }

        return null;
    }

    private function remoteStateFor(array $payload, string $licenseId): string
    {
        $licenses = $payload['licenses'] ?? [];
        if (! is_array($licenses)) {
            return 'active';
        }

        return (string) ($licenses[$licenseId] ?? 'active') === 'locked' ? 'locked' : 'active';
    }

    /**
     * Resolve the authoritative copy for a channel: among all stored copies,
     * keep the validly-signed one with the newest timestamp, and heal.
     *
     * @return array{payload:array, signature:string}|null
     */
    private function resolve(string $key): ?array
    {
        $best = null;
        $bestAt = null;
        $bestDoc = null;

        foreach ($this->store->values($key) as $doc) {
            $parsed = json_decode($doc, true);
            if (! is_array($parsed) || ! isset($parsed['payload'], $parsed['signature'])) {
                continue;
            }
            if (! Signature::verify(Signature::canonical($parsed['payload']), (string) $parsed['signature'])) {
                continue;
            }
            $at = (string) ($parsed['payload']['issued_at'] ?? $parsed['payload']['updated_at'] ?? '');
            if ($best === null || $this->isNewer($at, (string) $bestAt)) {
                $best = $parsed;
                $bestAt = $at;
                $bestDoc = $doc;
            }
        }

        if ($bestDoc !== null) {
            $this->store->heal($key, $bestDoc);
        }

        return $best;
    }

    private function isNewer(string $a, string $b): bool
    {
        if ($b === '') {
            return true;
        }
        try {
            return CarbonImmutable::parse($a)->greaterThan(CarbonImmutable::parse($b));
        } catch (\Throwable) {
            return false;
        }
    }
}
