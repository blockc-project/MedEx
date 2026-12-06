<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Support\Val;

/**
 * Module 6 (Delivery) — Delivery Management department: assign riders and
 * change rider availability (including suspension).
 */
final class DeliveryManagementController extends Controller
{
    private const RIDER_STATUSES = ['active', 'available', 'assigned', 'on_delivery', 'suspended', 'inactive'];

    /** POST /api/delivery-management/deliveries/{orderId}/assign  body: {riderId} */
    public function assignRider(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('deliveries:assign_rider')) {
            $this->fail(403, 'Delivery Management permission required to assign riders.');
        }
        $orderId = $request->intParam('orderId');
        if ($orderId <= 0) {
            $this->fail(400, 'Invalid order ID.');
        }
        $riderNum = Val::num($request->input('riderId'));
        if (!Val::isInteger($riderNum) || $riderNum <= 0) {
            $this->fail(400, 'A valid rider ID is required.');
        }
        $riderId = (int) $riderNum;

        $this->db->transaction(function (Database $db) use ($orderId, $riderId, $user) {
            $ord = $db->selectOne('SELECT order_id, order_code, merchant_id, status FROM orders WHERE order_id = ? LIMIT 1', [$orderId]);
            if ($ord === null) {
                $this->fail(404, 'Order not found.');
            }
            if ($ord['status'] === 'delivered' || $ord['status'] === 'cancelled') {
                $this->fail(400, 'Finalized orders cannot be assigned.');
            }
            $rider = $db->selectOne(
                "SELECT u.user_id, u.status, u.first_name, u.last_name, rp.operational_status
                 FROM users u JOIN rider_profiles rp ON rp.user_id = u.user_id
                 WHERE u.user_id = ? AND u.role = 'rider' LIMIT 1",
                [$riderId]
            );
            if ($rider === null) {
                $this->fail(404, 'Rider profile not found.');
            }
            if ($rider['status'] !== 'approved' || in_array($rider['operational_status'], ['suspended', 'inactive'], true)) {
                $this->fail(400, 'Rider is not eligible for assignment (must be approved and active/available).');
            }
            $now = Database::now();
            $code = (string) ($db->scalar('SELECT confirmation_code FROM deliveries WHERE order_id = ? LIMIT 1', [$orderId]) ?: random_int(1000, 9999));
            $db->execute(
                "INSERT INTO deliveries (order_id, rider_id, pickup_merchant_id, status, assigned_at, requested_at, confirmation_code, code_attempts, is_flagged_for_admin, declined_by_rider_ids)
                 VALUES (?, ?, ?, 'assigned', ?, ?, ?, 0, 0, '[]')
                 ON DUPLICATE KEY UPDATE rider_id = VALUES(rider_id), status = 'assigned', assigned_at = VALUES(assigned_at)",
                [$orderId, $riderId, (int) $ord['merchant_id'], $now, $now, $code]
            );
            $db->execute("UPDATE rider_profiles SET operational_status = 'assigned', is_online = 1 WHERE user_id = ?", [$riderId]);
            $this->notifier->toUser($riderId, "Delivery Assigned: {$ord['order_code']}", "Delivery Management assigned you to {$ord['order_code']}. Proceed to pharmacy pickup.", 'Delivery');
            $this->container->audit()->write($user, 'ASSIGN_RIDER', 'delivery', $orderId, "Assigned rider #{$riderId} ({$rider['first_name']} {$rider['last_name']})");
        });
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** PATCH /api/delivery-management/riders/{riderId}/operational-status  body: {operationalStatus, reason} */
    public function setRiderStatus(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('riders:manage_operational_status')) {
            $this->fail(403, 'Delivery Management permission required.');
        }
        $riderId = $request->intParam('riderId');
        $status = $request->input('operationalStatus');
        $reason = Val::raw($request->input('reason'));
        if (!in_array($status, self::RIDER_STATUSES, true)) {
            $this->fail(400, 'Invalid rider operational status.');
        }
        if ($status === 'suspended' && !$user->can('riders:suspend_scoped') && !$user->can('users:suspend_any')) {
            $this->fail(403, 'Rider suspension permission required.');
        }
        $rider = $this->db->selectOne('SELECT role, status FROM users WHERE user_id = ? LIMIT 1', [$riderId]);
        if ($rider === null || $rider['role'] !== 'rider') {
            $this->fail(404, 'Rider account not found.');
        }

        $this->db->transaction(function (Database $db) use ($status, $riderId, $reason, $rider, $user) {
            $online = in_array($status, ['suspended', 'inactive'], true) ? 0 : 1;
            $db->execute('UPDATE rider_profiles SET operational_status = ?, is_online = ? WHERE user_id = ?', [$status, $online, $riderId]);
            if ($status === 'suspended') {
                $db->execute("UPDATE users SET status = 'suspended', status_reason = ? WHERE user_id = ?", [$reason ?: 'Suspended by Delivery Management', $riderId]);
            } elseif ($rider['status'] === 'suspended' && in_array($status, ['active', 'available'], true)) {
                $db->execute("UPDATE users SET status = 'approved', status_reason = NULL WHERE user_id = ?", [$riderId]);
            }
            $this->container->audit()->write($user, 'RIDER_OPERATIONAL_STATUS', 'rider', $riderId, "operational_status={$status}" . ($reason !== '' ? " ({$reason})" : ''));
        });
        if ($status === 'suspended') {
            $this->container->tokens()->revokeAllForUser($riderId);
        }
        $this->realtime->sync('full');
        return $this->ok();
    }
}
