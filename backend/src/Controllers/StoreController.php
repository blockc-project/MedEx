<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Auth\AuthUser;
use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Services\UploadService;
use MedEx\Support\Val;

/**
 * Module 2 (Store): pharmacy profile, open/closed flags and weekly operating hours.
 */
final class StoreController extends Controller
{
    /** POST /api/merchants/profile — create or update the pharmacy profile and store address. */
    public function saveProfile(Request $request): Response
    {
        $user = $this->requireUser($request);
        $b = $request->body();
        $targetUserId = ($user->isApprovedAdmin() && Val::bool($b['userId'] ?? null)) ? Val::int($b['userId']) : $user->userId;

        $rph = MedexRules::validatePersonName(Val::str($b['pharmacist_name'] ?? ''), 'Licensed Pharmacist Name');
        if (!$rph->valid) {
            $this->fail(400, $rph->error);
        }
        $prc = MedexRules::validateAndNormalizePrcLicense(Val::str($b['pharmacist_license_no'] ?? ''));
        if (!$prc->valid) {
            $this->fail(400, $prc->error);
        }
        if (Val::bool($b['contact_no'] ?? null) && MedexRules::normalizePhPhoneNumber(Val::str($b['contact_no'])) === null) {
            $this->fail(400, 'Enter a valid Philippine pharmacy contact number.');
        }
        $coords = MedexRules::validateOlongapoCoordinates(Val::numOrNan($b, 'latitude'), Val::numOrNan($b, 'longitude'));
        if (!$coords->valid) {
            $this->fail(400, $coords->error);
        }
        if ($this->db->selectOne('SELECT merchant_id FROM merchant_profiles WHERE UPPER(pharmacist_license_no) = ? AND merchant_id <> ? LIMIT 1', [strtoupper($prc->normalized), $targetUserId])) {
            $this->fail(409, 'PRC License Number is already registered to another pharmacy.');
        }

        $uploads = $this->container->uploads();
        $permitName = Val::bool($b['business_permit_name'] ?? null) ? substr((string) $b['business_permit_name'], 0, 255) : null;
        $permitUrl = $this->optionalDocument($uploads, $b['business_permit_url'] ?? null, "permit-u{$targetUserId}", 'Invalid Business Permit URL format.');
        $govIdName = Val::bool($b['government_id_name'] ?? null) ? substr((string) $b['government_id_name'], 0, 255) : null;
        $govIdUrl = $this->optionalDocument($uploads, $b['government_id_url'] ?? null, "govid-u{$targetUserId}", 'Invalid Government ID URL format.');

        $shopName = Val::str($b['shop_name'] ?? '');
        $contactNo = Val::str($b['contact_no'] ?? '');
        $barangayId = Val::int($b['barangay_id'] ?? null) ?: 1;
        $street = Val::str($b['street'] ?? '');
        $landmark = Val::str($b['landmark'] ?? '') ?: null;
        $lat = (float) $b['latitude'];
        $lng = (float) $b['longitude'];
        $existingAddressId = Val::int($b['existingAddressId'] ?? null);

        $result = $this->db->transaction(function (Database $db) use (
            $targetUserId, $existingAddressId, $barangayId, $shopName, $contactNo, $street, $landmark, $lat, $lng,
            $rph, $prc, $permitName, $permitUrl, $govIdName, $govIdUrl
        ) {
            $addrId = 0;
            if ($existingAddressId > 0 && $db->selectOne('SELECT address_id FROM addresses WHERE address_id = ? AND user_id = ? LIMIT 1', [$existingAddressId, $targetUserId])) {
                $db->execute(
                    'UPDATE addresses SET barangay_id = ?, recipient_name = ?, recipient_phone = ?, street = ?, landmark = ?, latitude = ?, longitude = ?, is_primary = 1 WHERE address_id = ?',
                    [$barangayId, $shopName, $contactNo, $street, $landmark, $lat, $lng, $existingAddressId]
                );
                $addrId = $existingAddressId;
            }
            if ($addrId === 0) {
                $addrId = $db->insert(
                    'INSERT INTO addresses (user_id, barangay_id, recipient_name, recipient_phone, street, landmark, latitude, longitude, is_primary, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)',
                    [$targetUserId, $barangayId, $shopName, $contactNo, $street, $landmark, $lat, $lng, Database::now()]
                );
            }

            $db->execute(
                'INSERT INTO merchant_profiles (merchant_id, user_id, shop_name, shop_address_id, is_pharmacist, pharmacist_name, pharmacist_license_no, is_24_hours, is_temporarily_closed, contact_no, business_permit_name, business_permit_url, government_id_name, government_id_url)
                 VALUES (?, ?, ?, ?, 1, ?, ?, 0, 0, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                   shop_name = VALUES(shop_name), shop_address_id = VALUES(shop_address_id),
                   pharmacist_name = VALUES(pharmacist_name), pharmacist_license_no = VALUES(pharmacist_license_no),
                   contact_no = VALUES(contact_no),
                   business_permit_name = COALESCE(VALUES(business_permit_name), business_permit_name),
                   business_permit_url = COALESCE(VALUES(business_permit_url), business_permit_url),
                   government_id_name = COALESCE(VALUES(government_id_name), government_id_name),
                   government_id_url = COALESCE(VALUES(government_id_url), government_id_url)',
                [$targetUserId, $targetUserId, $shopName, $addrId, $rph->normalized, $prc->normalized, $contactNo, $permitName, $permitUrl, $govIdName, $govIdUrl]
            );
            for ($day = 0; $day <= 6; $day++) {
                $db->execute(
                    "INSERT IGNORE INTO merchant_hours (merchant_id, day_of_week, opens_at, closes_at, is_closed) VALUES (?, ?, '08:00', '20:00', 0)",
                    [$targetUserId, $day]
                );
            }
            return [
                'address' => $db->selectOne('SELECT * FROM addresses WHERE address_id = ? LIMIT 1', [$addrId]),
                'merchant' => $db->selectOne('SELECT * FROM merchant_profiles WHERE merchant_id = ? LIMIT 1', [$targetUserId]),
                'hours' => $db->select('SELECT * FROM merchant_hours WHERE merchant_id = ? ORDER BY day_of_week ASC', [$targetUserId]),
            ];
        });

        $this->realtime->delta('merchant_profiles', 'UPDATE', self::redactMerchant($result['merchant'] ?? []), null);
        $this->realtime->sync('inventory');
        return $this->ok($result);
    }

    /** PATCH /api/merchants/{id}/flags — 24-hours, temporarily closed, name, contact, store address. */
    public function updateFlags(Request $request): Response
    {
        $user = $this->requireUser($request);
        $merchantId = $request->intParam('id');
        $this->requireStoreOwner($user, $merchantId, 'Not authorized to update this store.');
        $b = $request->body();
        $sets = [];
        $params = [];

        if (is_bool($b['is_24_hours'] ?? null)) {
            $sets[] = 'is_24_hours = ?';
            $params[] = $b['is_24_hours'] ? 1 : 0;
        }
        if (is_bool($b['is_temporarily_closed'] ?? null)) {
            $sets[] = 'is_temporarily_closed = ?';
            $params[] = $b['is_temporarily_closed'] ? 1 : 0;
        }
        if (Val::strict($b['shop_name'] ?? null) !== '') {
            $sets[] = 'shop_name = ?';
            $params[] = Val::strict($b['shop_name']);
        }
        if (Val::strict($b['contact_no'] ?? null) !== '') {
            $normalized = MedexRules::normalizePhPhoneNumber(Val::strict($b['contact_no']));
            if ($normalized === null) {
                $this->fail(400, 'Invalid Philippine pharmacy contact number.');
            }
            $sets[] = 'contact_no = ?';
            $params[] = $normalized;
        }
        $addressId = $b['shop_address_id'] ?? null;
        if ((is_int($addressId) || is_float($addressId)) && $addressId > 0) {
            $addr = $this->db->selectOne('SELECT user_id FROM addresses WHERE address_id = ? LIMIT 1', [(int) $addressId]);
            if ($addr === null || ((int) $addr['user_id'] !== $merchantId && !$user->isApprovedAdmin())) {
                $this->fail(403, 'Store address does not belong to this pharmacy.');
            }
            $sets[] = 'shop_address_id = ?';
            $params[] = (int) $addressId;
        }
        if ($sets === []) {
            $this->fail(400, 'No valid merchant fields provided.');
        }

        $params[] = $merchantId;
        $this->db->execute('UPDATE merchant_profiles SET ' . implode(', ', $sets) . ' WHERE merchant_id = ?', $params);
        $updated = $this->db->selectOne('SELECT * FROM merchant_profiles WHERE merchant_id = ? LIMIT 1', [$merchantId]);
        if ($updated !== null) {
            $this->realtime->delta('merchant_profiles', 'UPDATE', self::redactMerchant($updated), null);
        }
        return $this->ok(['merchant' => $updated]);
    }

    /** PUT /api/merchants/{id}/hours — rows: [{day_of_week 0-6, opens_at, closes_at, is_closed}] */
    public function updateHours(Request $request): Response
    {
        $user = $this->requireUser($request);
        $merchantId = $request->intParam('id');
        $this->requireStoreOwner($user, $merchantId, 'Not authorized to edit store hours.');
        $rows = $request->input('rows');
        $rows = is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
        if ($rows === []) {
            $this->fail(400, 'Operating hours rows are required.');
        }
        foreach ($rows as $r) {
            $dow = Val::num($r['day_of_week'] ?? null);
            if (!Val::isInteger($dow) || $dow < 0 || $dow > 6) {
                $this->fail(400, 'Day of week must be between 0 (Sun) and 6 (Sat).');
            }
            $check = MedexRules::validateOperatingHoursRange(Val::str($r['opens_at'] ?? ''), Val::str($r['closes_at'] ?? ''), Val::bool($r['is_closed'] ?? null));
            if (!$check->valid) {
                $this->fail(400, $check->error);
            }
        }

        $saved = $this->db->transaction(function (Database $db) use ($rows, $merchantId) {
            foreach ($rows as $r) {
                $db->execute(
                    'INSERT INTO merchant_hours (merchant_id, day_of_week, opens_at, closes_at, is_closed) VALUES (?, ?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE opens_at = VALUES(opens_at), closes_at = VALUES(closes_at), is_closed = VALUES(is_closed)',
                    [$merchantId, Val::int($r['day_of_week']), Val::str($r['opens_at'] ?? '') ?: '08:00', Val::str($r['closes_at'] ?? '') ?: '20:00', Val::bool($r['is_closed'] ?? null) ? 1 : 0]
                );
            }
            return $db->select('SELECT * FROM merchant_hours WHERE merchant_id = ? ORDER BY day_of_week ASC', [$merchantId]);
        });
        foreach ($saved as $h) {
            $this->realtime->delta('merchant_hours', 'UPDATE', $h, null);
        }
        return $this->ok(['hours' => $saved]);
    }

    private function requireStoreOwner(AuthUser $user, int $merchantId, string $message): void
    {
        if (!$user->isApprovedAdmin() && ($user->userId !== $merchantId || !$user->isApproved())) {
            $this->fail(403, $message);
        }
    }

    private function optionalDocument(UploadService $uploads, mixed $raw, string $prefix, string $invalidMessage): ?string
    {
        $value = Val::strict($raw);
        if ($value === '') {
            return null;
        }
        if (str_starts_with($value, 'data:')) {
            return $uploads->saveDataUrl(UploadService::KIND_MERCHANT_DOC, $prefix, $value);
        }
        if (!MedexRules::isSafeImageOrDocUrl($value)) {
            $this->fail(400, $invalidMessage);
        }
        return $value;
    }
}
