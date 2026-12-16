<?php

namespace App\Modules\Licensing\Support;

/**
 * Supplies the verification key. Bound as a singleton in the container so
 * tests can substitute a key pair generated at runtime (no private key ever
 * needs to live in the repository).
 */
class KeyRing
{
    private ?string $raw;

    public function __construct(?string $base64 = null)
    {
        $decoded = base64_decode($base64 ?? PublicKey::KEY, true);
        $this->raw = ($decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) ? $decoded : null;
    }

    /** Raw 32-byte Ed25519 public key, or null if the embedded value is malformed. */
    public function publicKey(): ?string
    {
        return $this->raw;
    }
}
