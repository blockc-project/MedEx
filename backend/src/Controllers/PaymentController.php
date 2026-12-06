<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Auth\AuthUser;
use MedEx\Core\Config;
use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Services\PayMongoService;
use MedEx\Support\Val;

/**
 * Module 1 (Payment feature): GCash via PayMongo, the PayMongo webhook,
 * and COD/payment status updates on an order.
 * Checkout sessions are stored in `payment_sessions` so retries reuse the same session (idempotency).
 */
final class PaymentController extends Controller
{
    /** POST /api/payments/gcash/checkout */
    public function checkout(Request $request): Response
    {
        $user = $this->requireUser($request);
        $b = $request->body();
        $orderId = $b['orderId'] ?? null;
        $orderCode = Val::str($b['orderCode'] ?? '');
        $idempotencyKey = Val::str($b['idempotencyKey'] ?? '');
        if (!is_int($orderId) || $orderCode === '' || $idempotencyKey === '') {
            $this->fail(400, 'Missing required orderId, orderCode, or idempotencyKey.');
        }

        $order = $this->authoritativeOrder($orderId);
        if (!$user->isApprovedAdmin() && $order['residentId'] !== $user->userId) {
            $this->fail(403, 'You are not authorized to pay for another resident order.');
        }
        $eligibility = PayMongoService::checkoutEligibility($order['hasPrescription'], $order['prescriptionStatus'], $order['totalAmount']);
        if ($eligibility !== null) {
            throw $eligibility;
        }

        $existing = $this->db->selectOne('SELECT * FROM payment_sessions WHERE idempotency_key = ? LIMIT 1', [$idempotencyKey]);
        if ($existing !== null && $existing['status'] === 'pending' && (int) $existing['order_id'] === $orderId) {
            return $this->ok(['session' => $this->sessionJson($existing), 'reused' => true]);
        }

        $payMongo = $this->container->payMongo();
        $mode = $payMongo->mode();
        $sessionId = null;
        $checkoutUrl = null;
        if ($mode === 'paymongo_live') {
            $payload = PayMongoService::buildCheckoutPayload([
                'orderId' => $orderId,
                'orderCode' => $order['orderCode'],
                'idempotencyKey' => $idempotencyKey,
                'deliveryFee' => $order['deliveryFee'],
                'items' => $order['items'],
                'merchantName' => $order['merchantName'],
                'customerName' => Val::str($b['customerName'] ?? '') ?: 'MedEx Customer',
                'customerEmail' => $user->email,
                'customerPhone' => Val::str($b['customerPhone'] ?? '') ?: '+639170000000',
            ], $this->appBaseUrl($request));
            $result = $payMongo->createCheckoutSession($payload);
            $data = $result['body']['data'] ?? null;
            if ($result['status'] >= 400 || !isset($data['id'], $data['attributes']['checkout_url'])) {
                $details = array_filter(array_map(fn ($e) => $e['detail'] ?? null, $result['body']['errors'] ?? []));
                $this->fail($result['status'] >= 400 ? $result['status'] : 502, $details ? implode('; ', $details) : 'PayMongo rejected checkout session creation.');
            }
            if (!MedexRules::isSafeHttpsUrl((string) $data['attributes']['checkout_url'])) {
                $this->fail(502, 'PayMongo returned an invalid checkout redirect URL.');
            }
            $sessionId = (string) $data['id'];
            $checkoutUrl = (string) $data['attributes']['checkout_url'];
        } else {
            $sessionId = 'cs_sbx_' . Val::hex(6);
        }

        $now = Database::now();
        $this->db->execute(
            "INSERT INTO payment_sessions (session_id, order_id, order_code, idempotency_key, amount, mode, status, checkout_url, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?)
             ON DUPLICATE KEY UPDATE session_id = VALUES(session_id), order_id = VALUES(order_id), order_code = VALUES(order_code), amount = VALUES(amount),
                 mode = VALUES(mode), status = 'pending', checkout_url = VALUES(checkout_url), gateway_reference = NULL, failure_reason = NULL, paid_at = NULL, updated_at = VALUES(updated_at)",
            [$sessionId, $orderId, $order['orderCode'], $idempotencyKey, $order['totalAmount'], $mode, $checkoutUrl, $now, $now]
        );
        $this->db->execute('UPDATE payments SET checkout_session_id = ? WHERE order_id = ?', [$sessionId, $orderId]);
        $session = $this->db->selectOne('SELECT * FROM payment_sessions WHERE session_id = ? LIMIT 1', [$sessionId]);
        return $this->ok(['session' => $this->sessionJson($session)]);
    }

