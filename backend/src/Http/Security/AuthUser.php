<?php

declare(strict_types=1);

namespace App\Http\Security;

/**
 * Authenticated principal attached to PSR-7 requests after session verification.
 */
final readonly class AuthUser
{
    public function __construct(
        public int $id,
        public string $nombre,
        public string $email,
        public Role $rol,
    ) {
    }
}
