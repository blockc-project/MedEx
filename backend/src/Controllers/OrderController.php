<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Auth\AuthUser;
use MedEx\Core\Database;
use MedEx\Exceptions\CouponRejectedException;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Rules\WorkflowRules;
use MedEx\Services\OrderPlacementService;
use MedEx\Services\UploadService;
use MedEx\Support\Val;

/**
 * Module 1 (Order feature) and Module 2 (Store): placing, cancelling and progressing orders,
 * and the pharmacist's prescription (Rx) review.
 */
final class OrderController extends Controller
{
    /** POST /api/orders */
    public function place(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->isApprovedAdmin() && (!$user->isApproved() || !$user->can('orders:place'))) {
            $this->fail(403, 'Only approved customer accounts can place medicine orders.');
        }
        $order = $request->body();
        $rawItems = is_array($order['items'] ?? null) ? $order['items'] : [];
        if ($rawItems === []) {
            $this->fail(400, 'Order must contain at least one item.');
        }

        // Add up quantities per product so a purchase limit cannot be split across lines.
        $qtyByProduct = [];
        foreach ($rawItems as $it) {
            $pid = Val::num(is_array($it) ? ($it['product_id'] ?? null) : null);
            $qty = Val::num(is_array($it) ? ($it['quantity'] ?? null) : null);
            if (!Val::isInteger($pid) || $pid <= 0 || !Val::isInteger($qty) || $qty <= 0) {
                $this->fail(400, 'Invalid product quantity in order.');
            }
            $qtyByProduct[(int) $pid] = ($qtyByProduct[(int) $pid] ?? 0) + (int) $qty;
        }

        // Save the prescription file first (if any).
        $rx = null;
        if (array_key_exists('prescription', $order) && $order['prescription'] !== null) {
            $rxInput = is_array($order['prescription']) ? $order['prescription'] : [];
            $rx = $this->savePrescription(Val::str($rxInput['file_preview_url'] ?? ''), "u{$user->userId}", 'Prescription attachment is required.', 'Invalid prescription attachment URL.');
            $order['prescription'] = $rxInput;
        }

        $service = new OrderPlacementService($this->db, $this->container->inventory(), $this->notifier);
        try {
            $bundle = $service->place($user, $qtyByProduct, $order, $rx);
        } catch (CouponRejectedException $e) {
            $service->logCouponFailure($user->userId, $e);
            throw $e;
        }

