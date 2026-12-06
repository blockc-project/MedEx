<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Auth\Rbac;
use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Support\Val;

/**
 * Module 9 (Admin): approving/suspending accounts, roles, internal department accounts,
 * per-user permission overrides and service barangays.
 */
final class AdminController extends Controller
{
    private const ALL_ROLES = ['resident', 'merchant', 'rider', 'admin', 'delivery_manager', 'coupon_handler', 'inventory_manager', 'customer_service'];

    /** PATCH /api/admin/users/{id}/status — approve, reject, suspend (documents must be checked first). */
    public function setUserStatus(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->isApprovedAdmin()) {
            $this->fail(403, 'Only approved administrators can change account status.');
        }
        $targetId = $request->intParam('id');
        $status = $request->input('status');
        if (!in_array($status, ['pending', 'approved', 'rejected', 'suspended'], true)) {
            $this->fail(400, 'Invalid account status.');
        }
        $documentsVerified = $request->input('documentsVerified');
        $role = $this->db->scalar('SELECT role FROM users WHERE user_id = ? LIMIT 1', [$targetId]);
        $now = Database::now();

        if ($role === 'merchant' && $status === 'approved') {
            if ($documentsVerified === false) {
                $this->fail(400, 'Admin must confirm Business Permit and Government-Issued ID verification before approving a merchant.');
            }
            $this->db->execute('UPDATE merchant_profiles SET documents_verified_at = ?, documents_verified_by = ? WHERE user_id = ?', [$now, $user->userId, $targetId]);
        }
        if ($role === 'rider' && $status === 'approved') {
            if ($documentsVerified === false) {
                $this->fail(400, "Admin must confirm Driver's License ID and Vehicle Registration Document verification before approving a rider.");
            }
            $this->db->execute('UPDATE rider_profiles SET documents_verified_at = ?, documents_verified_by = ? WHERE user_id = ?', [$now, $user->userId, $targetId]);
        }
        $reason = $request->input('reason');
        $this->db->execute(
            'UPDATE users SET status = ?, status_reason = ? WHERE user_id = ?',
            [$status, Val::bool($reason) ? mb_substr((string) $reason, 0, 300) : null, $targetId]
        );
        if ($status !== 'approved') {
            $this->container->tokens()->revokeAllForUser($targetId); // sign them out everywhere
        }
        $this->realtime->sync('inventory');
        return $this->ok();
    }

    /** PATCH /api/admin/users/{id}/role */
    public function setUserRole(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->isApprovedAdmin()) {
            $this->fail(403, 'Only approved administrators can change account roles.');
        }
        $targetId = $request->intParam('id');
        $role = $request->input('role');
        if (!in_array($role, self::ALL_ROLES, true)) {
            $this->fail(400, 'Invalid account role.');
        }
        $this->db->execute('UPDATE users SET role = ? WHERE user_id = ?', [$role, $targetId]);
        $this->container->tokens()->revokeAllForUser($targetId);
        $this->realtime->sync('inventory');
        return $this->ok();
    }

    /** POST /api/admin/internal-accounts — create a Delivery / Coupons / Inventory / Customer Service staff account. */
    public function createInternalAccount(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('internal_accounts:create')) {
            $this->fail(403, 'Only Global Admin can create internal department accounts.');
        }
        $b = $request->body();
        $role = Val::str($b['role'] ?? '');
        if (!Rbac::canAdminCreateRole($user->role, $user->status, $role)) {
            $this->fail(400, 'Internal role must be delivery_manager, coupon_handler, inventory_manager, or customer_service.');
        }
        $first = MedexRules::validatePersonName(Val::str($b['first_name'] ?? ''), 'First Name');
        if (!$first->valid) {
            $this->fail(400, $first->error);
        }
        $last = MedexRules::validatePersonName(Val::str($b['last_name'] ?? ''), 'Last Name');
        if (!$last->valid) {
            $this->fail(400, $last->error);
        }
        $email = strtolower(Val::str($b['email'] ?? ''));
        $emailCheck = MedexRules::validateSignInEmail($email, true);
        if (!$emailCheck->valid) {
            $this->fail(400, $emailCheck->error);
        }
        $password = Val::raw($b['password'] ?? '');
        $pw = MedexRules::validatePasswordStrength($password);
        if (!$pw->valid) {
            $this->fail(400, $pw->error);
        }
        $phone = MedexRules::normalizePhPhoneNumber(Val::str($b['phone_number'] ?? ''));
        if ($phone === null) {
            $this->fail(400, 'Enter a valid Philippine mobile number.');
        }
        $dob = substr(Val::str($b['date_of_birth'] ?? '') ?: '1992-01-01', 0, 10);
        if (!MedexRules::isAtLeast18($dob)) {
            $this->fail(400, 'Staff accounts must be at least 18 years old.');
        }
        $grants = array_values(array_filter(Val::stringList($b['grant_permissions'] ?? null), [Rbac::class, 'isKnownPermission']));
        $department = Val::str($b['department_label'] ?? '') ?: $role;
        $hash = $this->container->passwords()->hash($password);

        try {
            $created = $this->db->transaction(function (Database $db) use ($role, $phone, $email, $hash, $first, $last, $dob, $user, $department, $grants) {
                $now = Database::now();
                $newId = $db->insert(
                    "INSERT INTO users (role, phone_number, email, password_hash, first_name, last_name, date_of_birth, status, created_by_admin_id, department_label, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, 'approved', ?, ?, ?)",
                    [$role, $phone, $email, $hash, $first->normalized, $last->normalized, $dob, $user->userId, $department, $now]
                );
                foreach ($grants as $code) {
                    $db->execute(
                        "INSERT INTO user_permission_overrides (user_id, permission_code, effect, granted_by_admin_id, created_at) VALUES (?, ?, 'grant', ?, ?)
                         ON DUPLICATE KEY UPDATE effect = 'grant', granted_by_admin_id = VALUES(granted_by_admin_id)",
                        [$newId, $code, $user->userId, $now]
                    );
                }
                $this->container->audit()->write($user, 'CREATE_INTERNAL_ACCOUNT', 'user', $newId, "Created internal {$role} account for {$email}");
                $row = $db->selectOne('SELECT ' . self::SAFE_USER_COLS . ' FROM users WHERE user_id = ? LIMIT 1', [$newId]);
                $row['permission_overrides'] = ['grant' => $grants, 'revoke' => []];
                return $row;
            });
        } catch (\PDOException $e) {
            if (self::isDuplicateKey($e)) {
                $this->fail(409, 'Email or phone number is already registered.');
            }
            throw $e;
        }
        $this->realtime->sync('full');
        return $this->ok(['user' => $created], 201);
    }

    /** PATCH /api/admin/internal-accounts/{id}/permissions — replace a user's grant/revoke overrides. */
    public function setPermissions(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('internal_accounts:manage_permissions')) {
            $this->fail(403, 'Global Admin permission required.');
        }
        $targetId = $request->intParam('id');
        $grants = array_values(array_filter(Val::stringList($request->input('grant')), [Rbac::class, 'isKnownPermission']));
        $revokes = array_values(array_filter(Val::stringList($request->input('revoke')), [Rbac::class, 'isKnownPermission']));

        $this->db->transaction(function (Database $db) use ($targetId, $grants, $revokes, $user) {
            $now = Database::now();
            $db->execute('DELETE FROM user_permission_overrides WHERE user_id = ?', [$targetId]);
            foreach ($grants as $p) {
                $db->execute("INSERT INTO user_permission_overrides (user_id, permission_code, effect, granted_by_admin_id, created_at) VALUES (?, ?, 'grant', ?, ?)", [$targetId, $p, $user->userId, $now]);
            }
            foreach ($revokes as $p) {
                $db->execute("INSERT INTO user_permission_overrides (user_id, permission_code, effect, granted_by_admin_id, created_at) VALUES (?, ?, 'revoke', ?, ?)", [$targetId, $p, $user->userId, $now]);
            }
            $this->container->audit()->write($user, 'UPDATE_PERMISSIONS', 'user', $targetId, 'grants=[' . implode(',', $grants) . '], revokes=[' . implode(',', $revokes) . ']');
        });
        $this->container->tokens()->revokeAllForUser($targetId);
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** POST /api/admin/barangays — add a covered service area. */
    public function createBarangay(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->isApprovedAdmin()) {
            $this->fail(403, 'Admin access required.');
        }
        $name = Val::strict($request->input('name'));
        if ($name === '') {
            $this->fail(400, 'Barangay name is required.');
        }
        $id = $this->db->insert(
            'INSERT INTO barangays (name, city, province, region) VALUES (?, ?, ?, ?)',
            [
                mb_substr($name, 0, 120),
                mb_substr(Val::strict($request->input('city')), 0, 80) ?: 'Olongapo City',
                mb_substr(Val::strict($request->input('province')), 0, 80) ?: 'Zambales',
                mb_substr(Val::strict($request->input('region')), 0, 80) ?: 'Region III',
            ]
        );
        $saved = $this->db->selectOne('SELECT * FROM barangays WHERE barangay_id = ? LIMIT 1', [$id]);
        $this->realtime->sync('full');
        return $this->ok(['barangay' => $saved], 201);
    }
}
