<?php

declare(strict_types=1);

/**
 * Unit tests for the PHP backend's business rules (no database needed).
 * Run:  php backend/tests/run.php      (or: npm run test:api)
 */

require dirname(__DIR__) . '/bootstrap.php';

use MedEx\Auth\PasswordHasher;
use MedEx\Auth\Rbac;
use MedEx\Core\App;
use MedEx\Core\Container;
use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Router;
use MedEx\Rules\CouponRules;
use MedEx\Rules\InputRules;
use MedEx\Rules\MedexRules;
use MedEx\Rules\WorkflowRules;
use MedEx\Services\PayMongoService;
use MedEx\Services\UploadService;
use MedEx\Support\Val;

$passed = 0;
$failed = [];
function test(string $name, callable $fn): void
{
    global $passed, $failed;
    try {
        $fn();
        $passed++;
    } catch (Throwable $e) {
        $failed[] = "{$name}: {$e->getMessage()}";
    }
}
function eq(mixed $expected, mixed $actual, string $msg = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($msg !== '' ? "{$msg} — " : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function ok(bool $cond, string $msg = 'assertion failed'): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

// ---------------------------------------------------------------- input rules
test('phone numbers normalize to +63', function () {
    eq('+639171234567', MedexRules::normalizePhPhoneNumber('09171234567'));
    eq('+639171234567', MedexRules::normalizePhPhoneNumber('+63 917-123-4567'));
    eq('+639171234567', MedexRules::normalizePhPhoneNumber('9171234567'));
    eq(null, MedexRules::normalizePhPhoneNumber('0917123'));
});

test('age check', function () {
    $now = new DateTimeImmutable('2026-12-06', new DateTimeZone('UTC'));
    ok(MedexRules::isAtLeast18('2008-12-06', $now), 'exactly 18 today');
    ok(!MedexRules::isAtLeast18('2008-12-07', $now), 'turns 18 tomorrow');
    ok(!MedexRules::isAtLeast18('2008-02-30', $now), 'invalid date');
});

test('person names', function () {
    eq('Juan Dela-Cruz', MedexRules::validatePersonName('  juan   dela-cruz ')->normalized);
    eq("O'brien", MedexRules::validatePersonName("o’brien")->normalized, 'curly apostrophe straightened; same capitalization as the TS rule');
    ok(!MedexRules::validatePersonName('J4n')->valid);
    ok(!MedexRules::validatePersonName('J')->valid);
});

test('password strength', function () {
    ok(MedexRules::validatePasswordStrength('MedExDemo!2026')->valid);
    $r = MedexRules::validatePasswordStrength('abc');
    ok(!$r->valid && str_contains((string) $r->error, 'one uppercase letter'));
});

test('gmail-only sign up, staff emails allowed for sign in', function () {
    ok(MedexRules::validateSignupEmail('Juan.Cruz@Gmail.com')->valid);
    ok(!MedexRules::validateSignupEmail('juan@yahoo.com')->valid);
    ok(!MedexRules::validateSignupEmail('ju..an@gmail.com')->valid);
    ok(MedexRules::validateSignInEmail('support@demo.medex.ph', true)->valid);
    ok(!MedexRules::validateSignInEmail('someone@yahoo.com')->valid);
});

test('PRC license and LTO plates', function () {
    eq('PRC-0084512', MedexRules::validateAndNormalizePrcLicense('prc-rph-0084512')->normalized);
    ok(!MedexRules::validateAndNormalizePrcLicense('1111111')->valid);
    eq('AB-12345', MedexRules::validateAndNormalizePhPlateNumber('ab 12345', 'Motorcycle')->normalized);
    ok(!MedexRules::validateAndNormalizePhPlateNumber('AB12345', 'Sedan')->valid, '2+5 is motorcycle only');
    eq('ZMB-4821', MedexRules::validateAndNormalizePhPlateNumber('zmb4821', 'Car')->normalized);
    ok(!MedexRules::validateAndNormalizePhPlateNumber('PENDING')->valid);
});

test('privacy filter on public feedback', function () {
    ok(MedexRules::validateCommentPrivacy('Fast and friendly!')->valid);
    ok(!MedexRules::validateCommentPrivacy('call me 09171234567')->valid);
    ok(!MedexRules::validateCommentPrivacy('email me at a@b.com')->valid);
    ok(!MedexRules::validateCommentPrivacy('<script>')->valid);
    ok(!MedexRules::validateCommentPrivacy('near Brgy. Kalaklan')->valid);
});

test('review rules', function () {
    ok(!MedexRules::validateStoreReviewInput(2, [], '')->valid, 'low rating needs a reason');
    ok(MedexRules::validateStoreReviewInput(2, ['Wrong item'], '')->valid);
    ok(!MedexRules::validateStoreReviewInput(4.5, [], '')->valid);
    ok(MedexRules::canEditPharmacyReview(gmdate('Y-m-d H:i:s', time() - 3600)));
    ok(!MedexRules::canEditPharmacyReview(gmdate('Y-m-d H:i:s', time() - 25 * 3600)));
});

test('safe URLs (no javascript:, svg, http, ../)', function () {
    ok(MedexRules::isSafeImageOrDocUrl('/uploads/products/a.png'));
    ok(MedexRules::isSafeImageOrDocUrl('https://example.com/a.jpg'));
    ok(MedexRules::isSafeImageOrDocUrl('data:application/pdf;base64,AAAA'));
    ok(!MedexRules::isSafeImageOrDocUrl('javascript:alert(1)'));
    ok(!MedexRules::isSafeImageOrDocUrl('data:image/svg+xml;base64,AAAA'));
    ok(!MedexRules::isSafeImageOrDocUrl('http://example.com/a.jpg'));
    ok(!MedexRules::isSafeImageOrDocUrl('/uploads/../etc/passwd'));
});

test('coordinates and hours', function () {
    ok(MedexRules::validateOlongapoCoordinates(14.8315, 120.2835)->valid);
    ok(!MedexRules::validateOlongapoCoordinates(14.5995, 120.9842)->valid, 'Manila is outside');
    ok(!MedexRules::validateOperatingHoursRange('20:00', '08:00', false)->valid);
    ok(MedexRules::validateOperatingHoursRange('xx', 'yy', true)->valid, 'closed day skips checks');
});

test('landmark / street / shop name', function () {
    eq(null, InputRules::checkLandmark('Near SM City Olongapo'));
    ok(InputRules::checkLandmark('www.site.com') !== null);
    ok(InputRules::checkLandmark('call 09171234567') !== null);
    ok(InputRules::checkShopName('Botika <script>') !== null);
    eq(null, InputRules::checkShopName("Gordon Family Pharmacy"));
});

// ---------------------------------------------------------------- workflows
test('order status: who may move an order', function () {
    ok(WorkflowRules::canTransitionOrderStatus('placed', 'cancelled', 'resident')->valid);
    ok(!WorkflowRules::canTransitionOrderStatus('preparing', 'cancelled', 'resident')->valid);
    ok(!WorkflowRules::canTransitionOrderStatus('awaiting_prescription_review', 'preparing', 'merchant', ['prescriptionStatus' => 'pending_review'])->valid);
    ok(WorkflowRules::canTransitionOrderStatus('ready_for_pickup', 'out_for_delivery', 'rider', ['isAssignedRider' => true])->valid);
    ok(!WorkflowRules::canTransitionOrderStatus('ready_for_pickup', 'out_for_delivery', 'rider')->valid);
    ok(!WorkflowRules::canTransitionOrderStatus('delivered', 'placed', 'admin')->valid, 'terminal');
    ok(WorkflowRules::canTransitionOrderStatus('placed', 'preparing', 'delivery_manager', ['canManageDispatch' => true])->valid);
});

test('report status rules', function () {
    ok(WorkflowRules::validateReportStatusTransition('open', 'acknowledged', 'merchant', ['isStoreOwner' => true])->valid);
    ok(!WorkflowRules::validateReportStatusTransition('escalated', 'resolved', 'merchant', ['isStoreOwner' => true])->valid);
    ok(WorkflowRules::validateReportStatusTransition('escalated', 'resolved', 'customer_service')->valid);
    ok(!WorkflowRules::validateReportStatusTransition('open', 'resolved', 'resident')->valid);
});

test('return / refund state machine', function () {
    ok(WorkflowRules::canTransitionReturnRefundStatus('requested', 'store_approved', 'merchant'));
    ok(!WorkflowRules::canTransitionReturnRefundStatus('requested', 'refunded', 'merchant'), 'refund is never instant');
    ok(WorkflowRules::canTransitionReturnRefundStatus('store_rejected', 'escalated', 'resident'));
    ok(WorkflowRules::canTransitionReturnRefundStatus('escalated', 'cs_resolved', 'customer_service'));
    ok(WorkflowRules::canTransitionReturnRefundStatus('cs_resolved', 'refunded', 'merchant'));
    ok(!WorkflowRules::canTransitionReturnRefundStatus('refunded', 'cs_dismissed', 'admin'));
});

// ---------------------------------------------------------------- coupons & returns
$coupon = CouponRules::fromRow([
    'coupon_id' => 7, 'code' => 'WELCOME50', 'discount_type' => 'percentage', 'discount_value' => 10,
    'max_discount_amount' => 50, 'min_purchase_amount' => 100, 'usage_limit_total' => 10, 'usage_limit_per_user' => 1,
    'times_used' => 0, 'starts_at' => '2020-01-01 00:00:00', 'expires_at' => '2099-01-01 00:00:00', 'is_active' => 1,
    'target_segment' => 'new_customer', 'applicable_merchant_ids' => '[11]', 'applicable_product_ids' => '[]', 'eligible_resident_ids' => null,
]);
test('coupon discount (server-side math)', function () use ($coupon) {
    $r = CouponRules::validateAndCalculateDiscount($coupon, 44, 11, [['product_id' => 1, 'quantity' => 2, 'unit_price' => 320.0]], 640.0, null, 0, 0);
    ok($r['valid']);
    eq(50.0, $r['discountAmount'], '10% of 640 capped at 50');
    eq(590.0, $r['finalDiscountedSubtotal']);
});
test('coupon refusals', function () use ($coupon) {
    eq('This promo is exclusive to first-time MedEx customers.', CouponRules::validateAndCalculateDiscount($coupon, 44, 11, [['product_id' => 1, 'quantity' => 1, 'unit_price' => 200.0]], 200.0, null, 3, 0)['reason']);
    eq('This coupon is not valid for the selected pharmacy store.', CouponRules::validateAndCalculateDiscount($coupon, 44, 12, [['product_id' => 1, 'quantity' => 1, 'unit_price' => 200.0]], 200.0, null, 0, 0)['reason']);
    eq('Minimum spend of ₱100.00 is required.', CouponRules::validateAndCalculateDiscount($coupon, 44, 11, [['product_id' => 1, 'quantity' => 1, 'unit_price' => 50.0]], 50.0, null, 0, 0)['reason']);
    ok(!CouponRules::canCustomerClaim($coupon, 44, [['coupon_id' => 7, 'resident_id' => 44, 'status' => 'claimed']], 0)->valid, 'already claimed');
});
test('return items rebuilt from the order lines', function () {
    $lines = [['order_item_id' => 1, 'product_id' => 5, 'product_name' => 'Losartan', 'unit_price' => 320.0, 'quantity' => 2]];
    $ok = CouponRules::buildReturnItems($lines, [['order_item_id' => 1, 'quantity' => 1]]);
    ok($ok['ok'] && $ok['amount'] === 320.0);
    $tooMany = CouponRules::buildReturnItems($lines, [['order_item_id' => 1, 'quantity' => 3]]);
    ok(!$tooMany['ok']);
    ok(!CouponRules::validateReturnPhotos([])['ok']);
    ok(CouponRules::validateReturnPhotos(['data:image/png;base64,iVBORw0KGgo='])['ok']);
    ok(preg_match('/^RET-\d{6}-[A-Z2-9]{5}$/', CouponRules::buildReturnRefCode()) === 1);
});

// ---------------------------------------------------------------- RBAC & auth
test('RBAC permissions and overrides', function () {
    ok(Rbac::hasPermission('admin', 'approved', 'anything'));
    ok(Rbac::hasPermission('coupon_handler', 'approved', 'coupons:create'));
    ok(!Rbac::hasPermission('coupon_handler', 'pending', 'coupons:create'), 'unapproved staff');
    ok(!Rbac::hasPermission('coupon_handler', 'approved', 'coupons:create', [], ['coupons:create']), 'revoked');
    ok(Rbac::hasPermission('inventory_manager', 'approved', 'coupons:read_all', ['coupons:read_all']), 'granted');
    ok(!Rbac::hasPermission('resident', 'suspended', 'orders:place'));
    ok(Rbac::canAdminCreateRole('admin', 'approved', 'customer_service'));
    ok(!Rbac::canAdminCreateRole('admin', 'approved', 'admin'));
    ok(!Rbac::canRegisterPublicly('admin'));
});

test('password_hash / password_verify', function () {
    $h = new PasswordHasher();
    $hash = $h->hash('MedExDemo!2026');
    ok(str_starts_with($hash, '$2y$'), 'bcrypt');
    ok($h->verify('MedExDemo!2026', $hash));
    ok(!$h->verify('wrong', $hash));
    ok(!$h->verify('MedExDemo!2026', 'scrypt:abc:def'), 'old Node hashes are rejected');
});

test('demo data hash matches the documented demo password', function () {
    $sql = (string) file_get_contents(MEDEX_PROJECT_ROOT . '/database/medex_sample_data.sql');
    ok(preg_match("/SET @pw = '([^']+)'/", $sql, $m) === 1);
    ok(password_verify('MedExDemo!2026', $m[1]));
});

// ---------------------------------------------------------------- PayMongo
test('PayMongo webhook signature', function () {
    $body = '{"data":{"id":"evt_1"}}';
    $sig = hash_hmac('sha256', "1700000000.{$body}", 'whsk_test');
    eq(null, PayMongoService::verifyWebhookSignature($body, "t=1700000000,te={$sig},li=", 'whsk_test', false));
    ok(PayMongoService::verifyWebhookSignature($body, "t=1700000000,te=" . str_repeat('0', 64), 'whsk_test', false) !== null);
    ok(PayMongoService::verifyWebhookSignature($body, null, 'whsk_test', false) !== null);
});
test('PayMongo payload and outcomes', function () {
    $p = PayMongoService::buildCheckoutPayload([
        'orderId' => 9, 'orderCode' => 'MDX-9', 'idempotencyKey' => 'k', 'deliveryFee' => 45.0,
        'items' => [['name' => 'Ibuprofen', 'quantity' => 2, 'unitPrice' => 110.0]],
        'merchantName' => 'Botika', 'customerName' => 'Juan', 'customerEmail' => null, 'customerPhone' => '+639171234567',
    ], 'https://medex.example/');
    eq(11000, $p['data']['attributes']['line_items'][0]['amount'], 'centavos');
    eq(4500, $p['data']['attributes']['line_items'][1]['amount'], 'delivery fee line');
    eq(['gcash'], $p['data']['attributes']['payment_method_types']);
    $paid = PayMongoService::extractWebhookOutcome(['data' => ['attributes' => ['type' => 'checkout_session.payment.paid', 'data' => ['id' => 'cs_1', 'attributes' => ['metadata' => ['order_id' => '9'], 'payments' => [['id' => 'pay_1']]]]]]]);
    eq('paid', $paid['status']);
    eq(9, $paid['orderId']);
    eq('PM-pay_1', $paid['gatewayReference']);
    eq('paid', PayMongoService::mapSessionStatus(['data' => ['id' => 'cs_1', 'attributes' => ['payments' => [['id' => 'p', 'attributes' => ['status' => 'paid']]]]]])['status']);
    ok(PayMongoService::checkoutEligibility(true, 'pending_review', 100.0) !== null, 'Rx must be approved first');
});

// ---------------------------------------------------------------- framework pieces
test('router matches parameters', function () {
    $r = new Router();
    $r->post('/api/orders/{id}/cancel', ['X', 'cancel']);
    $m = $r->match('POST', '/api/orders/42/cancel');
    eq(['id' => '42'], $m['params']);
    try {
        $r->match('GET', '/api/orders/42/cancel');
        throw new RuntimeException('should 404');
    } catch (MedEx\Exceptions\HttpException $e) {
        eq(404, $e->status());
    }
});

test('upload service: types, size, and no path tricks', function () {
    $dir = sys_get_temp_dir() . '/medex-test-' . bin2hex(random_bytes(3));
    $u = new UploadService($dir);
    $png = 'data:image/png;base64,' . base64_encode("\x89PNG\r\n\x1a\nfake");
    $path = $u->saveDataUrl(UploadService::KIND_PRODUCT, 'm11', $png);
    ok(str_starts_with($path, '/uploads/products/m11-'));
    ok($u->existingFile(UploadService::KIND_PRODUCT, basename($path)) !== null);
    eq(null, $u->existingFile(UploadService::KIND_PRODUCT, '../../bootstrap.php'));
    $rx = $u->saveDataUrl(UploadService::KIND_PRESCRIPTION, 'u2', 'data:application/pdf;base64,' . base64_encode('%PDF'));
    ok(str_starts_with($rx, '/api/uploads/prescriptions/'), 'prescriptions are private');
    try {
        $u->saveDataUrl(UploadService::KIND_PRODUCT, 'x', 'data:image/svg+xml;base64,' . base64_encode('<svg/>'));
        throw new RuntimeException('svg accepted');
    } catch (MedEx\Exceptions\HttpException $e) {
        eq(400, $e->status());
    }
});

test('JS-style value conversion', function () {
    eq('', Val::str(null));
    eq('abc', Val::str('  abc '));
    ok(is_nan(Val::num('abc')));
    eq(0.0, Val::num(''));
    eq(5, Val::int('5'));
    ok(Val::bool('0'), "'0' is truthy like in JS");
    ok(!Val::bool(0));
    eq([1, 2], Val::numberList('[1,"2","x"]'));
});

test('IN() placeholders and UTC date conversion', function () {
    eq('?, ?, ?', Database::inPlaceholders([1, 2, 3]));
    eq('NULL', Database::inPlaceholders([]));
    eq('2026-12-06 13:00:00', Database::toDateTime('2026-12-06T21:00:00+08:00'));
    eq(null, Database::toDateTime('not a date'));
});

test('API without a database answers JSON errors, not crashes', function () {
    $app = App::create(new Container(new Database(null)));
    $res = $app->handle(new Request('GET', '/api/state', [], [], [], '', '127.0.0.1'));
    eq(503, $res->status());
    eq(false, $res->data()['ok']);
    $res = $app->handle(new Request('POST', '/api/addresses', [], [], ['street' => str_repeat('a', 151)], '', '127.0.0.1'));
    eq(400, $res->status(), 'field rules run before controllers');
    $res = $app->handle(new Request('GET', '/api/health', [], [], [], '', '127.0.0.1'));
    eq(200, $res->status());
    eq('mysql', $res->data()['databaseEngine']);
});

test('every route points to an existing controller method', function () {
    $app = App::create(new Container(new Database(null)));
    $routesFile = require MEDEX_BACKEND_ROOT . '/routes.php';
    $collector = new class () {
        public array $handlers = [];
    };
    $r = new Router();
    $routesFile($r);
    foreach ($r->list() as $line) {
        [$method, $path] = explode(' ', $line, 2);
        $probe = (string) preg_replace('/\{\w+\}/', '1', $path);
        $handler = $r->match($method, $probe)['handler'];
        ok(method_exists($handler[0], $handler[1]), "{$line} -> {$handler[0]}::{$handler[1]} missing");
    }
    eq(77, count($r->list()));
});

// ---------------------------------------------------------------- report
echo "\nMedEx PHP backend tests: {$passed} passed, " . count($failed) . " failed\n";
foreach ($failed as $f) {
    echo "  ✗ {$f}\n";
}
exit($failed === [] ? 0 : 1);
