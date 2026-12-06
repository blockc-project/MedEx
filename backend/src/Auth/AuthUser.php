<?php

declare(strict_types=1);

namespace MedEx\Auth;

/**
 * The signed-in user for the current request (loaded fresh from the database on every request,
 * so a suspension or role change takes effect immediately).
 */
final class AuthUser
{
    /**
     * @param string[] $grant  permission codes the Admin added for this user
     * @param string[] $revoke permission codes the Admin removed for this user
     */
    public function __construct(
        public readonly int $userId,
        public readonly string $role,
        public readonly string $status,
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly array $grant = [],
        public readonly array $revoke = []
    ) {
    }

    public function isApprovedAdmin(): bool
    {
        return $this->role === 'admin' && $this->status === 'approved';
    }

    public function isApproved(): bool
    {
        return $this->status === 'approved';
    }

    public function is(string ...$roles): bool
    {
        return in_array($this->role, $roles, true);
    }

    public function can(string $permission): bool
    {
        return Rbac::hasPermission($this->role, $this->status, $permission, $this->grant, $this->revoke);
    }

    public function fullName(): string
    {
        return trim($this->firstName . ' ' . $this->lastName);
    }
}