    /** POST /api/payments/gcash/sandbox-authorize — simulated GCash approval (sandbox mode only). */
    public function sandboxAuthorize(Request $request): Response
    {
        $user = $this->requireUser($request);
        if ($this->container->payMongo()->mode() === 'paymongo_live') {
            $this->fail(400, 'Sandbox authorization is disabled when live PayMongo gateway is active.');
        }
        $sessionId = Val::str($request->input('sessionId'));
        if ($sessionId === '') {
            $this->fail(400, 'Missing sessionId.');
        }
        $session = $this->db->selectOne('SELECT * FROM payment_sessions WHERE session_id = ? LIMIT 1', [$sessionId]);
        if ($session === null) {
            $this->fail(404, 'Payment session not found.');
        }
        if ($session['mode'] !== 'sandbox') {
            $this->fail(400, 'Sandbox authorization is disabled for live PayMongo sessions.');
        }
        $participants = $this->db->selectOne('SELECT resident_id, merchant_id FROM orders WHERE order_id = ? LIMIT 1', [(int) $session['order_id']]);
        if ($participants === null || (!$user->isApprovedAdmin() && (int) $participants['resident_id'] !== $user->userId)) {
            $this->fail(403, 'You are not authorized to authorize this payment session.');
        }

        $success = Val::bool($request->input('shouldSucceed'));
        $now = Database::now();
        $reference = $success ? 'PM-GCASH-' . strtoupper(Val::hex(3)) : null;
        $failure = $success ? null : 'PayMongo sandbox declined GCash authorization';
        $this->db->execute(
            'UPDATE payment_sessions SET status = ?, gcash_mobile = ?, gateway_reference = ?, failure_reason = ?, paid_at = ?, updated_at = ? WHERE session_id = ?',
            [$success ? 'paid' : 'failed', Val::str($request->input('gcashMobile')) ?: null, $reference, $failure, $success ? $now : null, $now, $sessionId]
        );
        $synced = $this->syncOutcome((int) $session['order_id'], $sessionId, $success ? 'paid' : 'failed', $reference, $failure);
        $session = $this->db->selectOne('SELECT * FROM payment_sessions WHERE session_id = ? LIMIT 1', [$sessionId]);
        return $this->ok(['session' => $this->sessionJson($session), 'dbSynced' => $synced]);
    }

    /** GET /api/payments/gcash/status/{sessionId} — refresh from PayMongo (live) or return the stored session. */
    public function status(Request $request): Response
    {
        $user = $this->requireUser($request);
        $sessionId = $request->param('sessionId');
        $session = $this->db->selectOne('SELECT * FROM payment_sessions WHERE session_id = ? LIMIT 1', [$sessionId]);
        if ($session === null) {
            $this->fail(404, 'Payment session not found.');
        }
        $participants = $this->db->selectOne('SELECT resident_id, merchant_id FROM orders WHERE order_id = ? LIMIT 1', [(int) $session['order_id']]);
        if ($participants === null || !$this->canAccessPayment($user, (int) $participants['resident_id'], (int) $participants['merchant_id'])) {
            $this->fail(403, 'You are not authorized to inspect this payment session.');
        }

        $payMongo = $this->container->payMongo();
        if ($payMongo->mode() === 'paymongo_live' && !str_starts_with($sessionId, 'cs_sbx_')) {
            try {
                $result = $payMongo->fetchCheckoutSession($sessionId);
                if ($result['status'] < 400) {
                    $mapped = PayMongoService::mapSessionStatus($result['body']);
                    $this->applyOutcome($sessionId, $mapped['status'], $mapped['gatewayReference'], $mapped['failureReason']);
                    $synced = $this->syncOutcome((int) $session['order_id'], $sessionId, $mapped['status'], $mapped['gatewayReference'], $mapped['failureReason']);
                    $session = $this->db->selectOne('SELECT * FROM payment_sessions WHERE session_id = ? LIMIT 1', [$sessionId]);
                    return $this->ok(['session' => $this->sessionJson($session), 'dbSynced' => $synced]);
                }
            } catch (\Throwable) {
                // fall back to the stored session
            }
        }
        return $this->ok(['session' => $this->sessionJson($session), 'dbSynced' => true]);
    }

