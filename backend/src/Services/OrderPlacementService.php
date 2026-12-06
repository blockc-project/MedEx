<?php

declare(strict_types=1);

namespace MedEx\Services;

use MedEx\Auth\AuthUser;
use MedEx\Core\Database;
use MedEx\Exceptions\CouponRejectedException;
use MedEx\Exceptions\HttpException;
use MedEx\Rules\CouponRules;
use MedEx\Support\Val;

/**
 * Places a customer order as ONE database transaction (all or nothing):
 *
 *  1. Check the pharmacy is approved and open, the address and emergency alert belong to the customer.
 *  2. Lock each product row (SELECT ... FOR UPDATE, in product_id order to avoid deadlocks),
 *     check listing, purchase limit and stock, then deduct stock.
 *  3. Prices come from the database, never from the browser. Delivery fee is fixed at ₱45.
 *  4. Validate the coupon on the server and compute the discount.
 *  5. Insert the order, items, inventory movements, coupon usage, status history,
 *     payment row, prescription and notifications.
 *
 * If any step fails, the transaction rolls back and no stock is lost.
 */
final class OrderPlacementService
{
    public const DELIVERY_FEE = 45.0;

    public function __construct(
        private readonly Database $db,
        private readonly InventoryLedger $ledger,
        private readonly Notifier $notifier
    ) {
    }

