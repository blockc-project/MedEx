<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Rules\WorkflowRules;
use MedEx\Support\Val;

/**
 * Module 8 (Customer Service): problem reports / complaints, their status, priority and escalation.
 * A report about a pharmacy goes to the pharmacy first; Customer Service takes over when escalated.
 */
final class ReportController extends Controller
{
    /** POST /api/reports */
    public function create(Request $request): Response
    {
        $user = $this->requireUser($request);
        $r = $request->body();
        $description = Val::str($r['description'] ?? '');
        if ($description === '') {
            $this->fail(400, 'Report description is required.');
        }
        $privacy = MedexRules::validateCommentPrivacy($description, 1000);
        if (!$privacy->valid) {
            $this->fail(400, $privacy->error ?? 'Invalid report description.');
        }

        $merchantId = Val::bool($r['merchant_id'] ?? null) ? Val::int($r['merchant_id']) : null;
        $orderId = Val::bool($r['order_id'] ?? null) ? Val::int($r['order_id']) : null;
        if ($orderId) {
            $ord = $this->db->selectOne('SELECT resident_id, merchant_id FROM orders WHERE order_id = ? LIMIT 1', [$orderId]);
            if ($ord === null) {
                $this->fail(404, 'Referenced order not found.');
            }
            if (!$user->isApprovedAdmin() && (int) $ord['resident_id'] !== $user->userId && (int) $ord['merchant_id'] !== $user->userId) {
                $this->fail(403, 'Not authorized to report this order.');
            }
            $merchantId = $merchantId ?: (int) $ord['merchant_id'];
        }
        $source = in_array($r['source'] ?? null, ['order', 'locator', 'app'], true) ? $r['source'] : 'app';
        $now = Database::now();
        $nowMs = (int) (microtime(true) * 1000);
        $history = is_array($r['status_history'] ?? null) && is_array($r['status_history'][0] ?? null) ? $r['status_history'][0] : [];

        $reportId = $this->db->transaction(function (Database $db) use ($r, $user, $source, $orderId, $merchantId, $description, $now, $nowMs, $history) {
            $id = $db->insert(
                "INSERT INTO problem_reports (reference_code, idempotency_key, user_id, source, order_id, merchant_id, product_id, search_id, category_code, category_label, description, is_anonymous, status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'open', ?, ?)",
                [
                    substr(Val::str($r['reference_code'] ?? '') ?: "RPT-{$nowMs}", 0, 40),
                    substr(Val::str($r['idempotency_key'] ?? '') ?: "rpt-{$user->userId}-{$nowMs}", 0, 100),
                    $user->userId,
                    $source,
                    $orderId,
                    $merchantId,
                    Val::bool($r['product_id'] ?? null) ? Val::int($r['product_id']) : null,
                    Val::bool($r['search_id'] ?? null) ? substr(Val::str($r['search_id']), 0, 80) : null,
                    substr(Val::str($r['category_code'] ?? '') ?: 'other', 0, 60),
                    mb_substr(Val::str($r['category_label'] ?? '') ?: 'Other', 0, 120),
                    $description,
                    Val::bool($r['is_anonymous'] ?? null) ? 1 : 0,
                    $now,
                    $now,
                ]
            );
            $db->execute(
                "INSERT INTO problem_report_status_history (report_id, status, changed_by_id, changed_by_name, changed_by_role, note, created_at) VALUES (?, 'open', ?, ?, ?, ?, ?)",
                [
                    $id,
                    $user->userId,
                    mb_substr(Val::str($history['changed_by_name'] ?? '') ?: $user->fullName(), 0, 120),
                    $user->role,
                    Val::bool($history['note'] ?? null) ? mb_substr((string) $history['note'], 0, 500) : null,
                    $now,
                ]
            );
            return $id;
        });

        if (($r['source'] ?? null) === 'app') {
            $this->notifier->toAdmins(
                'New App Feedback ' . substr(Val::str($r['reference_code'] ?? ''), 0, 40),
                mb_substr(Val::str($r['category_label'] ?? '') ?: 'Feedback', 0, 80) . ' submitted.',
                'Feedback'
            );
        }
        $this->realtime->sync('full');
        return $this->ok(['reportId' => $reportId], 201);
    }

