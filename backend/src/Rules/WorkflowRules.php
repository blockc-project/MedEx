<?php

declare(strict_types=1);

namespace MedEx\Rules;

/**
 * State machines: which role may move an order, problem report or return/refund
 * from one status to the next. The server is the final authority; the React app
 * uses the same rules only to show or hide buttons.
 */
final class WorkflowRules
{
    /**
     * @param array{prescriptionStatus?:?string,isAssignedRider?:bool,canManageDispatch?:bool} $options
     */
    public static function canTransitionOrderStatus(string $current, string $next, string $actorRole, array $options = []): ValidationResult
    {
        if (!in_array($next, MedexRules::ORDER_STATUS_VALUES, true)) {
            return ValidationResult::fail('Invalid target order status.');
        }
        if ($current === 'delivered' || $current === 'cancelled') {
            return ValidationResult::fail("Cannot transition order from terminal status \"{$current}\".");
        }
        if ($current === $next) {
            return ValidationResult::ok();
        }

        $isAdminOrDispatch = $actorRole === 'admin' || !empty($options['canManageDispatch']);

        if ($actorRole === 'resident') {
            if ($next !== 'cancelled') {
                return ValidationResult::fail('Residents cannot manually advance order fulfillment statuses.');
            }
            if (!in_array($current, ['placed', 'pending', 'awaiting_prescription_review'], true)) {
                return ValidationResult::fail('Order can no longer be cancelled after preparation starts.');
            }
            return ValidationResult::ok();
        }

        if ($actorRole === 'merchant') {
            $rx = $options['prescriptionStatus'] ?? null;
            if ($rx && $rx !== 'approved' && ($next === 'preparing' || $next === 'ready_for_pickup')) {
                return ValidationResult::fail('Prescription must be approved before preparing this order.');
            }
            $allowed = [
                'awaiting_prescription_review' => ['pending', 'placed', 'cancelled'],
                'pending' => ['placed', 'preparing', 'cancelled'],
                'placed' => ['preparing', 'cancelled'],
                'preparing' => ['ready_for_pickup', 'cancelled'],
                'ready_for_pickup' => ['out_for_delivery'],
            ][$current] ?? [];
            if (!in_array($next, $allowed, true)) {
                return ValidationResult::fail("Merchant cannot move order from \"{$current}\" to \"{$next}\".");
            }
            return ValidationResult::ok();
        }

        if ($actorRole === 'rider') {
            if (empty($options['isAssignedRider'])) {
                return ValidationResult::fail('Only the assigned rider can update delivery fulfillment status.');
            }
            $allowed = [
                'ready_for_pickup' => ['out_for_delivery'],
                'out_for_delivery' => ['delivered'],
            ][$current] ?? [];
            if (!in_array($next, $allowed, true)) {
                return ValidationResult::fail("Rider cannot move order from \"{$current}\" to \"{$next}\".");
            }
            return ValidationResult::ok();
        }

        if ($isAdminOrDispatch) {
            return ValidationResult::ok();
        }
        return ValidationResult::fail('Insufficient role permissions to update order status.');
    }

    /** @param array{canManageCustomerService?:bool,isStoreOwner?:bool} $options */
    public static function validateReportStatusTransition(string $current, string $next, string $actorRole, array $options = []): ValidationResult
    {
        if (!in_array($next, MedexRules::REPORT_STATUS_VALUES, true)) {
            return ValidationResult::fail('Invalid problem report status.');
        }
        $isStaff = $actorRole === 'admin' || $actorRole === 'customer_service' || !empty($options['canManageCustomerService']);
        if ($isStaff) {
            return ValidationResult::ok();
        }
        if (!empty($options['isStoreOwner'])) {
            if ($current === 'escalated') {
                return ValidationResult::fail('Escalated disputes require Customer Service or Admin resolution.');
            }
            if ($next !== 'acknowledged' && $next !== 'resolved') {
                return ValidationResult::fail('Pharmacies can only acknowledge or resolve open store reports.');
            }
            return ValidationResult::ok();
        }
        return ValidationResult::fail('Insufficient permission to update problem report status.');
    }

