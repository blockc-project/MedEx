<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Services\OrderPlacementService;
use MedEx\Support\Val;

/**
 * Module 6 (Delivery): riders claiming jobs, delivery status updates,
 * "Customer Not Home", and the 4-digit PIN that completes a delivery.
 */
final class DeliveryController extends Controller
{
    private const DELIVERY_STATUSES = ['requested', 'assigned', 'picked_up', 'delivered', 'not_home', 'failed'];

    /**
     * POST /api/deliveries/{deliveryId}/claim — a rider accepts a waiting delivery.
     * The UPDATE only matches while the delivery is still unclaimed, so if two riders
     * press Accept at the same moment, exactly one wins.
     */
    public function claim(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($user->role !== 'rider' || !$user->isApproved()) {
            $this->fail(403, 'Only approved riders can accept deliveries.');
        }
        $deliveryId = $request->intParam('deliveryId');
        if ($deliveryId <= 0) {
            $this->fail(400, 'Invalid delivery ID.');
        }
        $profile = $this->db->selectOne('SELECT operational_status, is_online FROM rider_profiles WHERE user_id = ? LIMIT 1', [$user->userId]);
        if ($profile === null) {
            $this->fail(403, 'Rider profile not found.');
        }
        if ($profile['operational_status'] === 'suspended') {
            $this->fail(403, 'Your dispatch availability is suspended by Delivery Management.');
        }
        if (!(int) $profile['is_online']) {
            $this->fail(400, 'Go online first to accept deliveries.');
        }
        $active = (int) $this->db->scalar("SELECT COUNT(*) FROM deliveries WHERE rider_id = ? AND status IN ('assigned', 'picked_up')", [$user->userId]);
        $max = MedexRules::MAX_ACTIVE_DELIVERIES_PER_RIDER;
        if ($active >= $max) {
            $this->fail(400, "You already have {$max} active deliveries. Finish one first.");
        }

        $claimed = $this->db->execute(
            "UPDATE deliveries SET rider_id = ?, status = 'assigned', assigned_at = ?, rider_lat = 14.833, rider_lng = 120.283
             WHERE delivery_id = ? AND status = 'requested' AND rider_id IS NULL
               AND NOT JSON_CONTAINS(COALESCE(declined_by_rider_ids, '[]'), ?)",
            [$user->userId, Database::now(), $deliveryId, (string) $user->userId]
        );
        if ($claimed !== 1) {
            $holder = $this->db->selectOne('SELECT rider_id FROM deliveries WHERE delivery_id = ? LIMIT 1', [$deliveryId]);
            $mine = $holder !== null && (int) $holder['rider_id'] === $user->userId;
            $this->fail(409, $mine ? 'You already accepted this delivery.' : 'Another rider already took this delivery.');
        }

        $row = $this->db->selectOne(
            'SELECT o.order_id, o.order_code, o.resident_id, o.merchant_id FROM deliveries d JOIN orders o ON o.order_id = d.order_id WHERE d.delivery_id = ? LIMIT 1',
            [$deliveryId]
        );
        if ($row !== null) {
            $rider = $user->fullName();
            $this->notifier->toUser((int) $row['resident_id'], "Rider assigned to {$row['order_code']}", "{$rider} will deliver your order.", 'Delivery');
            $this->notifier->toUser((int) $row['merchant_id'], "Rider coming for {$row['order_code']}", "{$rider} accepted the pickup.", 'Delivery');
        }
        $this->realtime->sync('full');
        return $this->ok(['deliveryId' => $deliveryId, 'riderId' => $user->userId]);
    }