    /** PATCH /api/reports/{id}/status — pharmacy acknowledges/resolves; Customer Service manages. */
    public function updateStatus(Request $request): Response
    {
        $user = $this->requireUser($request);
        $reportId = $this->reportId($request);
        $b = $request->body();
        $now = Database::toDateTime($b['updatedAt'] ?? null) ?? Database::now();
        $next = Val::str($b['status'] ?? '') ?: 'acknowledged';

        if (Val::bool($b['resolutionNote'] ?? null)) {
            $check = MedexRules::validateCommentPrivacy((string) $b['resolutionNote'], 800);
            if (!$check->valid) {
                $this->fail(400, $check->error ?? 'Invalid resolution note.');
            }
        }
        if (Val::bool($b['note'] ?? null)) {
            $check = MedexRules::validateCommentPrivacy((string) $b['note'], 500);
            if (!$check->valid) {
                $this->fail(400, $check->error ?? 'Invalid status note.');
            }
        }

        $existing = $this->db->selectOne('SELECT user_id, merchant_id, status, store_responded_at FROM problem_reports WHERE report_id = ? LIMIT 1', [$reportId]);
        if ($existing === null) {
            $this->fail(404, 'Report not found.');
        }
        $canManageCs = $user->can('complaints:manage_cs');
        $isStoreOwner = $existing['merchant_id'] !== null && (int) $existing['merchant_id'] === $user->userId && $user->isApproved();
        if (!($user->isApprovedAdmin() || $canManageCs || $isStoreOwner)) {
            $this->fail(403, 'Not authorized.');
        }
        $transition = WorkflowRules::validateReportStatusTransition((string) $existing['status'], $next, $user->role, [
            'canManageCustomerService' => $canManageCs,
            'isStoreOwner' => $isStoreOwner,
        ]);
        if (!$transition->valid) {
            $this->fail(400, $transition->error ?? 'Invalid status transition.');
        }

        $isStaff = $user->isApprovedAdmin() || $canManageCs;
        $adminNotes = $user->isApprovedAdmin() && $request->has('adminNotes') ? mb_substr((string) $b['adminNotes'], 0, 1000) : null;
        $csNotes = $isStaff && $request->has('csNotes') ? mb_substr((string) $b['csNotes'], 0, 1000) : null;
        $categoryTag = $isStaff && $request->has('categoryTag') ? mb_substr((string) $b['categoryTag'], 0, 80) : null;

        $this->db->transaction(function (Database $db) use ($b, $next, $adminNotes, $csNotes, $categoryTag, $isStoreOwner, $existing, $now, $reportId, $user) {
            $db->execute(
                'UPDATE problem_reports
                 SET status = ?, resolution_note = COALESCE(?, resolution_note), resolved_at = COALESCE(?, resolved_at),
                     admin_notes = COALESCE(?, admin_notes), cs_notes = COALESCE(?, cs_notes),
                     category_tag = COALESCE(?, category_tag), store_responded_at = COALESCE(?, store_responded_at), updated_at = ?
                 WHERE report_id = ?',
                [
                    $next,
                    Val::bool($b['resolutionNote'] ?? null) ? mb_substr(trim((string) $b['resolutionNote']), 0, 800) : null,
                    Database::toDateTime($b['resolvedAt'] ?? null),
                    $adminNotes,
                    $csNotes,
                    $categoryTag,
                    $isStoreOwner && empty($existing['store_responded_at']) ? $now : null,
                    $now,
                    $reportId,
                ]
            );
            $db->execute(
                'INSERT INTO problem_report_status_history (report_id, status, changed_by_id, changed_by_name, changed_by_role, note, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
                [$reportId, $next, $user->userId, $user->fullName(), $user->role, Val::bool($b['note'] ?? null) ? mb_substr(trim((string) $b['note']), 0, 500) : null, $now]
            );
        });
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** PATCH /api/reports/{id}/priority — Customer Service sets Urgent / High / Normal / Low. */
    public function setPriority(Request $request): Response
    {
        $user = $this->requireUser($request);
        $reportId = $this->reportId($request);
        if (!$user->isApprovedAdmin() && !$user->can('complaints:manage_cs')) {
            $this->fail(403, 'Only Customer Service can set ticket priority.');
        }
        $priority = Val::str($request->input('priority'));
        if (!in_array($priority, ['urgent', 'high', 'normal', 'low'], true)) {
            $this->fail(400, 'Priority must be urgent, high, normal, or low.');
        }
        $reason = Val::str($request->input('reason'));
        if ($reason !== '') {
            $check = MedexRules::validateCommentPrivacy($reason, 300);
            if (!$check->valid) {
                $this->fail(400, $check->error ?? 'Invalid priority reason.');
            }
        }
        if ($this->db->selectOne('SELECT report_id FROM problem_reports WHERE report_id = ? LIMIT 1', [$reportId]) === null) {
            $this->fail(404, 'Report not found.');
        }
        $now = Database::now();
        $this->db->execute(
            'UPDATE problem_reports SET priority = ?, priority_reason = ?, priority_set_by_name = ?, priority_set_at = ?, updated_at = ? WHERE report_id = ?',
            [$priority, $reason !== '' ? mb_substr($reason, 0, 300) : null, $user->fullName(), $now, $now, $reportId]
        );
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** POST /api/reports/{id}/escalate — the customer asks Customer Service to take over. */
    public function escalate(Request $request): Response
    {
        $user = $this->requireUser($request);
        $reportId = $this->reportId($request);
        $reason = Val::str($request->input('reason'));
        if ($reason === '') {
            $this->fail(400, 'Please explain why you are escalating this report to Customer Service.');
        }
        $check = MedexRules::validateCommentPrivacy($reason, 600);
        if (!$check->valid) {
            $this->fail(400, $check->error ?? 'Invalid escalation reason.');
        }
        $existing = $this->db->selectOne('SELECT user_id, status, reference_code FROM problem_reports WHERE report_id = ? LIMIT 1', [$reportId]);
        if ($existing === null) {
            $this->fail(404, 'Report not found.');
        }
        $can = WorkflowRules::canEscalateProblemReportToCs((int) $existing['user_id'], (string) $existing['status'], $user->userId, $user->role);
        if (!$can->valid) {
            $this->fail(403, $can->error);
        }
        $now = Database::now();
        $this->db->transaction(function (Database $db) use ($now, $user, $reason, $reportId, $existing) {
            $db->execute(
                "UPDATE problem_reports SET status = 'escalated', escalated_at = ?, escalated_by_id = ?, escalated_reason = ?, updated_at = ? WHERE report_id = ?",
                [$now, $user->userId, $reason, $now, $reportId]
            );
            $db->execute(
                "INSERT INTO problem_report_status_history (report_id, status, changed_by_id, changed_by_name, changed_by_role, note, created_at) VALUES (?, 'escalated', ?, ?, ?, ?, ?)",
                [$reportId, $user->userId, $user->fullName(), $user->role, "Escalated to Customer Service: {$reason}", $now]
            );
            $this->notifier->toRoles(
                ['customer_service', 'admin'],
                "Escalated Complaint {$existing['reference_code']}",
                "Customer escalated ticket {$existing['reference_code']} to Customer Service: {$reason}",
                'Feedback'
            );
        });
        $this->realtime->sync('full');
        return $this->ok();
    }

    private function reportId(Request $request): int
    {
        $id = $request->intParam('id');
        if ($id <= 0) {
            $this->fail(400, 'Invalid report ID.');
        }
        return $id;
    }
}
