<?php

namespace App\Modules\Licensing\Services;

use Carbon\CarbonImmutable;

/**
 * Remembers the latest moment the app has seen so a server clock wound back
 * (to make an expired license look current) is detected. The mark is kept in
 * every store copy and only rewritten when it is more than an hour old, so
 * normal requests cause no writes.
 */
class ClockGuard
{
    private const KEY = 'license.clock';

    private const WRITE_EVERY_MINUTES = 60;

    private ?CarbonImmutable $mark = null;

    private bool $loaded = false;

    public function __construct(private readonly LicenseStore $store, private readonly TamperLog $log)
    {
    }

    public function highWaterMark(): ?CarbonImmutable
    {
        if ($this->loaded) {
            return $this->mark;
        }

        foreach ($this->store->values(self::KEY) as $value) {
            try {
                $ts = CarbonImmutable::parse($value);
            } catch (\Throwable) {
                continue;
            }
            if ($this->mark === null || $ts->greaterThan($this->mark)) {
                $this->mark = $ts;
            }
        }
        $this->loaded = true;

        return $this->mark;
    }

    /** Advance the mark when it is stale; heal copies to the latest value. */
    public function touch(): void
    {
        $now = CarbonImmutable::now();
        $mark = $this->highWaterMark();

        if ($mark === null || $now->greaterThan($mark->addMinutes(self::WRITE_EVERY_MINUTES))) {
            $this->store->write(self::KEY, $now->toIso8601String());
            $this->mark = $now;
        }
    }

    /**
     * True when the clock is well behind the recorded mark. The tolerance
     * absorbs drift and time-zone mistakes; the caller decides the response.
     */
    public function rolledBack(int $toleranceHours = 24): bool
    {
        $mark = $this->highWaterMark();
        if ($mark === null) {
            return false;
        }

        if (CarbonImmutable::now()->lessThan($mark->subHours($toleranceHours))) {
            $this->log->record('clock_rollback', [
                'now' => CarbonImmutable::now()->toIso8601String(),
                'mark' => $mark->toIso8601String(),
            ]);

            return true;
        }

        return false;
    }

    /** Effective "now" for expiry checks: never earlier than the mark. */
    public function trustedNow(): CarbonImmutable
    {
        $now = CarbonImmutable::now();
        $mark = $this->highWaterMark();

        return ($mark !== null && $mark->greaterThan($now)) ? $mark : $now;
    }
}