    /** POST /api/webhooks/paymongo — PayMongo tells us a GCash payment was paid or failed. */
    public function webhook(Request $request): Response
    {
        $payMongo = $this->container->payMongo();
        $secret = Config::payMongoWebhookSecret();
        if ($payMongo->mode() === 'paymongo_live' && $secret === null) {
            $this->fail(503, 'PayMongo webhook signature verification is required in live gateway mode.');
        }
        $raw = $request->rawBody();
        if ($secret !== null) {
            $error = PayMongoService::verifyWebhookSignature($raw, $request->header('paymongo-signature'), $secret, $payMongo->isLiveKey());
            if ($error !== null) {
                $this->fail(401, $error);
            }
        }
        $payload = json_decode($raw, true);
        if (!is_array($payload)) {
            $this->fail(400, 'Invalid webhook JSON payload');
        }
        $this->requireDatabase();

        $eventId = isset($payload['data']['id']) ? (string) $payload['data']['id'] : null;
        if ($eventId !== null && $this->db->selectOne('SELECT event_id FROM paymongo_webhook_events WHERE event_id = ? LIMIT 1', [$eventId])) {
            return Response::json(['received' => true, 'duplicate' => true]);
        }
        $outcome = PayMongoService::extractWebhookOutcome($payload);
        if ($outcome !== null && $outcome['sessionId'] !== null) {
            $this->applyOutcome($outcome['sessionId'], $outcome['status'], $outcome['gatewayReference'], $outcome['failureReason']);
            $orderId = $outcome['orderId'] ?? (int) ($this->db->scalar('SELECT order_id FROM payment_sessions WHERE session_id = ? LIMIT 1', [$outcome['sessionId']]) ?? 0);
            $this->syncOutcome($orderId ?: null, $outcome['sessionId'], $outcome['status'], $outcome['gatewayReference'], $outcome['failureReason']);
        }
        if ($eventId !== null) {
            $this->db->execute('INSERT IGNORE INTO paymongo_webhook_events (event_id, received_at) VALUES (?, ?)', [$eventId, Database::now()]);
        }
        return Response::json(['received' => true, 'outcome' => $outcome]);
    }

    /** PATCH /api/orders/{id}/payment — e.g. the rider records COD cash collected. GCash "paid" only via PayMongo. */
    public function updateOrderPayment(Request $request): Response
    {
        $user = $this->requireUser($request);
        $orderId = $request->intParam('id');
        if ($orderId <= 0) {
            $this->fail(400, 'Invalid order ID.');
        }
        $p = $request->body();
        $existing = $this->db->selectOne('SELECT status, method FROM payments WHERE order_id = ? LIMIT 1', [$orderId]);
        if ($existing === null) {
            $this->fail(404, 'Payment record not found.');
        }
        $next = Val::str($p['status'] ?? '') ?: (string) $existing['status'];
        if (!in_array($next, ['pending', 'paid', 'collected', 'failed'], true)) {
            $this->fail(400, 'Invalid payment status.');
        }
        $method = ($p['method'] ?? null) === 'GCash' ? 'GCash' : 'COD';
        if (!$user->isApprovedAdmin() && $next !== $existing['status']) {
            if ($next === 'paid') {
                $this->fail(403, 'GCash payment confirmation must be verified by the MedEx payment server.');
            }
            if ($next === 'collected') {
                $riderId = $this->db->scalar('SELECT rider_id FROM deliveries WHERE order_id = ? LIMIT 1', [$orderId]);
                if (!($method === 'COD' && $user->role === 'rider' && $user->isApproved() && $riderId !== null && (int) $riderId === $user->userId)) {
                    $this->fail(403, 'Only the assigned approved rider can mark a COD payment as collected.');
                }
            }
        }
        $this->db->execute(
            'UPDATE payments SET method = ?, amount_collected = ?, is_flagged = ?, failure_reason = ?, status = ?, gateway_reference = ?, is_simulated_sandbox = ?, paid_at = ? WHERE order_id = ?',
            [
                $method,
                isset($p['amount_collected']) ? Val::num($p['amount_collected']) : null,
                Val::bool($p['is_flagged'] ?? null) ? 1 : 0,
                Val::bool($p['failure_reason'] ?? null) ? mb_substr((string) $p['failure_reason'], 0, 300) : null,
                $next,
                Val::bool($p['gateway_reference'] ?? null) ? mb_substr((string) $p['gateway_reference'], 0, 120) : null,
                Val::bool($p['is_simulated_sandbox'] ?? null) ? 1 : 0,
                Database::toDateTime($p['paid_at'] ?? null),
                $orderId,
            ]
        );
        $this->realtime->sync('full');
        return $this->ok();
    }

