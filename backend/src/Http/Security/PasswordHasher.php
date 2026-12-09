<?php

declare(strict_types=1);

namespace App\Http\Security;

use InvalidArgumentException;
use RuntimeException;

/**
 * Password hashing and verification strictly enforcing Argon2id.
 */
final class PasswordHasher
{
    public function hash(string $plainPassword): string
    {
        if ($plainPassword === '') {
            throw new InvalidArgumentException('La contraseña no puede estar vacía.');
        }

        $hash = password_hash($plainPassword, PASSWORD_ARGON2ID);
        if (!is_string($hash) || $hash === '') {
            throw new RuntimeException('No se pudo generar el hash Argon2id.');
        }

        return $hash;
    }

    public function verify(string $plainPassword, string $hash): bool
    {
        if ($plainPassword === '' || $hash === '') {
            return false;
        }

        return password_verify($plainPassword, $hash);
    }

    public function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, PASSWORD_ARGON2ID);
    }
}