    /** PUT /api/orders/{id}/delivery — create or update the delivery record of an order. */
    public function upsert(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderId = $request->intParam('id');
        if ($orderId <= 0) {
            $this->fail(400, 'Invalid order ID.');
        }
        $d = $request->body();
        $next = Val::str($d['status'] ?? '') ?: 'requested';
        if (!in_array($next, self::DELIVERY_STATUSES, true)) {
            $this->fail(400, 'Invalid delivery status.');
        }

        $ord = $this->db->selectOne('SELECT merchant_id, resident_id FROM orders WHERE order_id = ? LIMIT 1', [$orderId]);
        if ($ord === null) {
            $this->fail(404, 'Order not found.');
        }
        $canManageDispatch = $user->can('deliveries:assign_rider');
        $isStoreOwner = (int) $ord['merchant_id'] === $user->userId && $user->isApproved();
        $isApprovedRider = $user->role === 'rider' && $user->isApproved();
        if (!($user->isApprovedAdmin() || $canManageDispatch || $isStoreOwner || $isApprovedRider)) {
            $this->fail(403, 'Not authorized to update delivery.');
        }
        if ($isApprovedRider && !$user->isApprovedAdmin() && !$canManageDispatch) {
            $status = $this->db->scalar('SELECT operational_status FROM rider_profiles WHERE user_id = ? LIMIT 1', [$user->userId]);
            if ($status === 'suspended') {
                $this->fail(403, 'Suspended riders cannot update deliveries.');
            }
        }
        if ($next === 'delivered' && !$user->isApprovedAdmin() && !$canManageDispatch) {
            $this->fail(403, 'Delivery completion requires verifying the 4-digit resident PIN.');
        }

        $prev = $this->db->selectOne('SELECT delivery_id, status, rider_id, declined_by_rider_ids FROM deliveries WHERE order_id = ? LIMIT 1', [$orderId]);
        if ($prev !== null && $prev['rider_id'] !== null && (int) $prev['rider_id'] !== $user->userId
            && $prev['status'] !== 'requested' && !$user->isApprovedAdmin() && !$canManageDispatch && !$isStoreOwner) {
            $this->fail(403, 'This delivery is assigned to another rider.');
        }

        // A rider (not also dispatch/admin/store) may only move a delivery already assigned to them.
        // Taking a waiting job must go through /claim. Declining is still allowed.
        $riderOnly = $isApprovedRider && !$user->isApprovedAdmin() && !$canManageDispatch && !$isStoreOwner;
        if ($riderOnly) {
            $isDecline = $next === 'requested' && ($prev['status'] ?? null) === 'requested';
            $ownsIt = $prev !== null && (int) $prev['rider_id'] === $user->userId;
            if (!$isDecline && !$ownsIt) {
                $this->fail(403, 'Accept this delivery first before updating it.');
            }
            if ($isDecline) {
                $list = Val::numberList($prev['declined_by_rider_ids'] ?? '[]');
                if (!in_array($user->userId, $list, false)) {
                    $list[] = $user->userId;
                }
                $d['declined_by_rider_ids'] = $list;
                $d['rider_id'] = null;
            }
        }

        $declinedJson = json_encode(array_map('intval', Val::numberList(is_array($d['declined_by_rider_ids'] ?? null) ? $d['declined_by_rider_ids'] : [])));
        $riderId = isset($d['rider_id']) ? Val::int($d['rider_id']) : null;
        if ($isApprovedRider && !$user->isApprovedAdmin() && !$canManageDispatch && $next === 'assigned') {
            $riderId = $user->userId;
        }
        $failureReason = Val::bool($d['failure_reason'] ?? null) ? mb_substr((string) $d['failure_reason'], 0, 300) : null;

        $this->db->execute(
            'INSERT INTO deliveries (order_id, rider_id, pickup_merchant_id, status, failure_reason, assigned_at, picked_up_at, delivered_at, requested_at, confirmation_code, code_attempts, is_flagged_for_admin, rider_lat, rider_lng, declined_by_rider_ids)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
               rider_id = VALUES(rider_id), status = VALUES(status), failure_reason = VALUES(failure_reason),
               assigned_at = VALUES(assigned_at), picked_up_at = VALUES(picked_up_at), delivered_at = VALUES(delivered_at),
               rider_lat = VALUES(rider_lat), rider_lng = VALUES(rider_lng), declined_by_rider_ids = VALUES(declined_by_rider_ids)',
            [
                $orderId,
                $riderId,
                (int) $ord['merchant_id'],
                $next,
                $failureReason,
                Database::toDateTime($d['assigned_at'] ?? null),
                Database::toDateTime($d['picked_up_at'] ?? null),
                Database::toDateTime($d['delivered_at'] ?? null),
                Database::toDateTime($d['requested_at'] ?? null) ?? Database::now(),
                (string) random_int(1000, 9999), // PIN is created by the server, only on first insert
                $user->isApprovedAdmin() ? Val::int($d['code_attempts'] ?? 0) : 0,
                Val::bool($d['is_flagged_for_admin'] ?? null) ? 1 : 0,
                isset($d['rider_lat']) ? Val::num($d['rider_lat']) : null,
                isset($d['rider_lng']) ? Val::num($d['rider_lng']) : null,
                $declinedJson,
            ]
        );

        if ($next === 'delivered' && $riderId && ($prev['status'] ?? null) !== 'delivered') {
            $this->db->execute('UPDATE rider_profiles SET total_deliveries = total_deliveries + 1 WHERE user_id = ?', [$riderId]);
        }

        if ($next === 'not_home' && ($prev['status'] ?? null) !== 'not_home') {
            $meta = $this->db->selectOne('SELECT order_code, status FROM orders WHERE order_id = ? LIMIT 1', [$orderId]);
            $reason = $failureReason ?? 'Resident not home upon arrival';
            $code = $meta['order_code'] ?? "MDX-{$orderId}";
            $this->db->execute(
                'INSERT INTO order_status_history (order_id, status, note, created_at) VALUES (?, ?, ?, ?)',
                [$orderId, $meta['status'] ?? 'out_for_delivery', "Customer Not Home: {$reason}", Database::now()]
            );
            $this->notifier->toUser((int) $ord['resident_id'], "Delivery Attempt Failed ({$code})", "Your rider marked you Not Home ({$reason}). The rider can retry delivery or return the medicines to the pharmacy.", 'Delivery');
            $this->notifier->toUser((int) $ord['merchant_id'], "Customer Not Home ({$code})", "Rider reported an unsuccessful delivery attempt ({$reason}). You can confirm return & restock once medicines come back.", 'Delivery');
        }

        $saved = $this->db->scalar('SELECT delivery_id FROM deliveries WHERE order_id = ? LIMIT 1', [$orderId]);
        $this->realtime->sync('full');
        return $this->ok($saved !== null ? ['deliveryId' => (int) $saved] : []);
    }

