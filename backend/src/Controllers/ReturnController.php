<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\CouponRules;
use MedEx\Rules\MedexRules;
use MedEx\Rules\WorkflowRules;
use MedEx\Support\Val;

/**
 * Module 3 (Return and Refund): customer requests, pharmacy responses,
 * escalation, and Customer Service decisions.
 */
final class ReturnController extends Controller
{
    private const REASONS = ['wrong_item', 'damaged_item', 'expired_product', 'missing_item', 'quality_issue', 'other'];

    /** POST /api/returns — the refund amount is computed from the order's own lines, never typed in. */
    public function create(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('returns:request') && !$user->isApprovedAdmin()) {
            $this->fail(403, 'Only customers can submit return/refund requests.');
        }
        $b = $request->body();
        $orderNum = Val::num($b['order_id'] ?? null);
        if (!Val::isInteger($orderNum) || $orderNum <= 0) {
            $this->fail(400, 'Valid order ID is required.');
        }
        $orderId = (int) $orderNum;
        $reason = in_array($b['reason_code'] ?? null, self::REASONS, true) ? $b['reason_code'] : 'other';
        $description = Val::str($b['description'] ?? '');
        if ($description === '') {
            $this->fail(400, 'Please describe the return/refund reason.');
        }
        $check = MedexRules::validateCommentPrivacy($description, 1000);
        if (!$check->valid) {
            $this->fail(400, $check->error ?? 'Invalid return description.');
        }

        $ord = $this->db->selectOne('SELECT order_id, order_code, resident_id, merchant_id, status, total_amount FROM orders WHERE order_id = ? LIMIT 1', [$orderId]);
        if ($ord === null) {
            $this->fail(404, 'Order not found.');
        }
        if ((int) $ord['resident_id'] !== $user->userId) {
            $this->fail(400, 'You can only request a return/refund for your own order.');
        }
        if ($ord['status'] !== 'delivered') {
            $this->fail(400, 'Return or refund requests are only available after delivery.');
        }
        if ($this->db->scalar("SELECT COUNT(*) FROM return_refund_requests WHERE order_id = ? AND status <> 'cs_dismissed'", [$orderId]) > 0) {
            $this->fail(400, 'A return/refund request already exists for this order.');
        }

        $lines = $this->db->select('SELECT order_item_id, product_id, product_name, unit_price, quantity FROM order_items WHERE order_id = ?', [$orderId]);
        $built = CouponRules::buildReturnItems($lines, is_array($b['items'] ?? null) ? $b['items'] : []);
        if (!$built['ok']) {
            $this->fail(400, $built['error']);
        }
        $photos = CouponRules::validateReturnPhotos($b['photo_urls'] ?? null);
        if (!$photos['ok']) {
            $this->fail(400, $photos['error']);
        }
        $amount = min((float) $ord['total_amount'], $built['amount']);
        $ref = CouponRules::buildReturnRefCode();
        $now = Database::now();

