<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Services\UploadService;
use MedEx\Support\Val;

/**
 * Module 5 (Rider): rider profile and documents, online/offline, vehicle, earnings.
 */
final class RiderController extends Controller
{
    /** POST /api/riders/profile */
    public function saveProfile(Request $request): Response
    {
        $user = $this->requireUser($request);
        $b = $request->body();
        $targetUserId = ($user->isApprovedAdmin() && Val::bool($b['userId'] ?? null)) ? Val::int($b['userId']) : $user->userId;
        $vehicleType = Val::str($b['vehicle_type'] ?? '') ?: 'Motorcycle';
        $plate = MedexRules::validateAndNormalizePhPlateNumber(Val::str($b['plate_number'] ?? ''), $vehicleType);
        if (!$plate->valid) {
            $this->fail(400, $plate->error);
        }
        $licenseName = Val::bool($b['driver_license_name'] ?? null) ? substr((string) $b['driver_license_name'], 0, 255) : null;
        $regName = Val::bool($b['vehicle_registration_name'] ?? null) ? substr((string) $b['vehicle_registration_name'], 0, 255) : null;
        $licenseUrl = $this->document(Val::str($b['driver_license_url'] ?? ''), 'license', 'Invalid driver license document URL.');
        $regUrl = $this->document(Val::str($b['vehicle_registration_url'] ?? ''), 'vehiclereg', 'Invalid vehicle registration document URL.');

        $this->db->execute(
            'INSERT INTO rider_profiles (rider_id, user_id, vehicle_type, plate_number, is_online, rating, total_deliveries, driver_license_name, driver_license_url, vehicle_registration_name, vehicle_registration_url)
             VALUES (?, ?, ?, ?, 0, 5.00, 0, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               vehicle_type = VALUES(vehicle_type), plate_number = VALUES(plate_number),
               driver_license_name = COALESCE(VALUES(driver_license_name), driver_license_name),
               driver_license_url = COALESCE(VALUES(driver_license_url), driver_license_url),
               vehicle_registration_name = COALESCE(VALUES(vehicle_registration_name), vehicle_registration_name),
               vehicle_registration_url = COALESCE(VALUES(vehicle_registration_url), vehicle_registration_url)',
            [$targetUserId, $targetUserId, $vehicleType, $plate->normalized, $licenseName, $licenseUrl, $regName, $regUrl]
        );
        $saved = $this->db->selectOne('SELECT * FROM rider_profiles WHERE rider_id = ? LIMIT 1', [$targetUserId]);
        $this->realtime->sync('full');
        return $this->ok(['riderProfile' => $saved]);
    }

    /** PATCH /api/riders/me/online — go online (available) or offline (inactive). */
    public function setOnline(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->isApprovedAdmin() && ($user->role !== 'rider' || !$user->isApproved())) {
            $this->fail(403, 'Approved rider account required.');
        }
        $online = Val::bool($request->input('is_online'));
        $status = $this->db->scalar('SELECT operational_status FROM rider_profiles WHERE user_id = ? LIMIT 1', [$user->userId]);
        if ($online && $status === 'suspended') {
            $this->fail(403, 'Suspended riders cannot go online until reinstated by Delivery Management.');
        }
        $this->db->execute(
            "UPDATE rider_profiles SET is_online = ?,
                    operational_status = CASE WHEN operational_status IN ('assigned', 'on_delivery', 'suspended') THEN operational_status ELSE ? END
             WHERE user_id = ?",
            [$online ? 1 : 0, $online ? 'available' : 'inactive', $user->userId]
        );
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** PATCH /api/riders/{id}/vehicle */
    public function updateVehicle(Request $request): Response
    {
        $user = $this->requireUser($request);
        $riderId = $request->intParam('id');
        if (!$user->isApprovedAdmin() && $user->userId !== $riderId) {
            $this->fail(403, 'Not authorized.');
        }
        $vehicleType = Val::str($request->input('vehicle_type'));
        $plate = MedexRules::validateAndNormalizePhPlateNumber(Val::str($request->input('plate_number')), $vehicleType);
        if (!$plate->valid) {
            $this->fail(400, $plate->error);
        }
        $this->db->execute('UPDATE rider_profiles SET vehicle_type = ?, plate_number = ? WHERE rider_id = ?', [$vehicleType ?: 'Motorcycle', $plate->normalized, $riderId]);
        return $this->ok();
    }

    /** POST /api/riders/earnings — Admin-only manual adjustment of a rider earning. */
    public function upsertEarning(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->isApprovedAdmin()) {
            $this->fail(403, 'Only approved administrators can manually adjust rider earnings.');
        }
        $e = $request->body();
        $riderId = Val::num($e['rider_id'] ?? null);
        $deliveryId = Val::num($e['delivery_id'] ?? null);
        $amount = Val::numOrNan($e, 'amount');
        if (!Val::isInteger($riderId) || $riderId <= 0 || !Val::isInteger($deliveryId) || $deliveryId <= 0) {
            $this->fail(400, 'Valid rider_id and delivery_id are required.');
        }
        if (!is_finite($amount) || $amount < 0 || $amount > 50000) {
            $this->fail(400, 'Invalid earning amount.');
        }
        if ($this->db->selectOne('SELECT delivery_id FROM deliveries WHERE delivery_id = ? LIMIT 1', [(int) $deliveryId]) === null) {
            $this->fail(404, 'Referenced delivery not found.');
        }
        $this->db->execute(
            'INSERT INTO rider_earnings (rider_id, delivery_id, order_code, amount, payout_status, created_at) VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE amount = VALUES(amount), payout_status = VALUES(payout_status)',
            [
                (int) $riderId,
                (int) $deliveryId,
                substr(Val::str($e['order_code'] ?? ''), 0, 40),
                $amount,
                ($e['payout_status'] ?? null) === 'paid' ? 'paid' : 'pending',
                Database::toDateTime($e['created_at'] ?? null) ?? Database::now(),
            ]
        );
        return $this->ok();
    }

    private function document(string $raw, string $prefix, string $invalid): ?string
    {
        if ($raw === '') {
            return null;
        }
        if (str_starts_with($raw, 'data:')) {
            return $this->container->uploads()->saveDataUrl(UploadService::KIND_RIDER_DOC, $prefix, $raw);
        }
        if (!MedexRules::isSafeImageOrDocUrl($raw)) {
            $this->fail(400, $invalid);
        }
        return $raw;
    }
}