    /**
     * POST /api/orders/{id}/delivery/verify-code — the rider enters the customer's 4-digit PIN.
     * 3 wrong attempts flag the delivery for Admin. A correct PIN completes the order and
     * records the rider's earning (once).
     */
    public function verifyCode(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderId = $request->intParam('id');
        if ($orderId <= 0) {
            $this->fail(400, 'Invalid order ID.');
        }
        $code = Val::str($request->input('code'));
        if ($code === '') {
            $this->fail(400, 'Confirmation PIN code is required.');
        }

        $outcome = $this->db->transaction(function (Database $db) use ($user, $orderId, $code) {
            $ord = $db->selectOne('SELECT order_id, order_code, resident_id, merchant_id, status, delivery_fee FROM orders WHERE order_id = ? FOR UPDATE', [$orderId]);
            if ($ord === null) {
                $this->fail(404, 'Order not found.');
            }
            $deliv = $db->selectOne('SELECT delivery_id, rider_id, status, confirmation_code, code_attempts, is_flagged_for_admin FROM deliveries WHERE order_id = ? FOR UPDATE', [$orderId]);
            if ($deliv === null) {
                $this->fail(404, 'Delivery record not found.');
            }
            $isAssignedRider = $user->role === 'rider' && $user->isApproved() && (int) $deliv['rider_id'] === $user->userId;
            if (!$user->isApprovedAdmin() && !$isAssignedRider) {
                $this->fail(403, 'Only the assigned approved rider can verify the delivery confirmation PIN.');
            }
            if ($isAssignedRider && $db->scalar('SELECT operational_status FROM rider_profiles WHERE user_id = ? LIMIT 1', [$user->userId]) === 'suspended') {
                $this->fail(403, 'Your rider dispatch availability is currently suspended.');
            }
            if ($ord['status'] === 'delivered' || $ord['status'] === 'cancelled' || $deliv['status'] === 'delivered') {
                $this->fail(400, 'Delivery is already finalized.');
            }
            $pay = $db->selectOne('SELECT method, status FROM payments WHERE order_id = ? LIMIT 1', [$orderId]);
            if ($pay !== null && $pay['method'] === 'COD' && $pay['status'] !== 'collected') {
                $this->fail(400, 'Record COD cash collection before entering the 4-digit code.');
            }

            $now = Database::now();
            if (!self::pinMatches((string) $deliv['confirmation_code'], $code)) {
                $attempts = (int) $deliv['code_attempts'] + 1;
                $flagged = $attempts >= 3 || !empty($deliv['is_flagged_for_admin']);
                $db->execute('UPDATE deliveries SET code_attempts = ?, is_flagged_for_admin = ? WHERE delivery_id = ?', [$attempts, $flagged ? 1 : 0, (int) $deliv['delivery_id']]);
                if ($attempts === 3) {
                    $this->notifier->toAdmins("3 Failed Delivery Code Attempts ({$ord['order_code']})", 'Rider entered wrong confirmation code 3 times. Flagged for admin review.', 'Delivery');
                }
                return ['matched' => false, 'attempts' => $attempts, 'flagged' => $flagged];
            }

            $db->execute("UPDATE deliveries SET status = 'delivered', delivered_at = ? WHERE delivery_id = ?", [$now, (int) $deliv['delivery_id']]);
            $db->execute("UPDATE orders SET status = 'delivered' WHERE order_id = ?", [$orderId]);
            $db->execute("INSERT INTO order_status_history (order_id, status, note, created_at) VALUES (?, 'delivered', 'Confirmed via 4-digit resident code', ?)", [$orderId, $now]);

            $riderId = (int) ($deliv['rider_id'] ?: $user->userId);
            $fee = (float) ($ord['delivery_fee'] ?: OrderPlacementService::DELIVERY_FEE);
            $db->execute(
                "UPDATE rider_profiles SET total_deliveries = total_deliveries + 1,
                        operational_status = CASE WHEN operational_status = 'suspended' THEN 'suspended' ELSE 'available' END
                 WHERE user_id = ?",
                [$riderId]
            );
            $db->execute(
                "INSERT IGNORE INTO rider_earnings (rider_id, delivery_id, order_code, amount, payout_status, created_at) VALUES (?, ?, ?, ?, 'pending', ?)",
                [$riderId, (int) $deliv['delivery_id'], $ord['order_code'], $fee, $now]
            );
            return ['matched' => true, 'attempts' => (int) $deliv['code_attempts'], 'flagged' => false, 'deliveryFee' => $fee];
        });

        $this->realtime->sync('full');
        if (!$outcome['matched']) {
            // The attempt counter was saved (committed) before answering with an error.
            $this->fail(400, $outcome['flagged']
                ? 'Incorrect code (3rd attempt). Delivery flagged for Admin review.'
                : "Incorrect 4-digit code. Attempt {$outcome['attempts']} of 3.", [
                    'attempts' => $outcome['attempts'],
                    'flagged' => $outcome['flagged'],
                ]);
        }
        return $this->ok(['attempts' => $outcome['attempts'], 'flagged' => false, 'deliveryFee' => $outcome['deliveryFee']]);
    }
}
