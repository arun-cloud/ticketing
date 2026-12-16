<?php

namespace App\Modules\Licensing\Support;

/**
 * Verifies Ed25519 signatures with the vendor public key (verify-only) and
 * produces the canonical JSON form that signed documents use.
 */
final class Signature
{
    public static function verify(string $message, string $signatureB64): bool
    {
        $key = app(KeyRing::class)->publicKey();
        if ($key === null) {
            return false;
        }

        $sig = self::b64decode($signatureB64);
        if ($sig === null || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }

        try {
            return sodium_crypto_sign_verify_detached($sig, $message, $key);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Deterministic JSON (keys sorted recursively, no escaped slashes or
     * unicode). The vendor tool and the frontends produce the same bytes.
     */
    public static function canonical(array $payload): string
    {
        self::ksortRecursive($payload);

        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** Decode base64, accepting url-safe and unpadded variants. */
    public static function b64decode(string $value): ?string
    {
        $value = strtr(trim($value), '-_', '+/');
        $pad = strlen($value) % 4;
        if ($pad > 0) {
            $value .= str_repeat('=', 4 - $pad);
        }

        $raw = base64_decode($value, true);

        return $raw === false ? null : $raw;
    }

    private static function ksortRecursive(array &$arr): void
    {
        if (! array_is_list($arr)) {
            ksort($arr);
        }
        foreach ($arr as &$v) {
            if (is_array($v)) {
                self::ksortRecursive($v);
            }
        }
    }
}
