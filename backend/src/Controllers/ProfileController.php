<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Support\Val;

/**
 * Module 1 (User): own profile, delivery addresses, household flags and emergency contacts.
 * A user can only change their own records (an approved Admin can change anyone's).
 */
final class ProfileController extends Controller
{
    /** PUT /api/users/me/profile */
    public function updateProfile(Request $request): Response
    {
        $user = $this->requireUser($request);
        $first = MedexRules::validatePersonName(Val::str($request->input('first_name')), 'First Name');
        if (!$first->valid) {
            $this->fail(400, $first->error);
        }
        $last = MedexRules::validatePersonName(Val::str($request->input('last_name')), 'Last Name');
        if (!$last->valid) {
            $this->fail(400, $last->error);
        }
        $phone = MedexRules::normalizePhPhoneNumber(Val::str($request->input('phone_number')));
        if ($phone === null) {
            $this->fail(400, 'Invalid Philippine phone number.');
        }
        $this->db->execute(
            'UPDATE users SET first_name = ?, last_name = ?, phone_number = ? WHERE user_id = ?',
            [$first->normalized, $last->normalized, $phone, $user->userId]
        );
        return $this->ok();
    }

    /** POST /api/addresses */
    public function createAddress(Request $request): Response
    {
        $user = $this->requireUser($request);
        $body = $request->body();
        $targetUserId = ($user->isApprovedAdmin() && Val::bool($body['user_id'] ?? null)) ? Val::int($body['user_id']) : $user->userId;
        $isPrimary = Val::bool($body['is_primary'] ?? null);

        $saved = $this->db->transaction(function (Database $db) use ($body, $targetUserId, $isPrimary) {
            if ($isPrimary) {
                $db->execute('UPDATE addresses SET is_primary = 0 WHERE user_id = ?', [$targetUserId]);
            }
            $id = $db->insert(
                'INSERT INTO addresses (user_id, barangay_id, recipient_name, recipient_phone, street, landmark, delivery_instructions, latitude, longitude, is_primary, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $targetUserId,
                    Val::int($body['barangay_id'] ?? null) ?: 1,
                    Val::str($body['recipient_name'] ?? ''),
                    Val::str($body['recipient_phone'] ?? ''),
                    Val::str($body['street'] ?? ''),
                    Val::str($body['landmark'] ?? '') ?: null,
                    Val::str($body['delivery_instructions'] ?? '') ?: null,
                    $this->coordinate($body, 'latitude'),
                    $this->coordinate($body, 'longitude'),
                    $isPrimary ? 1 : 0,
                    Database::toDateTime($body['created_at'] ?? null) ?? Database::now(),
                ]
            );
            return $db->selectOne('SELECT * FROM addresses WHERE address_id = ? LIMIT 1', [$id]);
        });