    // ------------------------------------------------------------------

    /** Order data used for checkout comes from the database, not from the browser. */
    private function authoritativeOrder(int $orderId): array
    {
        $row = $this->db->selectOne('SELECT order_id, order_code, resident_id, merchant_id, delivery_fee, total_amount, status FROM orders WHERE order_id = ? LIMIT 1', [$orderId]);
        if ($row === null) {
            $this->fail(404, 'Order not found.');
        }
        if ($row['status'] === 'cancelled') {
            $this->fail(400, 'Cancelled orders cannot be paid.');
        }
        $rxStatus = $this->db->scalar('SELECT status FROM prescriptions WHERE order_id = ? LIMIT 1', [$orderId]);
        if ($rxStatus !== null && $rxStatus !== 'approved') {
            $this->fail(403, 'GCash payment is locked until a licensed pharmacist approves the prescription.');
        }
        $items = array_map(fn ($it) => [
            'name' => (string) ($it['product_name'] ?: 'Medicine Item'),
            'quantity' => max(1, (int) $it['quantity']),
            'unitPrice' => (float) $it['unit_price'],
        ], $this->db->select('SELECT product_name, quantity, unit_price FROM order_items WHERE order_id = ?', [$orderId]));
        return [
            'orderCode' => (string) $row['order_code'],
            'residentId' => (int) $row['resident_id'],
            'merchantName' => (string) ($this->db->scalar('SELECT shop_name FROM merchant_profiles WHERE merchant_id = ? LIMIT 1', [(int) $row['merchant_id']]) ?: 'MedEx Partner Pharmacy'),
            'deliveryFee' => (float) $row['delivery_fee'],
            'totalAmount' => (float) $row['total_amount'],
            'hasPrescription' => $rxStatus !== null,
            'prescriptionStatus' => $rxStatus !== null ? (string) $rxStatus : null,
            'items' => $items,
        ];
    }

    private function applyOutcome(string $sessionId, string $status, ?string $reference, ?string $failure): void
    {
        $now = Database::now();
        $this->db->execute(
            'UPDATE payment_sessions SET status = ?, gateway_reference = COALESCE(?, gateway_reference), failure_reason = ?,
                    paid_at = CASE WHEN ? = \'paid\' THEN COALESCE(paid_at, ?) ELSE paid_at END, updated_at = ?
             WHERE session_id = ?',
            [$status, $reference, $failure, $status, $now, $now, $sessionId]
        );
    }

