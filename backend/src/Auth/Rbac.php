<?php

declare(strict_types=1);

namespace MedEx\Auth;

/**
 * Role-based access control: which permissions each role has by default,
 * plus per-user grant/revoke overrides set by the Admin.
 */
final class Rbac
{
    public const PUBLIC_REGISTRATION_ROLES = ['resident', 'merchant', 'rider'];
    public const INTERNAL_DEPARTMENT_ROLES = ['delivery_manager', 'coupon_handler', 'inventory_manager', 'customer_service'];
    public const INTERNAL_ADMIN_ROLES = ['admin', 'delivery_manager', 'coupon_handler', 'inventory_manager', 'customer_service'];

    /** Every permission code the Admin may grant or revoke. */
    public const PERMISSION_CODES = [
        'internal_accounts:read', 'internal_accounts:create', 'internal_accounts:manage_permissions',
        'system_settings:manage', 'users:verify_partners', 'users:suspend_any', 'audit_logs:read', 'zones:manage',
        'deliveries:read_all', 'deliveries:assign_rider', 'deliveries:manage_own',
        'riders:read_all', 'riders:manage_operational_status', 'riders:suspend_scoped',
        'coupons:read_public', 'coupons:claim', 'coupons:read_all', 'coupons:create', 'coupons:update',
        'coupons:delete', 'coupons:view_redemptions', 'coupons:view_analytics',
        'stores:read_all', 'products:read_all', 'products:manage_own',
        'inventory:read_oversight', 'inventory:read_history', 'inventory:view_analytics',
        'feedback:submit', 'feedback:read_all', 'feedback:moderate',
        'complaints:respond_store', 'complaints:escalate', 'complaints:manage_cs', 'complaints:view_analytics',
        'returns:request', 'returns:respond_store', 'returns:escalate', 'returns:resolve_dispute', 'returns:read_oversight',
        'orders:place', 'orders:read_all', 'orders:manage_store', 'prescriptions:review',
        'emergency:trigger', 'emergency:verify',
    ];

    public const ROLE_PERMISSIONS = [
        'resident' => [
            'coupons:read_public', 'coupons:claim', 'orders:place', 'feedback:submit',
            'complaints:escalate', 'returns:request', 'returns:escalate', 'emergency:trigger',
        ],
        'merchant' => [
            'products:manage_own', 'orders:manage_store', 'prescriptions:review',
            'complaints:respond_store', 'returns:respond_store', 'inventory:read_history',
        ],
        'rider' => ['deliveries:manage_own'],
        'admin' => [
            'internal_accounts:read', 'internal_accounts:create', 'internal_accounts:manage_permissions',
            'system_settings:manage', 'users:verify_partners', 'users:suspend_any', 'audit_logs:read', 'zones:manage',
            'deliveries:read_all', 'deliveries:assign_rider', 'riders:read_all', 'riders:manage_operational_status',
            'riders:suspend_scoped', 'coupons:read_public', 'coupons:read_all', 'coupons:create', 'coupons:update',
            'coupons:delete', 'coupons:view_redemptions', 'coupons:view_analytics', 'stores:read_all',
            'products:read_all', 'inventory:read_oversight', 'inventory:read_history', 'inventory:view_analytics',
            'feedback:read_all', 'feedback:moderate', 'complaints:manage_cs', 'complaints:view_analytics',
            'returns:read_oversight', 'returns:resolve_dispute', 'orders:read_all', 'emergency:verify',
        ],
        'delivery_manager' => [
            'deliveries:read_all', 'deliveries:assign_rider', 'riders:read_all',
            'riders:manage_operational_status', 'riders:suspend_scoped',
        ],
        'coupon_handler' => [
            'coupons:read_public', 'coupons:read_all', 'coupons:create', 'coupons:update', 'coupons:delete',
            'coupons:view_redemptions', 'coupons:view_analytics', 'stores:read_all',
        ],
        'inventory_manager' => [
            'stores:read_all', 'products:read_all', 'inventory:read_oversight',
            'inventory:read_history', 'inventory:view_analytics',
        ],
        'customer_service' => [
            'feedback:read_all', 'feedback:moderate', 'complaints:manage_cs', 'complaints:view_analytics',
            'returns:read_oversight', 'returns:resolve_dispute', 'stores:read_all',
        ],
    ];

    public static function canRegisterPublicly(string $role): bool
    {
        return in_array($role, self::PUBLIC_REGISTRATION_ROLES, true);
    }

    public static function isInternalAdminRole(string $role): bool
    {
        return in_array($role, self::INTERNAL_ADMIN_ROLES, true);
    }

    public static function isKnownPermission(string $code): bool
    {
        return in_array($code, self::PERMISSION_CODES, true);
    }

    /** Only an approved Admin can create department accounts (not another Admin). */
    public static function canAdminCreateRole(string $actorRole, string $actorStatus, string $targetRole): bool
    {
        return $actorRole === 'admin' && $actorStatus === 'approved'
            && in_array($targetRole, self::INTERNAL_DEPARTMENT_ROLES, true);
    }

    /**
     * @param string[] $grant
     * @param string[] $revoke
     * @return string[]
     */
    public static function effectivePermissions(string $role, array $grant = [], array $revoke = []): array
    {
        $set = array_fill_keys(self::ROLE_PERMISSIONS[$role] ?? [], true);
        foreach ($grant as $p) {
            $set[$p] = true;
        }
        if ($role !== 'admin') {
            foreach ($revoke as $p) {
                unset($set[$p]);
            }
        }
        return array_keys($set);
    }

    public static function hasPermission(string $role, string $status, string $permission, array $grant = [], array $revoke = []): bool
    {
        if ($status === 'suspended' || $status === 'rejected') {
            return false;
        }
        if ($role === 'admin' && $status === 'approved') {
            return true;
        }
        if (self::isInternalAdminRole($role) && $status !== 'approved') {
            return false;
        }
        return in_array($permission, self::effectivePermissions($role, $grant, $revoke), true);
    }
}
