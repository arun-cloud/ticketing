<?php

namespace App\Modules\Licensing\Services;

use App\Modules\Licensing\Support\Signature;

/**
 * Verifies the app's license code against the vendor-signed integrity
 * manifest (a list of sha256 file hashes produced by the vendor tool). An
 * edited or removed protected file is reported as a mismatch; the license
 * service then fails closed (locked, never deleted).
 *
 * Whether the manifest is mandatory is decided by the signed license
 * (`manifest_required`), so deleting the manifest file does not switch the
 * check off.
 */
class IntegrityCheck
{
    public const OK = 'ok';
    public const MISSING = 'missing';     // no manifest file
    public const INVALID = 'invalid';     // unreadable or bad signature
    public const MISMATCH = 'mismatch';   // a protected file changed or is gone

    /** @var array{state:string, file:?string, files:int}|null */
    private ?array $result = null;

    public function __construct(private readonly TamperLog $log)
    {
    }

    /** @return array{state:string, file:?string, files:int} */
    public function verify(): array
    {
        return $this->result ??= $this->run();
    }

    public function flush(): void
    {
        $this->result = null;
    }

    /** @return array{state:string, file:?string, files:int} */
    private function run(): array
    {
        $path = (string) config('license.manifest_path', base_path('license.manifest'));
        if (! is_file($path)) {
            return ['state' => self::MISSING, 'file' => null, 'files' => 0];
        }

        $doc = json_decode((string) @file_get_contents($path), true);
        if (! is_array($doc) || ! is_array($doc['payload'] ?? null) || ! is_string($doc['signature'] ?? null)
            || ! Signature::verify(Signature::canonical($doc['payload']), $doc['signature'])) {
            $this->log->record('manifest_invalid', []);

            return ['state' => self::INVALID, 'file' => null, 'files' => 0];
        }

        $files = $doc['payload']['files'] ?? [];
        if (! is_array($files) || $files === []) {
            return ['state' => self::INVALID, 'file' => null, 'files' => 0];
        }

        $base = rtrim(base_path(), '/\\');
        foreach ($files as $rel => $expected) {
            $full = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, (string) $rel);
            $actual = is_file($full) ? self::fileHash($full) : null;

            if ($actual === null || ! hash_equals((string) $expected, $actual)) {
                $this->log->record('manifest_mismatch', ['file' => (string) $rel]);

                return ['state' => self::MISMATCH, 'file' => (string) $rel, 'files' => count($files)];
            }
        }

        return ['state' => self::OK, 'file' => null, 'files' => count($files)];
    }

    /**
     * sha256 of the file with line endings normalised to LF, so a checkout that
     * converts CRLF/LF (git on Windows vs Linux) does not look like an edit.
     * Must match the vendor tool's file_hash().
     */
    public static function fileHash(string $path): string
    {
        return hash('sha256', str_replace("\r\n", "\n", (string) file_get_contents($path)));
    }
}
