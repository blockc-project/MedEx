<?php

declare(strict_types=1);

namespace MedEx\Services;

use MedEx\Core\Config;
use MedEx\Exceptions\HttpException;

/**
 * GCash payments through PayMongo Checkout.
 *
 * - "paymongo_live": a real PAYMONGO_SECRET_KEY (sk_test_... or sk_live_...) is set; the customer is
 *   redirected to PayMongo's GCash page and PayMongo calls our webhook when paid.
 * - "sandbox": no key set; the app simulates the GCash approval screen (for demos).
 */
final class PayMongoService
{
    private const API_BASE = 'https://api.paymongo.com/v1';

    public function mode(): string
    {
        return Config::payMongoSecretKey() !== null ? 'paymongo_live' : 'sandbox';
    }

    public function isLiveKey(): bool
    {
        return str_starts_with((string) Config::payMongoSecretKey(), 'sk_live_');
    }

    /** GCash is locked until a pharmacist approves the prescription; total must be above zero. */
    public static function checkoutEligibility(bool $hasPrescription, ?string $prescriptionStatus, float $amount): ?HttpException
    {
        if (!is_finite($amount) || $amount <= 0) {
            return HttpException::badRequest('Order total amount must be greater than zero.');
        }
        if ($hasPrescription && $prescriptionStatus !== 'approved') {
            return HttpException::forbidden('GCash payment is locked until a licensed pharmacist approves the prescription.');
        }
        return null;
    }

    /**
     * @param array{orderId:int,orderCode:string,idempotencyKey:string,deliveryFee:float,items:array,merchantName:string,customerName:string,customerEmail:?string,customerPhone:string} $input
     */
    public static function buildCheckoutPayload(array $input, string $appBaseUrl): array
    {
        $base = rtrim($appBaseUrl, '/');
        $lineItems = array_map(fn (array $item) => [
            'currency' => 'PHP',
            'amount' => (int) round(((float) $item['unitPrice']) * 100),
            'name' => mb_substr((string) $item['name'], 0, 120),
            'quantity' => max(1, (int) round((float) $item['quantity'])),
        ], $input['items']);
        if ($input['deliveryFee'] > 0) {
            $lineItems[] = [
                'currency' => 'PHP',
                'amount' => (int) round($input['deliveryFee'] * 100),
                'name' => 'MedEx Olongapo Courier Delivery Fee',
                'quantity' => 1,
            ];
        }
        return [
            'data' => [
                'attributes' => [
                    'billing' => [
                        'name' => $input['customerName'],
                        'email' => $input['customerEmail'] ?: 'resident@medex.ph',
                        'phone' => $input['customerPhone'],
                    ],
                    'description' => "MedEx Pharmacy Order {$input['orderCode']} — {$input['merchantName']}",
                    'line_items' => $lineItems,
                    'payment_method_types' => ['gcash'],
                    'reference_number' => $input['orderCode'],
                    'send_email_receipt' => false,
                    'show_description' => true,
                    'show_line_items' => true,
                    'success_url' => "{$base}/?gcash_status=success&order_id={$input['orderId']}&gcash_session={CHECKOUT_SESSION_ID}",
                    'cancel_url' => "{$base}/?gcash_status=cancelled&order_id={$input['orderId']}",
                    'metadata' => [
                        'order_id' => (string) $input['orderId'],
                        'order_code' => $input['orderCode'],
                        'merchant_name' => $input['merchantName'],
                        'idempotency_key' => $input['idempotencyKey'],
                    ],
                ],
            ],
        ];
    }

    /** @return array{status:int,body:array} */
    public function createCheckoutSession(array $payload): array
    {
        return $this->request('POST', '/checkout_sessions', $payload);
    }

    /** @return array{status:int,body:array} */
    public function fetchCheckoutSession(string $sessionId): array
    {
        return $this->request('GET', '/checkout_sessions/' . rawurlencode($sessionId));
    }