        foreach ($bundle['updatedProducts'] as $p) {
            $this->realtime->delta('products', 'UPDATE', $p, null);
        }
        $this->realtime->sync('full');
        return $this->ok([
            'orderRow' => $bundle['orderRow'],
            'items' => $bundle['items'],
            'history' => $bundle['history'],
            'payment' => $bundle['payment'],
            'prescription' => $bundle['prescription'],
        ], 201);
    }

    /** POST /api/orders/{id}/cancel — before preparation finishes; reserved stock goes back. */
    public function cancel(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderId = $this->orderIdParam($request);
        $reason = mb_substr(Val::str($request->input('reason')), 0, 300) ?: 'Cancelled by resident; reserved stock released';

        $restored = $this->db->transaction(function (Database $db) use ($user, $orderId, $reason) {
            $ord = $db->selectOne('SELECT * FROM orders WHERE order_id = ? FOR UPDATE', [$orderId]);
            if ($ord === null) {
                $this->fail(404, 'Order not found.');
            }
            $allowed = (int) $ord['resident_id'] === $user->userId
                || ((int) $ord['merchant_id'] === $user->userId && $user->isApproved())
                || $user->isApprovedAdmin();
            if (!$allowed) {
                $this->fail(403, 'Not authorized to cancel this order.');
            }
            if (in_array($ord['status'], ['ready_for_pickup', 'out_for_delivery', 'delivered', 'cancelled'], true)) {
                $this->fail(400, 'Order can no longer be cancelled after preparation/pickup.');
            }
            $db->execute("UPDATE orders SET status = 'cancelled', cancel_reason = ? WHERE order_id = ?", [$reason, $orderId]);
            $updated = $this->restockOrder($db, $user, $orderId, 'cancel_restock', "Order cancelled: {$reason}");
            $db->execute("INSERT INTO order_status_history (order_id, status, note, created_at) VALUES (?, 'cancelled', ?, ?)", [$orderId, $reason, Database::now()]);
            return $updated;
        });

        foreach ($restored as $p) {
            $this->realtime->delta('products', 'UPDATE', $p, null);
        }
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** POST /api/orders/{id}/return-failed — "Customer Not Home": package goes back, stock restored. */
    public function returnFailedDelivery(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderId = $this->orderIdParam($request);
        $reason = mb_substr(Val::str($request->input('reason')), 0, 300) ?: 'Customer not home — undelivered medicines returned to pharmacy and stock restored';

        $restored = $this->db->transaction(function (Database $db) use ($user, $orderId, $reason) {
            $ord = $db->selectOne('SELECT order_id, order_code, resident_id, merchant_id, status FROM orders WHERE order_id = ? FOR UPDATE', [$orderId]);
            if ($ord === null) {
                $this->fail(404, 'Order not found.');
            }
            $deliv = $db->selectOne('SELECT delivery_id, rider_id, status FROM deliveries WHERE order_id = ? FOR UPDATE', [$orderId]);
            $allowed = $user->isApprovedAdmin()
                || ((int) $ord['merchant_id'] === $user->userId && $user->isApproved())
                || ($user->role === 'rider' && $user->isApproved() && $deliv !== null && (int) $deliv['rider_id'] === $user->userId);
            if (!$allowed) {
                $this->fail(403, 'Only the assigned rider, pharmacy, or Admin can return this delivery.');
            }
            if ($ord['status'] === 'delivered' || $ord['status'] === 'cancelled') {
                $this->fail(400, 'Order is already finalized.');
            }
            if ($deliv === null || $deliv['status'] !== 'not_home') {
                $this->fail(400, 'Order must be marked Customer Not Home before returning to pharmacy.');
            }

            $now = Database::now();
            $db->execute("UPDATE deliveries SET status = 'failed', failure_reason = ? WHERE delivery_id = ?", [$reason, (int) $deliv['delivery_id']]);
            $db->execute("UPDATE orders SET status = 'cancelled', cancel_reason = ? WHERE order_id = ?", [$reason, $orderId]);
            $updated = $this->restockOrder($db, $user, $orderId, 'return_restock', "Failed delivery returned to pharmacy: {$reason}");
            $db->execute("INSERT INTO order_status_history (order_id, status, note, created_at) VALUES (?, 'cancelled', ?, ?)", [$orderId, "Returned to Pharmacy: {$reason}", $now]);

            $code = (string) ($ord['order_code'] ?: "MDX-{$orderId}");
            $this->notifier->toUser((int) $ord['resident_id'], "Order {$code} Returned to Pharmacy", "{$reason}. Please place a new order when someone is available to receive it.", 'Delivery');
            $this->notifier->toUser((int) $ord['merchant_id'], "Returned Order {$code} — Stock Restored", "{$reason}. Medicine quantities have been automatically returned to your inventory.", 'Order');
            return $updated;
        });

        foreach ($restored as $p) {
            $this->realtime->delta('products', 'UPDATE', $p, null);
        }
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** PATCH /api/orders/{id}/status — role-checked step in the order lifecycle. */
    public function updateStatus(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderId = $this->orderIdParam($request);
        $status = Val::str($request->input('status'));
        if ($status === '') {
            $this->fail(400, 'Status is required.');
        }
        $note = $request->input('note');
        $hasCancelReason = $request->has('cancel_reason') && $request->input('cancel_reason') !== null;

        $this->db->transaction(function (Database $db) use ($user, $orderId, $status, $note, $hasCancelReason, $request) {
            $ord = $db->selectOne('SELECT resident_id, merchant_id, status FROM orders WHERE order_id = ? FOR UPDATE', [$orderId]);
            if ($ord === null) {
                $this->fail(404, 'Order not found.');
            }
            $deliv = $db->selectOne('SELECT rider_id FROM deliveries WHERE order_id = ? FOR UPDATE', [$orderId]);
            $rx = $db->selectOne('SELECT status FROM prescriptions WHERE order_id = ? LIMIT 1', [$orderId]);

            $canManageDispatch = $user->can('deliveries:assign_rider');
            $isAssignedRider = $user->role === 'rider' && $user->isApproved() && $deliv !== null && (int) $deliv['rider_id'] === $user->userId;
            $allowed = $user->isApprovedAdmin() || $canManageDispatch
                || (int) $ord['resident_id'] === $user->userId
                || ((int) $ord['merchant_id'] === $user->userId && $user->isApproved())
                || $isAssignedRider;
            if (!$allowed) {
                $this->fail(403, 'Not authorized to update this order.');
            }
            if ($status === 'delivered' && !$user->isApprovedAdmin() && !$canManageDispatch) {
                $this->fail(403, 'Completing delivery requires verifying the 4-digit resident confirmation PIN.');
            }
            $transition = WorkflowRules::canTransitionOrderStatus((string) $ord['status'], $status, $user->role, [
                'prescriptionStatus' => $rx['status'] ?? null,
                'isAssignedRider' => $isAssignedRider,
                'canManageDispatch' => $canManageDispatch,
            ]);
            if (!$transition->valid) {
                $this->fail(400, $transition->error ?? 'Invalid order status transition.');
            }

            if ($hasCancelReason) {
                $db->execute('UPDATE orders SET status = ?, cancel_reason = ? WHERE order_id = ?', [$status, mb_substr((string) $request->input('cancel_reason'), 0, 300), $orderId]);
            } else {
                $db->execute('UPDATE orders SET status = ? WHERE order_id = ?', [$status, $orderId]);
            }
            $db->execute(
                'INSERT INTO order_status_history (order_id, status, note, created_at) VALUES (?, ?, ?, ?)',
                [$orderId, $status, Val::bool($note) ? mb_substr((string) $note, 0, 300) : null, Database::now()]
            );
        });

        $this->realtime->sync('full');
        return $this->ok();
    }

    /** POST /api/orders/{id}/prescription/review — the pharmacist approves or rejects the Rx. */
    public function reviewPrescription(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderId = $this->orderIdParam($request);
        $decision = $request->input('decision');
        if ($decision !== 'approved' && $decision !== 'rejected') {
            $this->fail(400, 'Decision must be approved or rejected.');
        }
        $rx = $this->db->selectOne('SELECT merchant_id FROM prescriptions WHERE order_id = ? LIMIT 1', [$orderId]);
        if ($rx === null) {
            $this->fail(404, 'Prescription not found.');
        }
        if (!$user->isApprovedAdmin() && !((int) $rx['merchant_id'] === $user->userId && $user->isApproved())) {
            $this->fail(403, 'Only the assigned pharmacy can review Rx.');
        }
        $reviewer = Val::raw($request->input('reviewerName')) ?: "{$user->firstName} {$user->lastName}";
        $rejectReason = $request->input('rejectReason');
        $remarks = $request->input('remarks');
        $this->db->execute(
            'UPDATE prescriptions SET status = ?, reviewed_by = ?, reviewed_at = ?, reject_reason = ?, remarks = ? WHERE order_id = ?',
            [
                $decision,
                mb_substr($reviewer, 0, 120),
                Database::now(),
                $decision === 'rejected' && Val::bool($rejectReason) ? mb_substr((string) $rejectReason, 0, 255) : null,
                $decision === 'rejected' && Val::bool($remarks) ? mb_substr((string) $remarks, 0, 500) : null,
                $orderId,
            ]
        );
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** PUT /api/orders/{id}/prescription — customer uploads a new Rx after a rejection. */
    public function reuploadPrescription(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderId = $this->orderIdParam($request);
        $b = $request->body();
        $ord = $this->db->selectOne('SELECT resident_id, merchant_id, status FROM orders WHERE order_id = ? LIMIT 1', [$orderId]);
        if ($ord === null) {
            $this->fail(404, 'Order not found.');
        }
        if (!$user->isApprovedAdmin() && (int) $ord['resident_id'] !== $user->userId) {
            $this->fail(403, 'Not authorized to re-upload Rx.');
        }
        if ($ord['status'] === 'delivered' || $ord['status'] === 'cancelled') {
            $this->fail(400, 'Finalized orders cannot update prescription proof.');
        }
        $rx = $this->savePrescription(Val::str($b['file_preview_url'] ?? ''), "u{$user->userId}-o{$orderId}", 'Prescription document proof is required.', 'Invalid or unsafe prescription document URL.');
        $fileType = Val::str($b['file_type'] ?? '');
        $now = Database::now();

        $this->db->transaction(function (Database $db) use ($orderId, $ord, $b, $rx, $fileType, $now) {
            $db->execute("UPDATE orders SET status = 'awaiting_prescription_review' WHERE order_id = ?", [$orderId]);
            $db->execute(
                "INSERT INTO order_status_history (order_id, status, note, created_at) VALUES (?, 'awaiting_prescription_review', 'New prescription document uploaded by resident', ?)",
                [$orderId, $now]
            );
            $db->execute(
                "INSERT INTO prescriptions (order_id, resident_id, merchant_id, patient_name, doctor_name, license_no, date_issued, valid_until, file_name, file_type, file_preview_url, storage_path, status, reject_reason, remarks, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending_review', NULL, NULL, ?)
                 ON DUPLICATE KEY UPDATE
                   patient_name = VALUES(patient_name), doctor_name = VALUES(doctor_name), license_no = VALUES(license_no),
                   date_issued = VALUES(date_issued), valid_until = VALUES(valid_until), file_name = VALUES(file_name),
                   file_type = VALUES(file_type), file_preview_url = VALUES(file_preview_url), storage_path = VALUES(storage_path),
                   status = 'pending_review', reject_reason = NULL, remarks = NULL",
                [
                    $orderId, (int) $ord['resident_id'], (int) $ord['merchant_id'],
                    mb_substr(Val::str($b['patient_name'] ?? ''), 0, 140),
                    mb_substr(Val::str($b['doctor_name'] ?? ''), 0, 140),
                    mb_substr(Val::str($b['license_no'] ?? ''), 0, 60),
                    substr(Val::str($b['date_issued'] ?? ''), 0, 10),
                    Val::bool($b['valid_until'] ?? null) ? substr(Val::str($b['valid_until']), 0, 10) : null,
                    mb_substr(Val::str($b['file_name'] ?? '') ?: 'prescription.png', 0, 255),
                    in_array($fileType, ['jpg', 'png', 'pdf'], true) ? $fileType : 'png',
                    $rx['preview'],
                    $rx['storage'],
                    $now,
                ]
            );
        });

        $this->realtime->sync('full');
        return $this->ok();
    }

    // ------------------------------------------------------------------

    private function orderIdParam(Request $request): int
    {
        $id = $request->intParam('id');
        if ($id <= 0) {
            $this->fail(400, 'Invalid order ID.');
        }
        return $id;
    }

    /**
     * Put every item of the order back into stock and log it.
     * @return array<int,array<string,mixed>> refreshed product rows
     */
    private function restockOrder(Database $db, AuthUser $user, int $orderId, string $type, string $note): array
    {
        $ledger = $this->container->inventory();
        $updated = [];
        foreach ($db->select('SELECT product_id, product_name, merchant_id, quantity FROM order_items WHERE order_id = ?', [$orderId]) as $it) {
            $pid = (int) $it['product_id'];
            $qty = (int) $it['quantity'];
            $before = (int) ($db->scalar('SELECT stock_quantity FROM products WHERE product_id = ? LIMIT 1', [$pid]) ?? 0);
            $db->execute('UPDATE products SET stock_quantity = stock_quantity + ?, updated_at = ? WHERE product_id = ?', [$qty, Database::now(), $pid]);
            $refreshed = $db->selectOne('SELECT * FROM products WHERE product_id = ? LIMIT 1', [$pid]);
            if ($refreshed !== null) {
                $updated[] = $refreshed;
            }
            $ledger->recordBy($user, $pid, (int) $it['merchant_id'], (string) ($it['product_name'] ?: 'Product'), $type, $qty, $before, $before + $qty, $orderId, $note);
        }
        return $updated;
    }

    /** @return array{preview:string,storage:?string} */
    private function savePrescription(string $previewUrl, string $prefix, string $missing, string $unsafe): array
    {
        if ($previewUrl === '') {
            $this->fail(400, $missing);
        }
        if (str_starts_with($previewUrl, 'data:')) {
            $path = $this->container->uploads()->saveDataUrl(UploadService::KIND_PRESCRIPTION, $prefix, $previewUrl);
            return ['preview' => $path, 'storage' => basename($path)];
        }
        if (!MedexRules::isSafeImageOrDocUrl($previewUrl)) {
            $this->fail(400, $unsafe);
        }
        return ['preview' => $previewUrl, 'storage' => null];
    }
}
