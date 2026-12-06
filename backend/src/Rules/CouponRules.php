<?php

declare(strict_types=1);

namespace MedEx\Rules;

use MedEx\Support\Val;

/**
 * Coupon validation / discount calculation and return-request helpers.
 *
 * A "coupon" array uses the same keys as the `coupons` table, with the JSON
 * id lists already decoded to int arrays (see CouponRules::fromRow()).
 */
final class CouponRules
{
    public const MAX_RETURN_PHOTOS = 3;
    public const MIN_RETURN_PHOTOS = 1;

    public static function normalizeCode(string $raw): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', trim($raw)));
    }

    /** Convert a `coupons` row into the typed array the rules expect. */
    public static function fromRow(array $row): array
    {
        $nowIso = Val::isoNow();
        return [
            'coupon_id' => (int) ($row['coupon_id'] ?? 0),
            'code' => (string) ($row['code'] ?? ''),
            'title' => (string) ($row['title'] ?? ''),
            'description' => (string) ($row['description'] ?? ''),
            'discount_type' => ($row['discount_type'] ?? '') === 'percentage' ? 'percentage' : 'fixed',
            'discount_value' => (float) ($row['discount_value'] ?? 0),
            'max_discount_amount' => isset($row['max_discount_amount']) ? (float) $row['max_discount_amount'] : null,
            'min_purchase_amount' => (float) ($row['min_purchase_amount'] ?? 0),
            'usage_limit_total' => isset($row['usage_limit_total']) ? (int) $row['usage_limit_total'] : null,
            'usage_limit_per_user' => max(1, (int) ($row['usage_limit_per_user'] ?? 1)),
            'times_used' => (int) ($row['times_used'] ?? 0),
            'starts_at' => (string) ($row['starts_at'] ?? $nowIso),
            'expires_at' => (string) ($row['expires_at'] ?? $nowIso),
            'is_active' => Val::bool($row['is_active'] ?? 0),
            'target_segment' => (string) ($row['target_segment'] ?? 'all') ?: 'all',
            'applicable_merchant_ids' => Val::numberList($row['applicable_merchant_ids'] ?? null),
            'applicable_product_ids' => Val::numberList($row['applicable_product_ids'] ?? null),
            'eligible_resident_ids' => Val::numberList($row['eligible_resident_ids'] ?? null),
            'created_by_id' => (int) ($row['created_by_id'] ?? 1),
            'created_at' => (string) ($row['created_at'] ?? $nowIso),
            'updated_at' => (string) ($row['updated_at'] ?? $nowIso),
        ];
    }

    /**
     * @param array<int,array{product_id:int,quantity:int,unit_price:float}> $cartItems
     * @param array{status:string}|null $customerClaim
     * @return array{valid:bool,discountAmount:float,finalDiscountedSubtotal:float,reason:?string}
     */
    public static function validateAndCalculateDiscount(
        array $coupon,
        int $residentId,
        int $merchantId,
        array $cartItems,
        float $subtotal,
        ?array $customerClaim,
        int $previousOrdersCount,
        int $couponUsageCount,
        ?int $nowTs = null
    ): array {
        $now = $nowTs ?? time();
        $safeSubtotal = max(0.0, round($subtotal, 2));
        $fail = fn (string $reason) => [
            'valid' => false,
            'discountAmount' => 0.0,
            'finalDiscountedSubtotal' => $safeSubtotal,
            'reason' => $reason,
        ];

        if (!$coupon['is_active']) {
            return $fail('This coupon is currently inactive.');
        }
        $starts = self::ts($coupon['starts_at']);
        if ($starts !== null && $now < $starts) {
            return $fail('This promotion has not started yet.');
        }
        $expires = self::ts($coupon['expires_at']);
        if ($expires !== null && $now > $expires) {
            return $fail('This coupon has expired.');
        }
        if ($coupon['usage_limit_total'] !== null && $coupon['times_used'] >= $coupon['usage_limit_total']) {
            return $fail('This coupon has reached its maximum total redemptions.');
        }
        if ($couponUsageCount >= max(1, $coupon['usage_limit_per_user'])) {
            return $fail("You have already reached the per-customer limit ({$coupon['usage_limit_per_user']}) for this coupon.");
        }
        if ($customerClaim !== null && ($customerClaim['status'] ?? '') === 'expired') {
            return $fail('Your claimed voucher has expired.');
        }
        if ($coupon['target_segment'] === 'new_customer' && $previousOrdersCount > 0) {
            return $fail('This promo is exclusive to first-time MedEx customers.');
        }
        if ($coupon['target_segment'] === 'repeat_customer' && $previousOrdersCount === 0) {
            return $fail('This promo requires at least one previous completed order.');
        }
        if ($coupon['target_segment'] === 'selected_customers'
            && count($coupon['eligible_resident_ids']) > 0
            && !in_array($residentId, $coupon['eligible_resident_ids'], false)) {
            return $fail('Your account is not eligible for this targeted promo.');
        }
        if (count($coupon['applicable_merchant_ids']) > 0 && !in_array($merchantId, $coupon['applicable_merchant_ids'], false)) {
            return $fail('This coupon is not valid for the selected pharmacy store.');
        }

        $eligible = count($coupon['applicable_product_ids']) > 0
            ? array_values(array_filter($cartItems, fn ($i) => in_array($i['product_id'], $coupon['applicable_product_ids'], false)))
            : $cartItems;
        if ($eligible === []) {
            return $fail('None of the items in your cart qualify for this coupon.');
        }
        $eligibleSubtotal = round(array_sum(array_map(fn ($i) => $i['unit_price'] * $i['quantity'], $eligible)), 2);

        if ($safeSubtotal < $coupon['min_purchase_amount']) {
            return $fail('Minimum spend of ₱' . number_format($coupon['min_purchase_amount'], 2, '.', '') . ' is required.');
        }

        if ($coupon['discount_type'] === 'percentage') {
            $raw = ($eligibleSubtotal * $coupon['discount_value']) / 100;
            if ($coupon['max_discount_amount'] !== null && $coupon['max_discount_amount'] > 0) {
                $raw = min($raw, $coupon['max_discount_amount']);
            }
        } else {
            $raw = $coupon['discount_value'];
        }
        $discount = round(max(0, min($raw, $eligibleSubtotal, $safeSubtotal)), 2);
        return [
            'valid' => true,
            'discountAmount' => $discount,
            'finalDiscountedSubtotal' => round(max(0, $safeSubtotal - $discount), 2),
            'reason' => null,
        ];
    }

    /** @param array<int,array{coupon_id:int,resident_id:int,status:string}> $existingClaims */
    public static function canCustomerClaim(array $coupon, int $residentId, array $existingClaims, int $previousOrdersCount, ?int $nowTs = null): ValidationResult
    {
        $now = $nowTs ?? time();
        if (!$coupon['is_active']) {
            return ValidationResult::fail('This coupon is no longer active.');
        }
        $expires = self::ts($coupon['expires_at']);
        if ($expires !== null && $now > $expires) {
            return ValidationResult::fail('This coupon has already expired.');
        }
        if ($coupon['usage_limit_total'] !== null && $coupon['times_used'] >= $coupon['usage_limit_total']) {
            return ValidationResult::fail('All redemptions for this coupon have been claimed.');
        }
        if ($coupon['target_segment'] === 'selected_customers'
            && count($coupon['eligible_resident_ids']) > 0
            && !in_array($residentId, $coupon['eligible_resident_ids'], false)) {
            return ValidationResult::fail('This coupon is restricted to selected customer accounts.');
        }
        if ($coupon['target_segment'] === 'new_customer' && $previousOrdersCount > 0) {
            return ValidationResult::fail('Only new customers can claim this welcome promo.');
        }
        if ($coupon['target_segment'] === 'repeat_customer' && $previousOrdersCount === 0) {
            return ValidationResult::fail('Complete an order first to unlock this repeat-customer promo.');
        }
        $mine = array_filter($existingClaims, fn ($c) => (int) $c['coupon_id'] === $coupon['coupon_id'] && (int) $c['resident_id'] === $residentId);
        foreach ($mine as $c) {
            if ($c['status'] === 'claimed') {
                return ValidationResult::fail('You have already claimed this coupon.');
            }
        }
        $used = count(array_filter($mine, fn ($c) => $c['status'] === 'used'));
        if ($used >= max(1, $coupon['usage_limit_per_user'])) {
            return ValidationResult::fail('You have reached the maximum claim/usage limit for this coupon.');
        }
        return ValidationResult::ok();
    }

    /** RET-YYMMDD-XXXXX (no look-alike characters). */
    public static function buildReturnRefCode(?int $nowTs = null): string
    {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $suffix = '';
        for ($i = 0; $i < 5; $i++) {
            $suffix .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return 'RET-' . gmdate('ymd', $nowTs ?? time()) . '-' . $suffix;
    }

    /**
     * Build return lines and the exact refund amount from the order's own items
     * (unit price paid x quantity returned).
     *
     * @param array<int,array{order_item_id:int,product_id:int,product_name:string,unit_price:float,quantity:int}> $orderItems
     * @param array<int,mixed> $selections [{order_item_id, quantity}]
     * @return array{ok:true,items:array,amount:float}|array{ok:false,error:string}
     */
    public static function buildReturnItems(array $orderItems, array $selections): array
    {
        $items = [];
        foreach ($selections as $sel) {
            if (!is_array($sel)) {
                continue;
            }
            $qtyNum = Val::num($sel['quantity'] ?? null);
            $qty = is_finite($qtyNum) ? (int) floor($qtyNum) : 0;
            if ($qty < 1) {
                continue;
            }
            $wanted = Val::num($sel['order_item_id'] ?? null);
            $line = null;
            foreach ($orderItems as $oi) {
                if ((float) $oi['order_item_id'] === $wanted) {
                    $line = $oi;
                    break;
                }
            }
            if ($line === null) {
                return ['ok' => false, 'error' => 'One of the selected items is not part of this order.'];
            }
            if ($qty > (int) $line['quantity']) {
                return ['ok' => false, 'error' => "You can return at most {$line['quantity']} of {$line['product_name']}."];
            }
            $items[] = [
                'order_item_id' => (int) $line['order_item_id'],
                'product_id' => (int) $line['product_id'],
                'product_name' => (string) $line['product_name'],
                'unit_price' => (float) $line['unit_price'],
                'quantity' => $qty,
            ];
        }
        if ($items === []) {
            return ['ok' => false, 'error' => 'Select at least one item to return.'];
        }
        $amount = round(array_sum(array_map(fn ($i) => $i['unit_price'] * $i['quantity'], $items)) * 100) / 100;
        return ['ok' => true, 'items' => $items, 'amount' => $amount];
    }

    /** 1–3 JPG/PNG/WEBP data-URL photos, each under ~3 MB. */
    public static function validateReturnPhotos(mixed $photos): array
    {
        $list = is_array($photos) ? array_values(array_filter($photos, 'is_string')) : [];
        if (count($list) < self::MIN_RETURN_PHOTOS) {
            return ['ok' => false, 'error' => 'Please add at least 1 photo of the item or problem.'];
        }
        if (count($list) > self::MAX_RETURN_PHOTOS) {
            return ['ok' => false, 'error' => 'You can add up to ' . self::MAX_RETURN_PHOTOS . ' photos only.'];
        }
        foreach ($list as $p) {
            if (!preg_match('#^data:image/(jpeg|jpg|png|webp);base64,[A-Za-z0-9+/=]+$#', $p)) {
                return ['ok' => false, 'error' => 'Photos must be JPG, PNG or WEBP images.'];
            }
            if (strlen($p) > 4_000_000) {
                return ['ok' => false, 'error' => 'One of the photos is too large.'];
            }
        }
        return ['ok' => true, 'photos' => $list];
    }

    private static function ts(string $value): ?int
    {
        if ($value === '') {
            return null;
        }
        $hasZone = (bool) preg_match('/[zZ]|[+-]\d{2}:?\d{2}$/', $value);
        $t = strtotime($hasZone ? $value : $value . ' UTC');
        return $t === false ? null : $t;
    }
}
