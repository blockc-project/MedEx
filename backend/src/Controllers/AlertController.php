<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Support\Val;

/**
 * Module 1 (Emergency Trigger feature): 911 SOS alerts, their cancellation,
 * and Admin verification (genuine / false alarm / accidental press).
 */
final class AlertController extends Controller
{
    /** POST /api/alerts */
    public function create(Request $request): Response
    {
        $user = $this->requireUser($request);
        $a = $request->body();
        $now = Database::toDateTime($a['created_at'] ?? null) ?? Database::now();
        $addressId = Val::num($a['address_id'] ?? null);
        $lat = Val::numOrNan($a, 'latitude');
        $lng = Val::numOrNan($a, 'longitude');
        $status = Val::str($a['status'] ?? '') ?: 'submitted';
        if (!in_array($status, ['submitted', 'queued_offline', 'cancelled'], true)) {
            $this->fail(400, 'Invalid emergency alert status.');
        }
        $coords = MedexRules::validateOlongapoCoordinates($lat, $lng);
        if (!$coords->valid) {
            $this->fail(400, $coords->error ?? 'Alert coordinates must be within Olongapo City.');
        }
        if (Val::isInteger($addressId) && $addressId > 0 && !$user->isApprovedAdmin()) {
            $owner = $this->db->scalar('SELECT user_id FROM addresses WHERE address_id = ? LIMIT 1', [(int) $addressId]);
            if ($owner === null || (int) $owner !== $user->userId) {
                $this->fail(403, 'Selected emergency address does not belong to you.');
            }
        }
        $nowMs = (int) (microtime(true) * 1000);
        $idempotencyKey = substr(Val::str($a['idempotency_key'] ?? '') ?: "emg-{$user->userId}-{$nowMs}", 0, 100);

        $this->db->execute(
            "INSERT INTO emergency_alerts (reference_code, idempotency_key, user_id, category, handoff_mode, address_id, address_snapshot, barangay_name, latitude, longitude, status, created_at, cancelled_at)
             VALUES (?, ?, ?, '911_general', ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE status = VALUES(status), handoff_mode = VALUES(handoff_mode), cancelled_at = VALUES(cancelled_at)",
            [
                substr(Val::str($a['reference_code'] ?? '') ?: "EMG-{$nowMs}", 0, 40),
                $idempotencyKey,
                $user->userId,
                Val::bool($a['handoff_mode'] ?? null) ? substr((string) $a['handoff_mode'], 0, 40) : null,
                Val::isInteger($addressId) && $addressId > 0 ? (int) $addressId : null,
                mb_substr(Val::raw($a['address_snapshot'] ?? ''), 0, 500),
                mb_substr(Val::raw($a['barangay_name'] ?? ''), 0, 120),
                $lat,
                $lng,
                $status,
                $now,
                Database::toDateTime($a['cancelled_at'] ?? null),
            ]
        );
        $alertId = $this->db->scalar('SELECT alert_id FROM emergency_alerts WHERE idempotency_key = ? LIMIT 1', [$idempotencyKey]);
        if ($status === 'submitted') {
            $this->notifier->toAdmins(
                'New 911 Emergency SOS Alert',
                'Alert ' . substr(Val::raw($a['reference_code'] ?? ''), 0, 40) . ' triggered from Brgy. ' . mb_substr(Val::raw($a['barangay_name'] ?? ''), 0, 80) . '.',
                'Alert'
            );
        }
        $this->realtime->sync('full');
        return $this->ok($alertId !== null ? ['alertId' => (int) $alertId] : [], 201);
    }

    /** PATCH /api/alerts/{id} — e.g. the customer cancels the alert. */
    public function update(Request $request): Response
    {
        $user = $this->requireUser($request);
        $alertId = $request->intParam('id');
        if ($alertId <= 0) {
            $this->fail(400, 'Invalid alert ID.');
        }
        $status = Val::str($request->input('status')) ?: 'cancelled';
        if (!in_array($status, ['submitted', 'cancelled', 'queued_offline'], true)) {
            $this->fail(400, 'Invalid emergency alert status.');
        }
        $owner = $this->db->scalar('SELECT user_id FROM emergency_alerts WHERE alert_id = ? LIMIT 1', [$alertId]);
        if ($owner === null) {
            $this->fail(404, 'Alert not found.');
        }
        if (!$user->isApprovedAdmin() && (int) $owner !== $user->userId) {
            $this->fail(403, 'Not authorized.');
        }
        $this->db->execute('UPDATE emergency_alerts SET status = ?, cancelled_at = ? WHERE alert_id = ?', [$status, Database::toDateTime($request->input('cancelled_at')), $alertId]);
        $this->realtime->sync('full');
        return $this->ok(['alertId' => $alertId]);
    }

    /** POST /api/alerts/{id}/verify — Admin only. */
    public function verify(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->isApprovedAdmin()) {
            $this->fail(403, 'Admin access required.');
        }
        $alertId = $request->intParam('id');
        if ($alertId <= 0) {
            $this->fail(400, 'Invalid alert ID.');
        }
        $decision = Val::raw($request->input('decision')) ?: 'genuine';
        if (!in_array($decision, ['genuine', 'false_alarm', 'accidental_press'], true)) {
            $this->fail(400, 'Invalid verification decision.');
        }
        $verifier = Val::raw($request->input('verifierName')) ?: $user->fullName();
        $notes = Val::raw($request->input('notes'));
        $this->db->transaction(function (Database $db) use ($alertId, $decision, $user, $verifier, $notes) {
            $db->execute("UPDATE emergency_alerts SET status = 'verified' WHERE alert_id = ?", [$alertId]);
            $db->execute(
                'INSERT INTO alert_verifications (alert_id, decision, verified_by_id, verified_by_name, notes, verified_at) VALUES (?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE decision = VALUES(decision), notes = VALUES(notes), verified_at = VALUES(verified_at)',
                [$alertId, $decision, $user->userId, mb_substr($verifier, 0, 120), mb_substr($notes, 0, 500), Database::now()]
            );
        });
        $this->realtime->sync('full');
        return $this->ok();
    }
}