    /**
     * @param array<int,int> $qtyByProductId product_id => total quantity (already validated)
     * @param array<string,mixed> $order     request body
     * @param array{preview:string,storage:?string}|null $rx saved prescription file
     * @return array{orderRow:array,items:array,history:array,payment:?array,prescription:?array,updatedProducts:array}
     */
    public function place(AuthUser $user, array $qtyByProductId, array $order, ?array $rx): array
    {
        ksort($qtyByProductId);
        $payment = is_array($order['payment'] ?? null) ? $order['payment'] : [];
        $rxInput = is_array($order['prescription'] ?? null) ? $order['prescription'] : null;
        $isGcash = ($payment['method'] ?? null) === 'GCash';
        $now = Database::now();

        return $this->db->transaction(function (Database $db) use ($user, $qtyByProductId, $order, $payment, $rxInput, $rx, $isGcash, $now) {
            $merchantId = Val::int($order['merchant_id'] ?? null);
            $merchant = $db->selectOne(
                "SELECT mp.merchant_id, mp.shop_name, mp.is_temporarily_closed
                 FROM merchant_profiles mp JOIN users u ON u.user_id = mp.user_id
                 WHERE mp.merchant_id = ? AND u.role = 'merchant' AND u.status = 'approved' LIMIT 1",
                [$merchantId]
            );
            if ($merchant === null) {
                throw HttpException::badRequest('Selected pharmacy store is unavailable or not yet verified.');
            }
            if ((int) $merchant['is_temporarily_closed']) {
                throw HttpException::badRequest("{$merchant['shop_name']} is temporarily closed and is not accepting orders right now.");
            }

            $addressId = Val::int($order['address_id'] ?? null);
            $address = $db->selectOne('SELECT user_id FROM addresses WHERE address_id = ? LIMIT 1', [$addressId]);
            if ($address === null) {
                throw HttpException::notFound('Delivery address not found.');
            }
            if (!$user->isApprovedAdmin() && (int) $address['user_id'] !== $user->userId) {
                throw HttpException::forbidden('Not authorized to use the selected delivery address.');
            }

            $alertId = Val::bool($order['alert_id'] ?? null) ? Val::int($order['alert_id']) : null;
            if ($alertId) {
                $alert = $db->selectOne('SELECT user_id FROM emergency_alerts WHERE alert_id = ? LIMIT 1', [$alertId]);
                if ($alert === null) {
                    throw HttpException::notFound('Referenced emergency alert was not found.');
                }
                if (!$user->isApprovedAdmin() && (int) $alert['user_id'] !== $user->userId) {
                    throw HttpException::forbidden('Not authorized to link this emergency alert.');
                }
            }

            // --- Lock products, check stock, deduct ---------------------------------
            $subtotal = 0.0;
            $hasRxItem = false;
            $items = [];
            $updatedProducts = [];
            foreach ($qtyByProductId as $pid => $qty) {
                $prod = $db->selectOne('SELECT * FROM products WHERE product_id = ? FOR UPDATE', [$pid]);
                if ($prod === null) {
                    throw HttpException::notFound("Product #{$pid} no longer exists.");
                }
                if ((int) $prod['merchant_id'] !== $merchantId) {
                    throw HttpException::badRequest('Order item merchant does not match the selected pharmacy order.');
                }
                if (empty($prod['is_listed']) || !empty($prod['is_archived'])) {
                    throw HttpException::badRequest("{$prod['name']} is no longer available.");
                }
                if ($qty > max(1, (int) $prod['purchase_limit'])) {
                    throw HttpException::badRequest("Purchase limit for {$prod['name']} is {$prod['purchase_limit']} per order.");
                }
                $before = (int) $prod['stock_quantity'];
                if ($before < $qty) {
                    throw HttpException::conflict("{$prod['name']} only has {$before} left in stock.");
                }

                $db->execute('UPDATE products SET stock_quantity = stock_quantity - ?, updated_at = ? WHERE product_id = ?', [$qty, $now, $pid]);
                $refreshed = $db->selectOne('SELECT * FROM products WHERE product_id = ? LIMIT 1', [$pid]);
                if ($refreshed !== null) {
                    $updatedProducts[] = $refreshed;
                    $remaining = (int) $refreshed['stock_quantity'];
                    $threshold = (int) ($refreshed['low_stock_threshold'] ?? 10);
                    if ($remaining <= $threshold) {
                        $this->notifier->toUser(
                            $merchantId,
                            $remaining <= 0 ? "Out of stock: {$refreshed['name']}" : "Low stock alert: {$refreshed['name']}",
                            "After an order deduction, {$refreshed['name']} has {$remaining} unit(s) remaining (low-stock threshold: {$threshold}).",
                            'System'
                        );
                    }
                }

                $unitPrice = (float) $prod['regular_price'];
                $subtotal = round(($subtotal + $unitPrice * $qty) * 100) / 100;
                $hasRxItem = $hasRxItem || !empty($prod['requires_prescription']);
                $items[] = [
                    'product_id' => $pid,
                    'merchant_id' => (int) $prod['merchant_id'],
                    'product_name' => (string) $prod['name'],
                    'unit' => (string) $prod['unit'],
                    'requires_prescription' => empty($prod['requires_prescription']) ? 0 : 1,
                    'unit_price' => $unitPrice,
                    'quantity' => $qty,
                    'stock_before' => $before,
                    'stock_after' => $before - $qty,
                ];
            }

            if ($hasRxItem && $rxInput === null) {
                throw HttpException::badRequest('A valid prescription attachment is required for prescription medicine items.');
            }

            // --- Coupon (validated on the server) ----------------------------------
            [$couponId, $couponCode, $discount] = $this->applyCoupon($db, $user, $order, $merchantId, $items, $subtotal);

            $total = max(0, round(($subtotal - $discount + self::DELIVERY_FEE) * 100) / 100);
            $requested = Val::str($order['status'] ?? '') ?: 'placed';
            $status = $hasRxItem ? 'awaiting_prescription_review' : ($isGcash ? 'pending' : ($requested === 'pending' ? 'pending' : 'placed'));
            $nowMs = (int) (microtime(true) * 1000);

            $orderId = $db->insert(
                'INSERT INTO orders (order_code, idempotency_key, resident_id, merchant_id, alert_id, address_id, delivery_address_snapshot, recipient_name, recipient_phone, rider_note, subtotal, delivery_fee, coupon_id, coupon_code, discount_amount, total_amount, status, placed_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    Val::str($order['order_code'] ?? '') ?: "MDX-ORD-{$nowMs}",
                    Val::str($order['idempotency_key'] ?? '') ?: "ord-{$user->userId}-{$nowMs}",
                    $user->userId, $merchantId, $alertId, $addressId,
                    Val::raw($order['delivery_address_snapshot'] ?? ''),
                    Val::str($order['recipient_name'] ?? ''),
                    Val::str($order['recipient_phone'] ?? ''),
                    Val::str($order['rider_note'] ?? '') ?: null,
                    $subtotal, self::DELIVERY_FEE, $couponId, $couponCode, $discount, $total, $status, $now,
                ]
            );
            $orderCode = Val::str($order['order_code'] ?? '') ?: "MDX-ORD-{$orderId}";

            foreach ($items as $it) {
                $db->execute(
                    'INSERT INTO order_items (order_id, product_id, merchant_id, product_name, unit, requires_prescription, unit_price, quantity) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$orderId, $it['product_id'], $it['merchant_id'], $it['product_name'], $it['unit'], $it['requires_prescription'], $it['unit_price'], $it['quantity']]
                );
                $this->ledger->recordBy($user, $it['product_id'], $it['merchant_id'], $it['product_name'], 'sale_deduction', -$it['quantity'], $it['stock_before'], $it['stock_after'], $orderId, "Reserved for order {$orderCode}");
            }

            if ($couponId !== null) {
                $db->execute('UPDATE coupons SET times_used = times_used + 1 WHERE coupon_id = ?', [$couponId]);
                $db->execute(
                    "INSERT INTO customer_coupons (coupon_id, resident_id, status, claimed_at, used_at, order_id) VALUES (?, ?, 'used', ?, ?, ?)
                     ON DUPLICATE KEY UPDATE status = 'used', used_at = VALUES(used_at), order_id = VALUES(order_id)",
                    [$couponId, $user->userId, $now, $now, $orderId]
                );
                $db->execute(
                    "INSERT INTO coupon_redemptions (coupon_id, coupon_code, resident_id, order_id, discount_amount, status, failure_reason, created_at) VALUES (?, ?, ?, ?, ?, 'redeemed', NULL, ?)",
                    [$couponId, $couponCode, $user->userId, $orderId, $discount, $now]
                );
            }

            $db->execute(
                'INSERT INTO order_status_history (order_id, status, note, created_at) VALUES (?, ?, ?, ?)',
                [$orderId, $status, $hasRxItem ? 'Order placed; awaiting pharmacist prescription verification' : 'Order placed', $now]
            );

            $db->execute(
                "INSERT INTO payments (order_id, method, idempotency_key, receipt_number, amount, amount_collected, is_flagged, failure_reason, status, gateway_reference, is_simulated_sandbox, paid_at, created_at)
                 VALUES (?, ?, ?, ?, ?, NULL, 0, NULL, 'pending', NULL, ?, NULL, ?)",
                [
                    $orderId,
                    $isGcash ? 'GCash' : 'COD',
                    Val::str($payment['idempotency_key'] ?? '') ?: "pay-{$orderId}-{$nowMs}",
                    Val::str($payment['receipt_number'] ?? '') ?: "RCP-2026-{$orderId}",
                    $total,
                    Val::bool($payment['is_simulated_sandbox'] ?? null) ? 1 : 0,
                    $now,
                ]
            );

            if ($rxInput !== null && $rx !== null) {
                $fileType = Val::str($rxInput['file_type'] ?? '');
                $db->execute(
                    "INSERT INTO prescriptions (order_id, resident_id, merchant_id, patient_name, doctor_name, license_no, date_issued, valid_until, file_name, file_type, file_preview_url, storage_path, status, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending_review', ?)",
                    [
                        $orderId, $user->userId, $merchantId,
                        Val::str($rxInput['patient_name'] ?? ''),
                        Val::str($rxInput['doctor_name'] ?? ''),
                        Val::str($rxInput['license_no'] ?? ''),
                        substr(Val::str($rxInput['date_issued'] ?? ''), 0, 10),
                        Val::bool($rxInput['valid_until'] ?? null) ? substr(Val::str($rxInput['valid_until']), 0, 10) : null,
                        Val::str($rxInput['file_name'] ?? '') ?: 'prescription.png',
                        in_array($fileType, ['jpg', 'png', 'pdf'], true) ? $fileType : 'png',
                        $rx['preview'],
                        $rx['storage'],
                        $now,
                    ]
                );
            }

            $this->notifier->toUser(
                $merchantId,
                "New order {$orderCode}",
                $rxInput !== null ? 'Prescription verification required before preparation.' : 'New medicine order received.',
                $rxInput !== null ? 'Prescription' : 'Order'
            );
            $saved = $discount > 0 ? ' (Promo saved ₱' . number_format($discount, 2, '.', '') . ')' : '';
            $this->notifier->toUser(
                $user->userId,
                "Order {$orderCode} placed",
                'Total: ₱' . number_format($total, 2, '.', '') . ' via ' . ($isGcash ? 'GCash' : 'COD') . "{$saved}.",
                'Order'
            );

            return [
                'orderRow' => $db->selectOne('SELECT * FROM orders WHERE order_id = ? LIMIT 1', [$orderId]),
                'items' => $db->select('SELECT * FROM order_items WHERE order_id = ?', [$orderId]),
                'history' => $db->select('SELECT * FROM order_status_history WHERE order_id = ? ORDER BY created_at ASC', [$orderId]),
                'payment' => $db->selectOne('SELECT * FROM payments WHERE order_id = ? LIMIT 1', [$orderId]),
                'prescription' => $db->selectOne('SELECT * FROM prescriptions WHERE order_id = ? LIMIT 1', [$orderId]),
                'updatedProducts' => $updatedProducts,
            ];
        });
    }

    /** Log a refused coupon (outside the rolled-back transaction). */
    public function logCouponFailure(int $residentId, CouponRejectedException $e): void
    {
        try {
            $this->db->execute(
                "INSERT INTO coupon_redemptions (coupon_id, coupon_code, resident_id, order_id, discount_amount, status, failure_reason, created_at) VALUES (?, ?, ?, NULL, 0, 'failed', ?, ?)",
                [$e->couponId, $e->couponCode, $residentId, $e->getMessage(), Database::now()]
            );
        } catch (\Throwable) {
            // audit write is best-effort
        }
    }

    /** @return array{0:?int,1:?string,2:float} [coupon_id, code, discount] */
    private function applyCoupon(Database $db, AuthUser $user, array $order, int $merchantId, array $items, float $subtotal): array
    {
        $code = Val::bool($order['coupon_code'] ?? null) ? CouponRules::normalizeCode(Val::raw($order['coupon_code'])) : '';
        if ($code === '') {
            return [null, null, 0.0];
        }
        $row = $db->selectOne('SELECT * FROM coupons WHERE UPPER(code) = ? FOR UPDATE', [$code]);
        if ($row === null) {
            throw new CouponRejectedException("Coupon code \"{$code}\" was not found.", null, $code);
        }
        $coupon = CouponRules::fromRow($row);
        $previousOrders = (int) $db->scalar("SELECT COUNT(*) FROM orders WHERE resident_id = ? AND status <> 'cancelled'", [$user->userId]);
        $usage = (int) $db->scalar("SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = ? AND resident_id = ? AND status = 'redeemed'", [$coupon['coupon_id'], $user->userId]);
        $claim = $db->selectOne('SELECT * FROM customer_coupons WHERE coupon_id = ? AND resident_id = ? LIMIT 1', [$coupon['coupon_id'], $user->userId]);

        $check = CouponRules::validateAndCalculateDiscount(
            $coupon,
            $user->userId,
            $merchantId,
            array_map(fn ($i) => ['product_id' => $i['product_id'], 'quantity' => $i['quantity'], 'unit_price' => $i['unit_price']], $items),
            $subtotal,
            $claim,
            $previousOrders,
            $usage
        );
        if (!$check['valid']) {
            throw new CouponRejectedException($check['reason'] ?? 'Coupon is not eligible for this order.', $coupon['coupon_id'], $coupon['code']);
        }
        return [$coupon['coupon_id'], $coupon['code'], (float) $check['discountAmount']];
    }
}
