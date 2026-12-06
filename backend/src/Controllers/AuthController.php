<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Auth\Rbac;
use MedEx\Core\Config;
use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Services\UploadService;
use MedEx\Support\Val;

/**
 * Module 1 (User): sign up, sign in, sign out and first-run Admin password setup.
 */
final class AuthController extends Controller
{
    /** GET /api/auth/bootstrap-status — is the database up, and does the Admin still need a password? */
    public function bootstrapStatus(Request $request): Response
    {
        $configured = $this->db->isConfigured();
        $connected = $configured && $this->db->isConnected($request->query('force') === '1');
        $adminNeedsPasswordSetup = false;
        if ($connected) {
            $this->applyAdminInitialPassword();
            $row = $this->db->selectOne(
                "SELECT password_hash FROM users WHERE email = ? AND role = 'admin' LIMIT 1",
                ['admin@medex.ph']
            );
            $adminNeedsPasswordSetup = $row !== null && empty($row['password_hash']);
        }
        return $this->ok([
            'mysqlConfigured' => $configured,
            'mysqlConnected' => $connected,
            'mysqlDiagnostic' => $configured ? $this->db->diagnostic() : 'not_configured',
            'adminNeedsPasswordSetup' => $adminNeedsPasswordSetup,
        ]);
    }

    /** POST /api/auth/claim-admin — set the built-in Admin's password once (when it has none). */
    public function claimAdmin(Request $request): Response
    {
        $this->requireDatabase();
        $this->container->rateLimiter()->hit(
            'claim:' . $request->ip(),
            5,
            15 * 60,
            'Too many setup attempts. Please wait {seconds}s before retrying.'
        );

        $email = strtolower(Val::str($request->input('email')) ?: 'admin@medex.ph');
        $password = Val::raw($request->input('password'));
        $pw = MedexRules::validatePasswordStrength($password);
        if (!$pw->valid) {
            $this->fail(400, $pw->error);
        }

        $admin = $this->db->selectOne(
            'SELECT ' . self::SAFE_USER_COLS . ", password_hash FROM users WHERE email = ? AND role = 'admin' AND status = 'approved' LIMIT 1",
            [$email]
        );
        if ($admin === null) {
            $this->fail(404, 'Admin account not found in MySQL.');
        }
        if (!empty($admin['password_hash'])) {
            $this->fail(409, 'Admin password is already initialized. Please sign in normally.');
        }

        $this->db->execute(
            'UPDATE users SET password_hash = ? WHERE user_id = ? AND password_hash IS NULL',
            [$this->container->passwords()->hash($password), (int) $admin['user_id']]
        );
        $token = $this->container->tokens()->issue((int) $admin['user_id'], 'admin', $email);
        return $this->ok(['token' => $token, 'user' => self::without($admin, 'password_hash')]);
    }