        $this->realtime->sync('inventory');
        return $this->ok(['address' => $saved], 201);
    }

    /** PUT /api/addresses/{id} */
    public function updateAddress(Request $request): Response
    {
        $user = $this->requireUser($request);
        $addressId = $request->intParam('id');
        $body = $request->body();
        $ownerId = $this->addressOwner($addressId, $user->userId, $user->isApprovedAdmin(), 'Not authorized to edit this address.');
        $isPrimary = Val::bool($body['is_primary'] ?? null);

        $saved = $this->db->transaction(function (Database $db) use ($body, $addressId, $ownerId, $isPrimary) {
            if ($isPrimary) {
                $db->execute('UPDATE addresses SET is_primary = 0 WHERE user_id = ?', [$ownerId]);
            }
            $db->execute(
                'UPDATE addresses SET barangay_id = ?, recipient_name = ?, recipient_phone = ?, street = ?, landmark = ?,
                        delivery_instructions = ?, latitude = ?, longitude = ?, is_primary = ?
                 WHERE address_id = ?',
                [
                    Val::int($body['barangay_id'] ?? null) ?: 1,
                    Val::str($body['recipient_name'] ?? ''),
                    Val::str($body['recipient_phone'] ?? ''),
                    Val::str($body['street'] ?? ''),
                    Val::str($body['landmark'] ?? '') ?: null,
                    Val::str($body['delivery_instructions'] ?? '') ?: null,
                    $this->coordinate($body, 'latitude'),
                    $this->coordinate($body, 'longitude'),
                    $isPrimary ? 1 : 0,
                    $addressId,
                ]
            );
            return $db->selectOne('SELECT * FROM addresses WHERE address_id = ? LIMIT 1', [$addressId]);
        });

        $this->realtime->sync('inventory');
        return $this->ok(['address' => $saved]);
    }

    /** DELETE /api/addresses/{id} */
    public function deleteAddress(Request $request): Response
    {
        $user = $this->requireUser($request);
        $addressId = $request->intParam('id');
        $this->addressOwner($addressId, $user->userId, $user->isApprovedAdmin(), 'Not authorized.');
        $this->db->execute('DELETE FROM addresses WHERE address_id = ?', [$addressId]);
        $this->realtime->sync('inventory');
        return $this->ok();
    }

    /** POST /api/addresses/{id}/primary */
    public function makePrimaryAddress(Request $request): Response
    {
        $user = $this->requireUser($request);
        $addressId = $request->intParam('id');
        $ownerId = $this->addressOwner($addressId, $user->userId, $user->isApprovedAdmin(), 'Not authorized.');
        $this->db->transaction(function (Database $db) use ($ownerId, $addressId) {
            $db->execute('UPDATE addresses SET is_primary = 0 WHERE user_id = ?', [$ownerId]);
            $db->execute('UPDATE addresses SET is_primary = 1 WHERE address_id = ?', [$addressId]);
        });
        return $this->ok();
    }

    /** PUT /api/household-flags — senior / PWD / young child / pregnant member in the household. */
    public function updateHouseholdFlags(Request $request): Response
    {
        $user = $this->requireUser($request);
        $b = $request->body();
        $this->db->execute(
            'INSERT INTO household_flags (user_id, has_senior, has_pwd, has_young_child, has_pregnant_member)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE has_senior = VALUES(has_senior), has_pwd = VALUES(has_pwd),
                 has_young_child = VALUES(has_young_child), has_pregnant_member = VALUES(has_pregnant_member)',
            [
                $user->userId,
                Val::bool($b['has_senior'] ?? null) ? 1 : 0,
                Val::bool($b['has_pwd'] ?? null) ? 1 : 0,
                Val::bool($b['has_young_child'] ?? null) ? 1 : 0,
                Val::bool($b['has_pregnant_member'] ?? null) ? 1 : 0,
            ]
        );
        return $this->ok();
    }

    /** POST /api/emergency-contacts */
    public function createEmergencyContact(Request $request): Response
    {
        $user = $this->requireUser($request);
        $b = $request->body();
        $id = $this->db->insert(
            'INSERT INTO emergency_contacts (user_id, contact_name, relationship, phone_number, created_at) VALUES (?, ?, ?, ?, ?)',
            [
                $user->userId,
                Val::str($b['contact_name'] ?? ''),
                Val::str($b['relationship'] ?? ''),
                Val::str($b['phone_number'] ?? ''),
                Database::toDateTime($b['created_at'] ?? null) ?? Database::now(),
            ]
        );
        return $this->ok(['contact' => $this->db->selectOne('SELECT * FROM emergency_contacts WHERE contact_id = ? LIMIT 1', [$id])], 201);
    }

    /** PUT /api/emergency-contacts/{id} */
    public function updateEmergencyContact(Request $request): Response
    {
        $user = $this->requireUser($request);
        $contactId = $request->intParam('id');
        $this->contactOwner($contactId, $user->userId, $user->isApprovedAdmin());
        $b = $request->body();
        $this->db->execute(
            'UPDATE emergency_contacts SET contact_name = ?, relationship = ?, phone_number = ? WHERE contact_id = ?',
            [Val::str($b['contact_name'] ?? ''), Val::str($b['relationship'] ?? ''), Val::str($b['phone_number'] ?? ''), $contactId]
        );
        return $this->ok(['contact' => $this->db->selectOne('SELECT * FROM emergency_contacts WHERE contact_id = ? LIMIT 1', [$contactId])]);
    }

    /** DELETE /api/emergency-contacts/{id} */
    public function deleteEmergencyContact(Request $request): Response
    {
        $user = $this->requireUser($request);
        $contactId = $request->intParam('id');
        $this->contactOwner($contactId, $user->userId, $user->isApprovedAdmin());
        $this->db->execute('DELETE FROM emergency_contacts WHERE contact_id = ?', [$contactId]);
        return $this->ok();
    }

    // ------------------------------------------------------------------

    private function addressOwner(int $addressId, int $userId, bool $isAdmin, string $forbidden): int
    {
        $row = $this->db->selectOne('SELECT user_id FROM addresses WHERE address_id = ? LIMIT 1', [$addressId]);
        if ($row === null) {
            $this->fail(404, 'Address not found.');
        }
        if (!$isAdmin && (int) $row['user_id'] !== $userId) {
            $this->fail(403, $forbidden);
        }
        return (int) $row['user_id'];
    }

    private function contactOwner(int $contactId, int $userId, bool $isAdmin): void
    {
        $row = $this->db->selectOne('SELECT user_id FROM emergency_contacts WHERE contact_id = ? LIMIT 1', [$contactId]);
        if ($row === null) {
            $this->fail(404, 'Contact not found.');
        }
        if (!$isAdmin && (int) $row['user_id'] !== $userId) {
            $this->fail(403, 'Not authorized.');
        }
    }

    /** Map pin coordinate; must be a real number. */
    private function coordinate(array $body, string $key): float
    {
        $n = Val::numOrNan($body, $key);
        if (!is_finite($n)) {
            $this->fail(400, 'Map coordinates must be valid numbers.');
        }
        return $n;
    }
}
