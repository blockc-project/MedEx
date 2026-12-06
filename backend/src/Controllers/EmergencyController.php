<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Support\Val;

/**
 * Module 1 (Emergency Trigger feature): log of 911 hand-offs (phone dialer on mobile,
 * QR code on desktop). Stored in `emergency_dispatch_logs`; repeated taps with the
 * same idempotency key are recorded once.
 */
final class EmergencyController extends Controller
{
    /** POST /api/emergency/dispatch-log */
    public function log(Request $request): Response
    {
        $user = $this->requireUser($request);
        $b = $request->body();
        $reference = Val::strict($b['referenceCode'] ?? null);
        $key = Val::strict($b['idempotencyKey'] ?? null);
        if ($reference === '' || strlen($reference) > 64 || $key === '' || strlen($key) > 120) {
            $this->fail(400, 'Missing or invalid emergency referenceCode or idempotencyKey.');
        }
        $lat = Val::numOrNan($b, 'latitude');
        $lng = Val::numOrNan($b, 'longitude');
        if (!is_finite($lat) || !is_finite($lng) || $lat < 14.70 || $lat > 14.95 || $lng < 120.15 || $lng > 120.40) {
            $this->fail(400, 'Emergency coordinates must fall within the Olongapo City coverage area.');
        }
        $mode = ($b['handoffMode'] ?? null) === 'mobile_dialer' ? 'mobile_dialer' : 'desktop_qr';
        $barangay = mb_substr(Val::strict($b['barangayName'] ?? null), 0, 80) ?: 'Olongapo City';
        $address = mb_substr(Val::strict($b['addressSnapshot'] ?? null), 0, 240);

        $existing = $this->db->selectOne('SELECT * FROM emergency_dispatch_logs WHERE idempotency_key = ? LIMIT 1', [$key]);
        if ($existing !== null) {
            if (!$user->isApprovedAdmin() && (int) $existing['user_id'] !== $user->userId) {
                $this->fail(403, 'Idempotency key belongs to another account.');
            }
            return $this->ok(['record' => self::recordJson($existing), 'duplicate' => true]);
        }

        $logId = 'emg_' . Val::hex(5);
        $this->db->execute(
            'INSERT INTO emergency_dispatch_logs (log_id, reference_code, idempotency_key, user_id, handoff_mode, barangay_name, address_snapshot, latitude, longitude, logged_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$logId, $reference, $key, $user->userId, $mode, $barangay, $address, $lat, $lng, Database::now()]
        );

        // If the alert itself was queued offline, the hand-off proves it was sent.
        $alert = $this->db->selectOne('SELECT alert_id, status FROM emergency_alerts WHERE idempotency_key = ? LIMIT 1', [$key]);
        if ($alert !== null) {
            $this->db->execute(
                'UPDATE emergency_alerts SET handoff_mode = ?, status = ? WHERE alert_id = ?',
                [$mode, $alert['status'] === 'queued_offline' ? 'submitted' : $alert['status'], (int) $alert['alert_id']]
            );
            $this->realtime->sync('full');
        }
        $saved = $this->db->selectOne('SELECT * FROM emergency_dispatch_logs WHERE log_id = ? LIMIT 1', [$logId]);
        return $this->ok(['record' => self::recordJson($saved)], 201);
    }

    /** GET /api/emergency/dispatch-log — latest 50 logs (Admin only). */
    public function index(Request $request): Response
    {
        $this->requireDatabase();
        $user = $this->optionalUser($request);
        if ($user === null) {
            $this->fail(401, 'Admin authentication is required to read emergency dispatch logs.');
        }
        if (!$user->isApprovedAdmin()) {
            $this->fail(403, 'Only approved MedEx administrators can access emergency dispatch logs.');
        }
        $count = (int) $this->db->scalar('SELECT COUNT(*) FROM emergency_dispatch_logs');
        $rows = $this->db->select('SELECT * FROM emergency_dispatch_logs ORDER BY logged_at DESC LIMIT 50');
        return $this->ok(['count' => $count, 'records' => array_map([self::class, 'recordJson'], $rows)]);
    }

    private static function recordJson(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        return [
            'logId' => (string) $row['log_id'],
            'referenceCode' => (string) $row['reference_code'],
            'idempotencyKey' => (string) $row['idempotency_key'],
            'userId' => (int) $row['user_id'],
            'handoffMode' => (string) $row['handoff_mode'],
            'barangayName' => (string) $row['barangay_name'],
            'addressSnapshot' => (string) $row['address_snapshot'],
            'latitude' => (float) $row['latitude'],
            'longitude' => (float) $row['longitude'],
            'loggedAt' => str_replace(' ', 'T', (string) $row['logged_at']) . '.000Z',
        ];
    }
}