    /** POST /api/auth/register — public sign up for Customers, Pharmacies and Riders. */
    public function register(Request $request): Response
    {
        $this->requireDatabase();
        $body = $request->body();

        $role = Val::str($body['role'] ?? '');
        if (!Rbac::canRegisterPublicly($role)) {
            $this->fail(403, 'Public registration is restricted strictly to Customer, Store/Merchant, or Rider accounts.');
        }

        $first = MedexRules::validatePersonName(Val::str($body['first_name'] ?? ''), 'First Name');
        if (!$first->valid) {
            $this->fail(400, $first->error);
        }
        $last = MedexRules::validatePersonName(Val::str($body['last_name'] ?? ''), 'Last Name');
        if (!$last->valid) {
            $this->fail(400, $last->error);
        }
        $email = MedexRules::validateSignupEmail(Val::str($body['email'] ?? ''));
        if (!$email->valid) {
            $this->fail(400, $email->error);
        }
        $password = Val::raw($body['password'] ?? '');
        $pw = MedexRules::validatePasswordStrength($password);
        if (!$pw->valid) {
            $this->fail(400, $pw->error);
        }
        $phone = MedexRules::normalizePhPhoneNumber(Val::str($body['phone_number'] ?? ''));
        if ($phone === null) {
            $this->fail(400, 'Enter a valid Philippine mobile number (e.g., 09171234567 or +639171234567).');
        }
        $dob = substr(Val::str($body['date_of_birth'] ?? ''), 0, 10);
        if (!MedexRules::isAtLeast18($dob)) {
            $this->fail(400, 'Residents and partners must be at least 18 years old to register.');
        }
        if (($body['policy_accepted'] ?? null) !== true) {
            $this->fail(400, 'You must review and acknowledge the MedEx Platform Policies before registering.');
        }
        $policyVersion = substr(Val::str($body['policy_version'] ?? '') ?: '1.0', 0, 32);

        if ($this->db->selectOne('SELECT user_id FROM users WHERE LOWER(email) = ? OR phone_number = ? LIMIT 1', [$email->normalized, $phone])) {
            $this->fail(409, 'Email/Phone Number is already registered. Account is already existing.');
        }

        $uploads = $this->container->uploads();
        $merchant = null;
        $rider = null;

        if ($role === 'merchant') {
            $shopName = Val::str($body['shop_name'] ?? '');
            if ($shopName === '') {
                $this->fail(400, 'Please enter your pharmacy store name.');
            }
            $rph = MedexRules::validatePersonName(Val::str($body['pharmacist_name'] ?? ''), 'Licensed Pharmacist Name');
            if (!$rph->valid) {
                $this->fail(400, $rph->error);
            }
            $prc = MedexRules::validateAndNormalizePrcLicense(Val::str($body['pharmacist_license_no'] ?? ''));
            if (!$prc->valid) {
                $this->fail(400, $prc->error);
            }
            if ($this->db->selectOne('SELECT merchant_id FROM merchant_profiles WHERE UPPER(pharmacist_license_no) = ? LIMIT 1', [strtoupper($prc->normalized)])) {
                $this->fail(409, 'PRC License Number is already registered to another pharmacy.');
            }
            $rawPermit = Val::str($body['business_permit_url'] ?? '');
            $rawGovId = Val::str($body['government_id_url'] ?? '');
            if ($rawPermit === '') {
                $this->fail(400, 'A valid Business Permit document (JPG, PNG, WebP, or PDF) is required for merchant verification.');
            }
            if ($rawGovId === '') {
                $this->fail(400, 'A valid Government-Issued ID document (JPG, PNG, WebP, or PDF) is required for merchant verification.');
            }
            $merchant = [
                'shop_name' => $shopName,
                'pharmacist_name' => $rph->normalized,
                'license' => $prc->normalized,
                'permit_name' => substr(Val::str($body['business_permit_name'] ?? '') ?: 'business-permit', 0, 255),
                'govid_name' => substr(Val::str($body['government_id_name'] ?? '') ?: 'government-id', 0, 255),
                'permit_url' => $this->storeDocument($uploads, UploadService::KIND_MERCHANT_DOC, 'permit', $rawPermit, 'Business Permit document must be a safe JPG, PNG, WebP, or PDF upload.'),
                'govid_url' => $this->storeDocument($uploads, UploadService::KIND_MERCHANT_DOC, 'govid', $rawGovId, 'Government-Issued ID document must be a safe JPG, PNG, WebP, or PDF upload.'),
            ];
        }

        $vehicleType = Val::str($body['vehicle_type'] ?? '') ?: 'Motorcycle';
        if ($role === 'rider') {
            $plate = MedexRules::validateAndNormalizePhPlateNumber(Val::str($body['plate_number'] ?? ''), $vehicleType);
            if (!$plate->valid) {
                $this->fail(400, $plate->error);
            }
            if ($this->db->selectOne('SELECT rider_id FROM rider_profiles WHERE UPPER(plate_number) = ? LIMIT 1', [strtoupper($plate->normalized)])) {
                $this->fail(409, 'LTO Plate Number is already registered to another rider.');
            }
            $rawLicense = Val::str($body['driver_license_url'] ?? '');
            $rawReg = Val::str($body['vehicle_registration_url'] ?? '');
            if ($rawLicense === '') {
                $this->fail(400, "A valid Driver's License / Government ID document (JPG, PNG, WebP, or PDF) is required for rider verification.");
            }
            if ($rawReg === '') {
                $this->fail(400, 'A valid Vehicle Registration Document (LTO OR/CR, JPG, PNG, WebP, or PDF) is required for rider verification.');
            }
            if (!str_starts_with($rawLicense, 'data:')) {
                $this->fail(400, "Driver's License ID must be uploaded as a valid JPG, PNG, WebP, or PDF file.");
            }
            $licenseUrl = $uploads->saveDataUrl(UploadService::KIND_RIDER_DOC, 'license', $rawLicense);
            if (!str_starts_with($rawReg, 'data:')) {
                $this->fail(400, 'Vehicle Registration Document must be uploaded as a valid JPG, PNG, WebP, or PDF file.');
            }
            $rider = [
                'plate' => $plate->normalized,
                'license_name' => substr(Val::str($body['driver_license_name'] ?? '') ?: 'driver-license', 0, 255),
                'license_url' => $licenseUrl,
                'reg_name' => substr(Val::str($body['vehicle_registration_name'] ?? '') ?: 'vehicle-registration', 0, 255),
                'reg_url' => $uploads->saveDataUrl(UploadService::KIND_RIDER_DOC, 'vehiclereg', $rawReg),
            ];
        }

        $barangayId = Val::int($body['barangay_id'] ?? null) ?: 1;
        $street = Val::str($body['street'] ?? '');
        $landmark = Val::str($body['landmark'] ?? '') ?: null;
        if (($role === 'resident' || $role === 'merchant') && $street === '') {
            $this->fail(400, 'Street address is required.');
        }

        $coords = MedexRules::getBarangayCenterCoords($barangayId);
        if (is_int($body['latitude'] ?? null) || is_float($body['latitude'] ?? null)) {
            if (is_int($body['longitude'] ?? null) || is_float($body['longitude'] ?? null)) {
                $check = MedexRules::validateOlongapoCoordinates((float) $body['latitude'], (float) $body['longitude']);
                if (!$check->valid) {
                    $this->fail(400, $check->error);
                }
                $coords = $check->normalized;
            }
        }

        $status = $role === 'resident' ? 'approved' : 'pending';
        $hash = $this->container->passwords()->hash($password);
        $now = Database::now();
        $fullName = "{$first->normalized} {$last->normalized}";

        try {
            $user = $this->db->transaction(function (Database $db) use (
                $role, $phone, $email, $hash, $first, $last, $dob, $status, $now, $policyVersion,
                $street, $barangayId, $landmark, $coords, $merchant, $rider, $vehicleType, $fullName
            ) {
                $userId = $db->insert(
                    'INSERT INTO users (role, phone_number, email, password_hash, first_name, last_name, date_of_birth, status, policy_accepted_at, policy_version, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$role, $phone, $email->normalized, $hash, $first->normalized, $last->normalized, $dob, $status, $now, $policyVersion, $now]
                );

                $addressId = null;
                if ($street !== '' || $role === 'merchant') {
                    $addressId = $db->insert(
                        'INSERT INTO addresses (user_id, barangay_id, recipient_name, recipient_phone, street, landmark, latitude, longitude, is_primary, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)',
                        [$userId, $barangayId, $role === 'merchant' ? $merchant['shop_name'] : $fullName, $phone,
                            $street !== '' ? $street : 'Olongapo City Pharmacy', $landmark, $coords['lat'], $coords['lng'], $now]
                    );
                }

                if ($role === 'resident') {
                    $db->execute(
                        'INSERT INTO household_flags (user_id, has_senior, has_pwd, has_young_child, has_pregnant_member) VALUES (?, 0, 0, 0, 0)',
                        [$userId]
                    );
                }

                if ($role === 'merchant' && $addressId) {
                    $db->execute(
                        'INSERT INTO merchant_profiles (merchant_id, user_id, shop_name, shop_address_id, is_pharmacist, pharmacist_name, pharmacist_license_no, is_24_hours, is_temporarily_closed, contact_no, business_permit_name, business_permit_url, government_id_name, government_id_url)
                         VALUES (?, ?, ?, ?, 1, ?, ?, 0, 0, ?, ?, ?, ?, ?)',
                        [$userId, $userId, $merchant['shop_name'], $addressId, $merchant['pharmacist_name'], $merchant['license'],
                            $phone, $merchant['permit_name'], $merchant['permit_url'], $merchant['govid_name'], $merchant['govid_url']]
                    );
                    for ($day = 0; $day <= 6; $day++) {
                        $db->execute(
                            "INSERT INTO merchant_hours (merchant_id, day_of_week, opens_at, closes_at, is_closed) VALUES (?, ?, '08:00', '20:00', 0)",
                            [$userId, $day]
                        );
                    }
                }

                if ($role === 'rider') {
                    $db->execute(
                        'INSERT INTO rider_profiles (rider_id, user_id, vehicle_type, plate_number, is_online, rating, total_deliveries, driver_license_name, driver_license_url, vehicle_registration_name, vehicle_registration_url)
                         VALUES (?, ?, ?, ?, 0, 5.00, 0, ?, ?, ?, ?)',
                        [$userId, $userId, $vehicleType, $rider['plate'], $rider['license_name'], $rider['license_url'], $rider['reg_name'], $rider['reg_url']]
                    );
                }

                if ($role === 'merchant' || $role === 'rider') {
                    $this->notifier->toAdmins(
                        "New {$role} registration",
                        "{$fullName} registered ({$status}) — verification documents attached.",
                        'System'
                    );
                }

                return $db->selectOne('SELECT ' . self::SAFE_USER_COLS . ' FROM users WHERE user_id = ? LIMIT 1', [$userId]);
            });
        } catch (\PDOException $e) {
            if (self::isDuplicateKey($e)) {
                $msg = strtolower($e->getMessage());
                if (str_contains($msg, 'prc') || str_contains($msg, 'pharmacist_license')) {
                    $this->fail(409, 'PRC License Number is already registered to another pharmacy.');
                }
                if (str_contains($msg, 'plate')) {
                    $this->fail(409, 'LTO Plate Number is already registered to another rider.');
                }
                $this->fail(409, 'Email/Phone Number is already registered. Account is already existing.');
            }
            throw $e;
        }

        $token = $this->container->tokens()->issue((int) $user['user_id'], $role, $email->normalized);
        $this->realtime->sync('inventory');
        return $this->ok(['token' => $token, 'user' => $user], 201);
    }