    /**
     * Check the "Paymongo-Signature: t=...,te=...,li=..." header (HMAC-SHA256 of "t.rawBody").
     * @return string|null error reason, or null when valid
     */
    public static function verifyWebhookSignature(string $rawBody, ?string $header, ?string $secret, bool $isLiveMode): ?string
    {
        if ($secret === null || $secret === '' || str_contains($secret, 'YOUR_PAYMONGO')) {
            return 'Webhook secret not configured on server.';
        }
        if ($header === null || $header === '') {
            return 'Missing Paymongo-Signature header.';
        }
        $parts = [];
        foreach (explode(',', $header) as $segment) {
            $eq = strpos($segment, '=');
            if ($eq !== false && $eq > 0) {
                $parts[trim(substr($segment, 0, $eq))] = trim(substr($segment, $eq + 1));
            }
        }
        $timestamp = $parts['t'] ?? null;
        $signature = $isLiveMode ? ($parts['li'] ?? null) : (($parts['te'] ?? '') ?: ($parts['li'] ?? null));
        if (!$timestamp || !$signature) {
            return 'Malformed Paymongo-Signature header.';
        }
        $expected = hash_hmac('sha256', "{$timestamp}.{$rawBody}", $secret);
        if (strlen($expected) !== strlen($signature)) {
            return 'Webhook signature length mismatch.';
        }
        return hash_equals($expected, $signature) ? null : 'Webhook signature verification failed.';
    }

    /** @return array{eventType:string,sessionId:?string,orderId:?int,status:string,gatewayReference:?string,failureReason:?string}|null */
    public static function extractWebhookOutcome(array $payload): ?array
    {
        $eventType = $payload['data']['attributes']['type'] ?? null;
        $resource = $payload['data']['attributes']['data'] ?? null;
        if (!is_string($eventType) || !is_array($resource)) {
            return null;
        }
        $sessionId = isset($resource['id']) ? (string) $resource['id'] : null;
        $attrs = is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [];
        $metaOrder = $attrs['metadata']['order_id'] ?? null;
        $orderId = is_numeric($metaOrder) ? (int) $metaOrder : null;
        $firstPayment = $attrs['payments'][0] ?? null;

        if ($eventType === 'checkout_session.payment.paid' || $eventType === 'payment.paid') {
            $paymentId = $firstPayment['id'] ?? $sessionId;
            return ['eventType' => $eventType, 'sessionId' => $sessionId, 'orderId' => $orderId, 'status' => 'paid',
                'gatewayReference' => $paymentId ? "PM-{$paymentId}" : null, 'failureReason' => null];
        }
        if ($eventType === 'payment.failed') {
            $reason = $attrs['last_payment_error']['failed_message'] ?? $firstPayment['attributes']['failure_message'] ?? 'GCash authorization declined or expired.';
            return ['eventType' => $eventType, 'sessionId' => $sessionId, 'orderId' => $orderId, 'status' => 'failed',
                'gatewayReference' => null, 'failureReason' => (string) $reason];
        }
        return ['eventType' => $eventType, 'sessionId' => $sessionId, 'orderId' => $orderId, 'status' => 'pending',
            'gatewayReference' => null, 'failureReason' => null];
    }

    /** @return array{status:string,gatewayReference:?string,failureReason:?string} */
    public static function mapSessionStatus(array $sessionData): array
    {
        $data = $sessionData['data'] ?? [];
        $payments = is_array($data['attributes']['payments'] ?? null) ? $data['attributes']['payments'] : [];
        foreach ($payments as $p) {
            if (($p['attributes']['status'] ?? null) === 'paid') {
                $ref = $p['id'] ?? $data['id'] ?? null;
                return ['status' => 'paid', 'gatewayReference' => $ref ? "PM-{$ref}" : null, 'failureReason' => null];
            }
        }
        foreach ($payments as $p) {
            if (($p['attributes']['status'] ?? null) === 'failed') {
                return ['status' => 'failed', 'gatewayReference' => null, 'failureReason' => (string) ($p['attributes']['failure_message'] ?? 'GCash payment failed.')];
            }
        }
        if (($data['attributes']['payment_intent']['attributes']['status'] ?? null) === 'succeeded') {
            return ['status' => 'paid', 'gatewayReference' => isset($data['id']) ? "PM-{$data['id']}" : null, 'failureReason' => null];
        }
        return ['status' => 'pending', 'gatewayReference' => null, 'failureReason' => null];
    }

    /** @return array{status:int,body:array} */
    private function request(string $method, string $path, ?array $json = null): array
    {
        $key = Config::payMongoSecretKey();
        if ($key === null) {
            throw new HttpException(503, 'PayMongo is not configured.');
        }
        $ch = curl_init(self::API_BASE . $path);
        $headers = ['Accept: application/json', 'Authorization: Basic ' . base64_encode($key . ':')];
        if ($json !== null) {
            $headers[] = 'Content-Type: application/json';
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($raw === false) {
            throw new HttpException(502, $error !== '' ? $error : 'Unable to reach PayMongo API.');
        }
        $body = json_decode((string) $raw, true);
        return ['status' => $status, 'body' => is_array($body) ? $body : []];
    }
}