        $id = $this->db->insert(
            "INSERT INTO return_refund_requests (reference_code, order_id, resident_id, merchant_id, reason_code, description, requested_refund_amount, items_json, photo_urls, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'requested', ?, ?)",
            [$ref, $orderId, $user->userId, (int) $ord['merchant_id'], $reason, $description, $amount,
                json_encode($built['items'], JSON_UNESCAPED_UNICODE), json_encode($photos['photos']), $now, $now]
        );
        $itemsText = implode(', ', array_map(fn ($i) => "{$i['quantity']}x {$i['product_name']}", $built['items']));
        $this->notifier->toUser(
            (int) $ord['merchant_id'],
            "Return Request {$ref}",
            'Customer requested a ₱' . number_format($amount, 2, '.', '') . " refund for {$itemsText} on {$ord['order_code']}, with " . count($photos['photos']) . ' photo(s). Please review.',
            'Order'
        );
        $saved = $this->db->selectOne('SELECT * FROM return_refund_requests WHERE return_id = ? LIMIT 1', [$id]);
        $this->realtime->sync('full');
        return $this->ok(['returnRequest' => $saved], 201);
    }

    /** PATCH /api/returns/{id}/merchant-respond — approve, reject, item received, refunded. */
    public function merchantRespond(Request $request): Response
    {
        $user = $this->requireUser($request);
        $returnId = $this->returnId($request);
        $status = Val::strict($request->input('status'));
        $refundRef = mb_substr(Val::str($request->input('refundReference')), 0, 120);
        if ($status === 'refunded' && mb_strlen($refundRef) < 4) {
            $this->fail(400, 'Enter the refund reference (e.g. GCash reference no. or "Cash returned by rider") before marking it refunded.');
        }
        $note = Val::raw($request->input('responseNote'));
        if ($note !== '') {
            $check = MedexRules::validateCommentPrivacy($note, 800);
            if (!$check->valid) {
                $this->fail(400, $check->error ?? 'Invalid response note.');
            }
        }
        $existing = $this->findReturn($returnId);
        $isStoreOwner = (int) $existing['merchant_id'] === $user->userId && $user->isApproved();
        if (!$user->isApprovedAdmin() && !$isStoreOwner) {
            $this->fail(403, 'Only the assigned Store/Merchant can respond to this return request.');
        }
        if ($status === '' || !WorkflowRules::canTransitionReturnRefundStatus((string) $existing['status'], $status, $user->role)) {
            $this->fail(400, 'Invalid return/refund status transition for store.');
        }

        $approved = $this->approvedAmount($request, $existing, $status === 'store_rejected');
        $now = Database::now();
        $nextNote = mb_substr(trim($note), 0, 800) ?: (string) ($existing['store_response_note'] ?? '');
        $this->db->execute(
            "UPDATE return_refund_requests
             SET status = ?, approved_refund_amount = ?, store_response_note = ?, store_responded_by = ?, store_responded_at = ?,
                 item_received_at = CASE WHEN ? = 'item_received' THEN ? ELSE item_received_at END,
                 refunded_at = CASE WHEN ? = 'refunded' THEN ? ELSE refunded_at END,
                 refund_reference = CASE WHEN ? = 'refunded' THEN ? ELSE refund_reference END,
                 updated_at = ?
             WHERE return_id = ?",
            [
                $status,
                $status === 'refunded' && $existing['approved_refund_amount'] !== null ? (float) $existing['approved_refund_amount'] : $approved,
                $nextNote, $user->userId, $now,
                $status, $now,
                $status, $now,
                $status, $refundRef,
                $now, $returnId,
            ]
        );
        $label = WorkflowRules::RETURN_STATUS_LABELS[$status];
        $detail = WorkflowRules::RETURN_STATUS_DETAILS[$status];
        $this->notifier->toUser(
            (int) $existing['resident_id'],
            "Return Update: {$existing['reference_code']}",
            "{$label}: {$detail}" . ($status === 'refunded' ? " Reference: {$refundRef}" : ''),
            'Order'
        );
        return $this->savedResponse($returnId);
    }

    /** POST /api/returns/{id}/escalate — the customer asks Customer Service to review. */
    public function escalate(Request $request): Response
    {
        $user = $this->requireUser($request);
        $returnId = $this->returnId($request);
        $reason = Val::str($request->input('reason'));
        if ($reason === '') {
            $this->fail(400, 'Escalation reason is required.');
        }
        $check = MedexRules::validateCommentPrivacy($reason, 600);
        if (!$check->valid) {
            $this->fail(400, $check->error ?? 'Invalid escalation reason.');
        }
        $existing = $this->findReturn($returnId);
        if (!$user->isApprovedAdmin() && (int) $existing['resident_id'] !== $user->userId) {
            $this->fail(403, 'Not authorized to escalate this return.');
        }
        if (!WorkflowRules::canTransitionReturnRefundStatus((string) $existing['status'], 'escalated', $user->role)) {
            $this->fail(400, 'This return request cannot be escalated in its current state.');
        }
        $now = Database::now();
        $this->db->execute(
            "UPDATE return_refund_requests SET status = 'escalated', escalated_at = ?, escalation_reason = ?, updated_at = ? WHERE return_id = ?",
            [$now, $reason, $now, $returnId]
        );
        $this->notifier->toRoles(
            ['customer_service', 'admin'],
            "Escalated Return {$existing['reference_code']}",
            "Customer escalated return/refund dispute {$existing['reference_code']}: {$reason}",
            'Feedback'
        );
        return $this->savedResponse($returnId);
    }

    /** PATCH /api/returns/{id}/cs-resolve — Customer Service approves, dismisses, or records the refund. */
    public function csResolve(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('returns:resolve_dispute')) {
            $this->fail(403, 'Customer Service permission required to resolve disputes.');
        }
        $returnId = $this->returnId($request);
        $status = Val::strict($request->input('status'));
        $refundRef = mb_substr(Val::str($request->input('refundReference')), 0, 120);
        if ($status === 'refunded' && mb_strlen($refundRef) < 4) {
            $this->fail(400, 'Enter the refund reference before marking it refunded.');
        }
        $resolution = Val::raw($request->input('resolutionNote'));
        if ($resolution !== '') {
            $check = MedexRules::validateCommentPrivacy($resolution, 800);
            if (!$check->valid) {
                $this->fail(400, $check->error ?? 'Invalid resolution note.');
            }
        }
        $existing = $this->findReturn($returnId);
        if ($status === '' || !WorkflowRules::canTransitionReturnRefundStatus((string) $existing['status'], $status, $user->role)) {
            $this->fail(400, 'Invalid Customer Service resolution status.');
        }
        $amount = $this->approvedAmount($request, $existing, $status === 'cs_dismissed');
        $isRefund = $status === 'refunded';
        $now = Database::now();
        $resolutionClean = mb_substr(trim($resolution), 0, 800);
        $csNotes = $request->input('csNotes');

        $this->db->execute(
            "UPDATE return_refund_requests
             SET status = ?, approved_refund_amount = ?, cs_notes = COALESCE(?, cs_notes),
                 cs_resolution_note = CASE WHEN ? = '' THEN cs_resolution_note ELSE ? END,
                 cs_resolved_by = ?, cs_resolved_at = ?,
                 refunded_at = CASE WHEN ? THEN ? ELSE refunded_at END,
                 refund_reference = CASE WHEN ? THEN ? ELSE refund_reference END,
                 updated_at = ?
             WHERE return_id = ?",
            [
                $status,
                $isRefund && $existing['approved_refund_amount'] !== null ? (float) $existing['approved_refund_amount'] : $amount,
                Val::bool($csNotes) ? mb_substr((string) $csNotes, 0, 1000) : null,
                $resolutionClean, $resolutionClean,
                $user->userId, $now,
                $isRefund ? 1 : 0, $now,
                $isRefund ? 1 : 0, $refundRef,
                $now, $returnId,
            ]
        );
        $label = WorkflowRules::RETURN_STATUS_LABELS[$status];
        $detail = WorkflowRules::RETURN_STATUS_DETAILS[$status];
        $ref = $existing['reference_code'];
        $this->notifier->toUser((int) $existing['resident_id'], "CS Decision on {$ref}", trim("{$label}: {$detail} {$resolution}"), 'Feedback');
        $this->notifier->toUser(
            (int) $existing['merchant_id'],
            "CS Decision on {$ref}",
            $status === 'cs_resolved'
                ? "Customer Service approved the refund for {$ref}. Please send the refund and enter its reference."
                : "Customer Service updated {$ref}: {$label}.",
            'Feedback'
        );
        return $this->savedResponse($returnId);
    }

    // ------------------------------------------------------------------

    private function returnId(Request $request): int
    {
        $id = $request->intParam('id');
        if ($id <= 0) {
            $this->fail(400, 'Invalid return ID.');
        }
        return $id;
    }

    private function findReturn(int $returnId): array
    {
        $row = $this->db->selectOne('SELECT * FROM return_refund_requests WHERE return_id = ? LIMIT 1', [$returnId]);
        if ($row === null) {
            $this->fail(404, 'Return request not found.');
        }
        return $row;
    }

    /** Approved amount can never be more than the requested amount. */
    private function approvedAmount(Request $request, array $existing, bool $isRejection): float
    {
        $requested = (float) $existing['requested_refund_amount'];
        if ($request->has('approvedAmount') && $request->input('approvedAmount') !== null) {
            $n = Val::num($request->input('approvedAmount'));
            if (is_finite($n)) {
                return min($requested, max(0, $n));
            }
        }
        return $isRejection ? 0.0 : $requested;
    }

    private function savedResponse(int $returnId): Response
    {
        $saved = $this->db->selectOne('SELECT * FROM return_refund_requests WHERE return_id = ? LIMIT 1', [$returnId]);
        $this->realtime->sync('full');
        return $this->ok(['returnRequest' => $saved]);
    }
}