    /** POST /api/auth/login */
    public function login(Request $request): Response
    {
        $this->requireDatabase();
        $email = strtolower(Val::str($request->input('email')));
        $password = Val::raw($request->input('password'));
        if ($email === '' || $password === '') {
            $this->fail(400, 'Email and password are required.');
        }
        $this->container->rateLimiter()->hit(
            "login:{$request->ip()}:{$email}",
            10,
            5 * 60,
            'Too many sign-in attempts. Please wait {seconds}s and try again.'
        );
        $this->applyAdminInitialPassword();

        $user = $this->db->selectOne(
            'SELECT ' . self::SAFE_USER_COLS . ', password_hash FROM users WHERE LOWER(email) = ? LIMIT 1',
            [$email]
        );
        if ($user === null) {
            $this->fail(401, 'Invalid email or password.');
        }

        $role = (string) $user['role'];
        $isInternal = Rbac::isInternalAdminRole($role);
        if (!$isInternal && !MedexRules::isStrictGmailAddress((string) $user['email'])) {
            $this->fail(403, 'Only @gmail.com accounts can sign in (non-Gmail access is restricted to Admin & Internal Staff).');
        }
        $emailCheck = MedexRules::validateSignInEmail((string) $user['email'], $isInternal);
        if (!$emailCheck->valid) {
            $this->fail(403, $emailCheck->error);
        }

        if (empty($user['password_hash'])) {
            if ($role === 'admin') {
                $this->fail(403, 'Admin password has not been initialized yet. Set ADMIN_INITIAL_PASSWORD in .env or use the Admin Password Setup button.');
            }
            $this->fail(401, 'This seeded showcase profile does not have a login password. Create your own account via Sign Up.');
        }

        $hasher = $this->container->passwords();
        if (!$hasher->verify($password, (string) $user['password_hash'])) {
            $this->fail(401, 'Invalid email or password.');
        }
        if ($hasher->needsRehash((string) $user['password_hash'])) {
            $this->db->execute('UPDATE users SET password_hash = ? WHERE user_id = ?', [$hasher->hash($password), (int) $user['user_id']]);
        }

        if ($user['status'] === 'suspended') {
            $reason = !empty($user['status_reason']) ? ': ' . $user['status_reason'] : '.';
            $this->fail(403, "Account suspended{$reason}");
        }
        if ($user['status'] === 'rejected') {
            $this->fail(403, 'Account application was rejected.');
        }

        $token = $this->container->tokens()->issue((int) $user['user_id'], $role, strtolower((string) $user['email']));
        if (random_int(1, 20) === 1) {
            $this->container->tokens()->purgeExpired();
        }
        return $this->ok(['token' => $token, 'user' => self::without($user, 'password_hash')]);
    }

