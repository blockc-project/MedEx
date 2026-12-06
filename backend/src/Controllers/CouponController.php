<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\CouponRules;
use MedEx\Support\Val;

/**
 * Module 7 (Coupons Handler): create/edit/delete promo coupons; customers claim and check them.
 * The discount is always recalculated on the server with real product prices.
 */
final class CouponController extends Controller
{
    /** POST /api/coupons */
    public function create(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('coupons:create')) {
            $this->fail(403, 'Coupon Handler permission required.');
        }
        $b = $request->body();
        $f = $this->validatedFields($b);
        $now = Database::now();
        $starts = Database::toDateTime($b['starts_at'] ?? null) ?? $now;
        $expires = Database::toDateTime($b['expires_at'] ?? null) ?? gmdate('Y-m-d H:i:s', time() + 30 * 86400);
        if ($starts > $expires) {
            $this->fail(400, 'Coupon start date cannot be after expiration date.');
        }
        try {
            $id = $this->db->insert(
                'INSERT INTO coupons (code, title, description, discount_type, discount_value, max_discount_amount, min_purchase_amount, usage_limit_total, usage_limit_per_user, times_used, starts_at, expires_at, is_active, target_segment, applicable_merchant_ids, applicable_product_ids, eligible_resident_ids, created_by_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$f['code'], mb_substr(Val::str($b['title'] ?? '') ?: $f['code'], 0, 140), $f['description'], $f['discount_type'], $f['discount_value'],
                    $f['max_discount_amount'], $f['min_purchase_amount'], $f['usage_limit_total'], $f['usage_limit_per_user'],
                    $starts, $expires, $f['is_active'], $f['target_segment'], $f['merchants'], $f['products'], $f['residents'], $user->userId, $now, $now]
            );
        } catch (\PDOException $e) {
            if (self::isDuplicateKey($e)) {
                $this->fail(409, "Coupon code {$f['code']} already exists.");
            }
            throw $e;
        }
        $saved = $this->db->selectOne('SELECT * FROM coupons WHERE coupon_id = ? LIMIT 1', [$id]);
        $this->realtime->sync('full');
        return $this->ok(['coupon' => $saved], 201);
    }

    /** PUT /api/coupons/{id} */
    public function update(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('coupons:update')) {
            $this->fail(403, 'Coupon Handler permission required.');
        }
        $couponId = $this->couponId($request);
        $b = $request->body();
        $f = $this->validatedFields($b);
        $starts = Database::toDateTime($b['starts_at'] ?? null);
        $expires = Database::toDateTime($b['expires_at'] ?? null);
        if ($starts !== null && $expires !== null && $starts > $expires) {
            $this->fail(400, 'Coupon start date cannot be after expiration date.');
        }
        if ($this->db->selectOne('SELECT coupon_id FROM coupons WHERE coupon_id = ? LIMIT 1', [$couponId]) === null) {
            $this->fail(404, 'Coupon not found.');
        }
        try {
            $this->db->execute(
                'UPDATE coupons SET code = ?, title = ?, description = ?, discount_type = ?, discount_value = ?,
                        max_discount_amount = ?, min_purchase_amount = ?, usage_limit_total = ?, usage_limit_per_user = ?,
                        starts_at = COALESCE(?, starts_at), expires_at = COALESCE(?, expires_at),
                        is_active = ?, target_segment = ?, applicable_merchant_ids = ?, applicable_product_ids = ?,
                        eligible_resident_ids = ?, updated_at = ?
                 WHERE coupon_id = ?',
                [$f['code'], mb_substr(Val::str($b['title'] ?? ''), 0, 140), $f['description'], $f['discount_type'], $f['discount_value'],
                    $f['max_discount_amount'], $f['min_purchase_amount'], $f['usage_limit_total'], $f['usage_limit_per_user'],
                    $starts, $expires, $f['is_active'], $f['target_segment'], $f['merchants'], $f['products'], $f['residents'], Database::now(), $couponId]
            );
        } catch (\PDOException $e) {
            if (self::isDuplicateKey($e)) {
                $this->fail(409, "Coupon code {$f['code']} already exists.");
            }
            throw $e;
        }
        $saved = $this->db->selectOne('SELECT * FROM coupons WHERE coupon_id = ? LIMIT 1', [$couponId]);
        $this->realtime->sync('full');
        return $this->ok(['coupon' => $saved]);
    }

    /** DELETE /api/coupons/{id} */
    public function delete(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('coupons:delete')) {
            $this->fail(403, 'Coupon Handler permission required.');
        }
        $couponId = $this->couponId($request);
        if ($this->db->execute('DELETE FROM coupons WHERE coupon_id = ?', [$couponId]) === 0) {
            $this->fail(404, 'Coupon not found.');
        }
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** POST /api/coupons/claim  body: {couponId} — save a coupon to the customer's wallet. */
    public function claim(Request $request): Response
    {
        $user = $this->requireUser($request);
        if (!$user->can('coupons:claim')) {
            $this->fail(403, 'Only Customer accounts can claim promo coupons.');
        }
        $couponId = Val::int($request->input('couponId'));
        $row = $this->db->selectOne('SELECT * FROM coupons WHERE coupon_id = ? LIMIT 1', [$couponId]);
        if ($row === null) {
            $this->fail(404, 'Coupon not found.');
        }
        $coupon = CouponRules::fromRow($row);
        $claims = $this->db->select('SELECT coupon_id, resident_id, status FROM customer_coupons WHERE resident_id = ?', [$user->userId]);
        $previous = (int) $this->db->scalar("SELECT COUNT(*) FROM orders WHERE resident_id = ? AND status <> 'cancelled'", [$user->userId]);
        $check = CouponRules::canCustomerClaim($coupon, $user->userId, $claims, $previous);
        if (!$check->valid) {
            $this->fail(400, $check->error);
        }
        $this->db->execute(
            "INSERT INTO customer_coupons (coupon_id, resident_id, status, claimed_at) VALUES (?, ?, 'claimed', ?) ON DUPLICATE KEY UPDATE claimed_at = VALUES(claimed_at)",
            [$couponId, $user->userId, Database::now()]
        );
        $saved = $this->db->selectOne('SELECT * FROM customer_coupons WHERE coupon_id = ? AND resident_id = ? LIMIT 1', [$couponId, $user->userId]);
        $this->realtime->sync('full');
        return $this->ok(['claim' => $saved], 201);
    }

    /** POST /api/coupons/validate  body: {code, merchant_id, items:[{product_id, quantity}]} — preview the discount at checkout. */
    public function validate(Request $request): Response
    {
        $user = $this->requireUser($request);
        $code = CouponRules::normalizeCode(Val::raw($request->input('code')));
        if ($code === '') {
            $this->fail(400, 'Enter a promo code.');
        }
        $row = $this->db->selectOne('SELECT * FROM coupons WHERE UPPER(code) = ? LIMIT 1', [$code]);
        if ($row === null) {
            $this->logFailure(null, $code, $user->userId, 'Coupon code not found');
            $this->fail(404, 'Invalid or unknown coupon code.');
        }
        $coupon = CouponRules::fromRow($row);

        $rawItems = $request->input('items');
        $rawItems = is_array($rawItems) ? array_values(array_filter($rawItems, 'is_array')) : [];
        $pids = array_values(array_filter(array_map(fn ($i) => Val::num($i['product_id'] ?? null), $rawItems), 'is_finite'));
        $prices = [];
        if ($pids !== []) {
            foreach ($this->db->select('SELECT product_id, regular_price FROM products WHERE product_id IN (' . Database::inPlaceholders($pids) . ')', $pids) as $p) {
                $prices[(int) $p['product_id']] = (float) $p['regular_price'];
            }
        }
        $cart = array_map(fn ($i) => [
            'product_id' => Val::int($i['product_id'] ?? null),
            'quantity' => Val::int($i['quantity'] ?? null),
            'unit_price' => $prices[Val::int($i['product_id'] ?? null)] ?? 0.0, // price from the database, not the browser
        ], $rawItems);
        $subtotal = round(array_sum(array_map(fn ($i) => $i['unit_price'] * $i['quantity'], $cart)), 2);

        $check = CouponRules::validateAndCalculateDiscount(
            $coupon,
            $user->userId,
            Val::int($request->input('merchant_id')),
            $cart,
            $subtotal,
            $this->db->selectOne('SELECT * FROM customer_coupons WHERE coupon_id = ? AND resident_id = ? LIMIT 1', [$coupon['coupon_id'], $user->userId]),
            (int) $this->db->scalar("SELECT COUNT(*) FROM orders WHERE resident_id = ? AND status <> 'cancelled'", [$user->userId]),
            (int) $this->db->scalar("SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ? AND resident_id = ? AND status = 'redeemed'", [$coupon['coupon_id'], $user->userId])
        );
        if (!$check['valid']) {
            $this->logFailure($coupon['coupon_id'], $coupon['code'], $user->userId, $check['reason'] ?? 'Ineligible');
            $this->fail(400, (string) $check['reason']);
        }
        return $this->ok([
            'coupon' => $coupon,
            'discountAmount' => $check['discountAmount'],
            'finalDiscountedSubtotal' => $check['finalDiscountedSubtotal'],
        ]);
    }

    // ------------------------------------------------------------------

    private function couponId(Request $request): int
    {
        $id = $request->intParam('id');
        if ($id <= 0) {
            $this->fail(400, 'Invalid coupon ID.');
        }
        return $id;
    }

    /** @return array<string,mixed> */
    private function validatedFields(array $b): array
    {
        $code = CouponRules::normalizeCode(Val::raw($b['code'] ?? ''));
        if ($code === '' || strlen($code) < 3 || strlen($code) > 40) {
            $this->fail(400, 'Coupon code must be 3–40 characters.');
        }
        $type = ($b['discount_type'] ?? null) === 'percentage' ? 'percentage' : 'fixed';
        $value = Val::numOrNan($b, 'discount_value');
        if (!is_finite($value) || $value <= 0) {
            $this->fail(400, 'Discount value must be greater than zero.');
        }
        if ($type === 'percentage' && $value > 100) {
            $this->fail(400, 'Percentage coupon discount cannot exceed 100%.');
        }
        $segment = Val::str($b['target_segment'] ?? '') ?: 'all';
        if (!in_array($segment, ['all', 'new_customer', 'repeat_customer', 'selected_customers'], true)) {
            $this->fail(400, 'Invalid coupon target segment.');
        }
        $ids = fn (string $key) => json_encode(array_map('intval', Val::numberList(is_array($b[$key] ?? null) ? $b[$key] : [])));
        return [
            'code' => $code,
            'description' => mb_substr(Val::str($b['description'] ?? ''), 0, 400),
            'discount_type' => $type,
            'discount_value' => $value,
            'max_discount_amount' => Val::bool($b['max_discount_amount'] ?? null) ? Val::num($b['max_discount_amount']) : null,
            'min_purchase_amount' => max(0, is_finite($m = Val::num($b['min_purchase_amount'] ?? null)) ? $m : 0),
            'usage_limit_total' => Val::bool($b['usage_limit_total'] ?? null) ? Val::int($b['usage_limit_total']) : null,
            'usage_limit_per_user' => max(1, Val::int($b['usage_limit_per_user'] ?? null) ?: 1),
            'is_active' => ($b['is_active'] ?? null) === false ? 0 : 1,
            'target_segment' => $segment,
            'merchants' => $ids('applicable_merchant_ids'),
            'products' => $ids('applicable_product_ids'),
            'residents' => $ids('eligible_resident_ids'),
        ];
    }

    private function logFailure(?int $couponId, string $code, int $residentId, string $reason): void
    {
        $this->db->execute(
            "INSERT INTO coupon_redemptions (coupon_id, coupon_code, resident_id, order_id, discount_amount, status, failure_reason, created_at) VALUES (?, ?, ?, NULL, 0, 'failed', ?, ?)",
            [$couponId, $code, $residentId, $reason, Database::now()]
        );
        $this->realtime->sync('full');
    }
}