    /**
     * Return / refund flow:
     *   requested -> store_approved (customer returns item) -> item_received (refund in process) -> refunded
     *   Missing items: requested -> item_received directly.
     *   Customer may escalate; Customer Service / Admin resolve (cs_resolved -> refunded) or dismiss.
     */
    public static function canTransitionReturnRefundStatus(string $current, string $next, string $actorRole): bool
    {
        if ($current === $next || $current === 'refunded' || $current === 'cs_dismissed') {
            return false;
        }
        if ($current === 'cs_resolved') {
            return $next === 'refunded' && in_array($actorRole, ['merchant', 'customer_service', 'admin'], true);
        }
        if ($actorRole === 'merchant') {
            return match ($current) {
                'requested' => in_array($next, ['store_approved', 'store_rejected', 'item_received'], true),
                'store_approved' => $next === 'item_received',
                'item_received' => $next === 'refunded',
                default => false,
            };
        }
        if ($actorRole === 'resident') {
            return $next === 'escalated'
                && in_array($current, ['requested', 'store_rejected', 'store_approved', 'item_received'], true);
        }
        if ($actorRole === 'customer_service' || $actorRole === 'admin') {
            if (in_array($current, ['escalated', 'requested', 'store_rejected', 'store_approved'], true)) {
                return $next === 'cs_resolved' || $next === 'cs_dismissed';
            }
            if ($current === 'item_received') {
                return $next === 'refunded' || $next === 'cs_dismissed';
            }
        }
        return false;
    }

    /** Only the reporting customer (or Admin) can escalate an open report to Customer Service. */
    public static function canEscalateProblemReportToCs(int $reportUserId, string $reportStatus, int $actorUserId, string $actorRole): ValidationResult
    {
        if ($actorRole !== 'resident' && $actorRole !== 'admin') {
            return ValidationResult::fail('Only the reporting customer or Admin can escalate a complaint.');
        }
        if ($actorRole === 'resident' && $reportUserId !== $actorUserId) {
            return ValidationResult::fail('You can only escalate your own problem report.');
        }
        if ($reportStatus === 'resolved' || $reportStatus === 'dismissed') {
            return ValidationResult::fail('Closed reports cannot be escalated.');
        }
        if ($reportStatus === 'escalated') {
            return ValidationResult::fail('This complaint is already escalated to Customer Service.');
        }
        return ValidationResult::ok();
    }

    /** Plain-language labels for return/refund statuses (used in notifications). */
    public const RETURN_STATUS_LABELS = [
        'requested' => 'Pending review',
        'store_approved' => 'Approved – return the item',
        'item_received' => 'Refund in process',
        'cs_resolved' => 'Approved by Customer Service – refund in process',
        'refunded' => 'Refunded',
        'store_rejected' => 'Rejected by pharmacy',
        'escalated' => 'Under Customer Service review',
        'cs_dismissed' => 'Closed – no refund',
    ];

    public const RETURN_STATUS_DETAILS = [
        'requested' => 'Waiting for the pharmacy to review your request and photos.',
        'store_approved' => 'Hand the item to the MedEx rider or bring it to the pharmacy. Your refund starts once they receive it.',
        'item_received' => 'The pharmacy confirmed your return. The refund is being sent (usually 1–3 business days).',
        'cs_resolved' => 'Customer Service approved your refund. It is being sent (usually 1–3 business days).',
        'refunded' => 'Your refund has been sent.',
        'store_rejected' => 'The pharmacy did not approve this request. You can ask Customer Service to review it.',
        'escalated' => 'Customer Service is reviewing your request.',
        'cs_dismissed' => 'Customer Service reviewed your request and closed it without a refund.',
    ];
}