    /** POST /api/auth/logout — revoke the current token. */
    public function logout(Request $request): Response
    {
        if ($this->db->isConnected()) {
            $this->container->tokens()->revoke($request->bearerToken());
        }
        return $this->ok();
    }

    /** If ADMIN_INITIAL_PASSWORD is set and admin@medex.ph has no password yet, set it. */
    private function applyAdminInitialPassword(): void
    {
        $initial = Config::adminInitialPassword();
        if ($initial === null) {
            return;
        }
        $admin = $this->db->selectOne("SELECT user_id, password_hash FROM users WHERE email = ? AND role = 'admin' LIMIT 1", ['admin@medex.ph']);
        if ($admin !== null && empty($admin['password_hash'])) {
            $this->db->execute(
                'UPDATE users SET password_hash = ? WHERE user_id = ? AND password_hash IS NULL',
                [$this->container->passwords()->hash($initial), (int) $admin['user_id']]
            );
        }
    }

    /** Save a data: upload, or accept an already-safe URL. */
    private function storeDocument(UploadService $uploads, string $kind, string $prefix, string $raw, string $unsafeMessage): string
    {
        if (str_starts_with($raw, 'data:')) {
            return $uploads->saveDataUrl($kind, $prefix, $raw);
        }
        if (!MedexRules::isSafeImageOrDocUrl($raw)) {
            $this->fail(400, $unsafeMessage);
        }
        return $raw;
    }
}
