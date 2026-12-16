<?php

namespace App\Modules\Licensing\Support;

/**
 * The vendor's Ed25519 public key. It can only VERIFY signatures, never create
 * them, so it is not a secret. Its integrity is protected by the signed
 * integrity manifest (this file is one of the hashed files), not by obscurity.
 *
 * VENDOR: replace KEY with your own public key before delivery
 * (vendor tool: `php license-tool.php embed-key`).
 */
final class PublicKey
{
    public const KEY = 'lguqIVPAuBcJelezJs+FdN1JpExV6cKUPIyx0FzCxHY=';
}
