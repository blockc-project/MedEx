<?php

declare(strict_types=1);

namespace MedEx\Auth;

/**
 * Passwords are hashed with PHP's password_hash() (bcrypt) and checked with password_verify().
 * Only the hash is stored in users.password_hash; plain-text passwords are never saved.
 */
final class PasswordHasher
{
    public function hash(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public function verify(string $password, ?string $storedHash): bool
    {
        if ($password === '' || $storedHash === null || $storedHash === '') {
            return false;
        }
        // Hashes made by the old Node server ("scrypt:...") cannot be checked by PHP.
        // Those users must reset their password (demo data is re-imported with bcrypt hashes).
        if (str_starts_with($storedHash, 'scrypt:')) {
            return false;
        }
        return password_verify($password, $storedHash);
    }

    /** True when the hash should be upgraded (PHP raised its default cost or algorithm). */
    public function needsRehash(string $storedHash): bool
    {
        return password_needs_rehash($storedHash, PASSWORD_DEFAULT);
    }
}