    /**
     * Copy the GCash result into `payments`; a paid "pending" order becomes "placed"
     * and the pharmacy is notified.
     */
    private function syncOutcome(?int $orderId, string $sessionId, string $status, ?string $reference, ?string $failure): bool
    {
        if (!$orderId) {
            $orderId = (int) ($this->db->scalar('SELECT order_id FROM payments WHERE checkout_session_id = ? LIMIT 1', [$sessionId]) ?? 0);
        }
        if (!$orderId) {
            return false;
        }
        $now = Database::now();
        $this->db->transaction(function (Database $db) use ($orderId, $sessionId, $status, $reference, $failure, $now) {
            $db->execute(
                'UPDATE payments SET status = ?, gateway_reference = ?, failure_reason = ?, checkout_session_id = COALESCE(?, checkout_session_id), paid_at = ? WHERE order_id = ?',
                [$status, $reference, $status === 'paid' ? null : $failure, $sessionId, $status === 'paid' ? $now : null, $orderId]
            );
            $order = $db->selectOne('SELECT order_id, order_code, status, merchant_id, total_amount FROM orders WHERE order_id = ? LIMIT 1 FOR UPDATE', [$orderId]);
            if ($order === null) {
                return;
            }
            if ($status === 'paid' && $order['status'] === 'pending') {
                $db->execute("UPDATE orders SET status = 'placed' WHERE order_id = ?", [$orderId]);
                $db->execute(
                    "INSERT INTO order_status_history (order_id, status, note, created_at) VALUES (?, 'placed', ?, ?)",
                    [$orderId, $reference ? "GCash payment verified via PayMongo ({$reference})" : 'GCash payment verified via PayMongo', $now]
                );
                $merchantUser = (int) ($db->scalar('SELECT user_id FROM merchant_profiles WHERE merchant_id = ? LIMIT 1', [(int) $order['merchant_id']]) ?? 0);
                $this->notifier->toUser(
                    $merchantUser,
                    "GCash paid for {$order['order_code']}",
                    'Customer authorized ₱' . number_format((float) $order['total_amount'], 2, '.', '') . ' via GCash. Ready for pharmacy preparation.',
                    'Order'
                );
            } elseif ($status === 'failed') {
                $db->execute(
                    'INSERT INTO order_status_history (order_id, status, note, created_at) VALUES (?, ?, ?, ?)',
                    [$orderId, $order['status'], $failure ?: 'GCash payment authorization failed', $now]
                );
            }
        });
        $this->realtime->sync('full');
        return true;
    }

    private function canAccessPayment(AuthUser $user, int $residentId, int $merchantId): bool
    {
        return $user->isApprovedAdmin()
            || $residentId === $user->userId
            || ($user->role === 'merchant' && $user->isApproved() && $merchantId === $user->userId);
    }

    /** Same JSON shape the React app expects for a payment session. */
    private function sessionJson(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }
        $iso = fn (?string $v) => $v ? str_replace(' ', 'T', $v) . '.000Z' : null;
        return array_filter([
            'sessionId' => (string) $row['session_id'],
            'orderId' => (int) $row['order_id'],
            'orderCode' => (string) $row['order_code'],
            'idempotencyKey' => (string) $row['idempotency_key'],
            'amount' => (float) $row['amount'],
            'mode' => (string) $row['mode'],
            'status' => (string) $row['status'],
            'checkoutUrl' => $row['checkout_url'],
            'gatewayReference' => $row['gateway_reference'],
            'failureReason' => $row['failure_reason'],
            'gcashMobile' => $row['gcash_mobile'],
            'paidAt' => $iso($row['paid_at']),
            'createdAt' => $iso($row['created_at']),
            'updatedAt' => $iso($row['updated_at']),
        ], fn ($v, $k) => $v !== null || $k === 'checkoutUrl', ARRAY_FILTER_USE_BOTH);
    }

    /** Base URL for PayMongo redirects: APP_URL, or the request's own host (validated). */
    private function appBaseUrl(Request $request): string
    {
        $configured = Config::appUrl();
        if ($configured !== null) {
            return $configured;
        }
        $proto = strtolower(trim(explode(',', (string) ($request->header('x-forwarded-proto') ?? ''))[0])) === 'https'
            || (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = trim(explode(',', (string) ($request->header('x-forwarded-host') ?? $request->header('host') ?? ''))[0]);
        if (!preg_match('/^[a-zA-Z0-9.-]+(:\d{1,5})?$/', $host)) {
            $host = 'localhost:8000';
        }
        return "{$proto}://{$host}";
    }
}
