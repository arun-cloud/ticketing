<?php

namespace App\Modules\Licensing\Services;

use Illuminate\Support\Facades\DB;

/**
 * Keeps each piece of license state (the key, the lock flag, the clock mark)
 * in three independent copies: the database and two files in separate
 * directories. Reads gather every copy; writes fan out to all three. Higher
 * services pick the authoritative value and call heal() to restore the rest,
 * so deleting or editing one copy achieves nothing on its own.
 *
 * The copies are deliberately file+DB and never the app's cache store, so the
 * license layer stays fast and available even when the cache/DB is slow.
 */
final class LicenseStore
{
    // Once the database is seen to be unreachable in this process, skip it for
    // the rest of the request so a down DB never adds its connect-timeout to
    // every license check. The file copies carry on regardless.
    private static bool $dbDown = false;

    private string $dir;

    private string $dir2;

    public function __construct()
    {
        $this->dir = (string) config('license.storage_path', storage_path('app/license'));
        // Second copy in an unrelated directory so one wipe does not take both.
        $this->dir2 = (string) config('license.mirror_path', base_path('bootstrap/cache/.license'));
    }

    /** @return array<string,?string> keyed by source: db | file | mirror */
    public function copies(string $key): array
    {
        return [
            'db' => $this->fromDb($key),
            'file' => $this->fromFile($this->dir, $key),
            'mirror' => $this->fromFile($this->dir2, $key),
        ];
    }

    /** Distinct non-null values currently held for a key. @return string[] */
    public function values(string $key): array
    {
        return array_values(array_unique(array_filter(
            array_values($this->copies($key)),
            static fn ($v) => $v !== null && $v !== ''
        )));
    }

    /** Write the same value to every copy (install or heal). */
    public function write(string $key, string $value): void
    {
        $this->toDb($key, $value);
        $this->toFile($this->dir, $key, $value);
        $this->toFile($this->dir2, $key, $value);
    }

    /** Restore any copy that is missing or differs from the agreed value. */
    public function heal(string $key, string $value): bool
    {
        $healed = false;
        foreach ($this->copies($key) as $current) {
            if ($current !== $value) {
                $healed = true;
                break;
            }
        }

        if ($healed) {
            $this->write($key, $value);
        }

        return $healed;
    }

    public function forget(string $key): void
    {
        try {
            DB::table('license_state')->where('key', $key)->delete();
        } catch (\Throwable) {
        }
        @unlink($this->path($this->dir, $key));
        @unlink($this->path($this->dir2, $key));
    }

    // --- database copy -----------------------------------------------------

    private function fromDb(string $key): ?string
    {
        if (self::$dbDown) {
            return null;
        }
        try {
            $v = DB::table('license_state')->where('key', $key)->value('value');

            return $v !== null ? (string) $v : null;
        } catch (\Throwable) {
            self::$dbDown = true;

            return null;
        }
    }

    private function toDb(string $key, string $value): void
    {
        if (self::$dbDown) {
            return;
        }
        try {
            DB::table('license_state')->updateOrInsert(
                ['key' => $key],
                ['value' => $value, 'updated_at' => now(), 'created_at' => now()]
            );
        } catch (\Throwable) {
            self::$dbDown = true;
        }
    }

    // --- file copies -------------------------------------------------------

    private function fromFile(string $dir, string $key): ?string
    {
        $path = $this->path($dir, $key);
        if (! is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);

        return $raw === false ? null : $raw;
    }

    private function toFile(string $dir, string $key, string $value): void
    {
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        @file_put_contents($this->path($dir, $key), $value, LOCK_EX);
    }

    private function path(string $dir, string $key): string
    {
        return $dir . DIRECTORY_SEPARATOR . sha1($key) . '.bin';
    }
}
