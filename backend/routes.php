<?php

declare(strict_types=1);

/**
 * Every API endpoint, grouped by MedEx module.
 * Same URLs and JSON as the old Node/Express server, so the React app works unchanged.
 */

use MedEx\Controllers\AdminController;
use MedEx\Controllers\AlertController;
use MedEx\Controllers\AuthController;
use MedEx\Controllers\CouponController;
use MedEx\Controllers\DeliveryController;
use MedEx\Controllers\DeliveryManagementController;
use MedEx\Controllers\EmergencyController;
use MedEx\Controllers\HealthController;
use MedEx\Controllers\NotificationController;
use MedEx\Controllers\OrderController;
use MedEx\Controllers\PaymentController;
use MedEx\Controllers\ProductController;
use MedEx\Controllers\ProfileController;
use MedEx\Controllers\RealtimeController;
use MedEx\Controllers\ReportController;
use MedEx\Controllers\ReturnController;
use MedEx\Controllers\ReviewController;
use MedEx\Controllers\RiderController;
use MedEx\Controllers\StateController;
use MedEx\Controllers\StoreController;
use MedEx\Controllers\UploadController;
use MedEx\Http\Router;

return static function (Router $r): void {
    // System
    $r->get('/api/health', [HealthController::class, 'show']);
    $r->get('/api/realtime/poll', [RealtimeController::class, 'poll']);
    $r->get('/api/state', [StateController::class, 'full']);
    $r->get('/api/state/inventory', [StateController::class, 'inventory']);

    // Module 1 — User: accounts, profile, addresses, household, emergency contacts
    $r->get('/api/auth/bootstrap-status', [AuthController::class, 'bootstrapStatus']);
    $r->post('/api/auth/claim-admin', [AuthController::class, 'claimAdmin']);
    $r->post('/api/auth/register', [AuthController::class, 'register']);
    $r->post('/api/auth/login', [AuthController::class, 'login']);
    $r->post('/api/auth/logout', [AuthController::class, 'logout']);
    $r->put('/api/users/me/profile', [ProfileController::class, 'updateProfile']);
    $r->post('/api/addresses', [ProfileController::class, 'createAddress']);
    $r->put('/api/addresses/{id}', [ProfileController::class, 'updateAddress']);
    $r->delete('/api/addresses/{id}', [ProfileController::class, 'deleteAddress']);
    $r->post('/api/addresses/{id}/primary', [ProfileController::class, 'makePrimaryAddress']);
    $r->put('/api/household-flags', [ProfileController::class, 'updateHouseholdFlags']);
    $r->post('/api/emergency-contacts', [ProfileController::class, 'createEmergencyContact']);
    $r->put('/api/emergency-contacts/{id}', [ProfileController::class, 'updateEmergencyContact']);
    $r->delete('/api/emergency-contacts/{id}', [ProfileController::class, 'deleteEmergencyContact']);

    // Module 1 — Orders, prescriptions, payments (GCash / COD)
    $r->post('/api/orders', [OrderController::class, 'place']);
    $r->post('/api/orders/{id}/cancel', [OrderController::class, 'cancel']);
    $r->post('/api/orders/{id}/return-failed', [OrderController::class, 'returnFailedDelivery']);
    $r->patch('/api/orders/{id}/status', [OrderController::class, 'updateStatus']);
    $r->post('/api/orders/{id}/prescription/review', [OrderController::class, 'reviewPrescription']);
    $r->put('/api/orders/{id}/prescription', [OrderController::class, 'reuploadPrescription']);
    $r->patch('/api/orders/{id}/payment', [PaymentController::class, 'updateOrderPayment']);
    $r->post('/api/payments/gcash/checkout', [PaymentController::class, 'checkout']);
    $r->post('/api/payments/gcash/sandbox-authorize', [PaymentController::class, 'sandboxAuthorize']);
    $r->get('/api/payments/gcash/status/{sessionId}', [PaymentController::class, 'status']);
    $r->post('/api/webhooks/paymongo', [PaymentController::class, 'webhook']);

    // Module 1 — Emergency trigger (911)
    $r->post('/api/alerts', [AlertController::class, 'create']);
    $r->patch('/api/alerts/{id}', [AlertController::class, 'update']);
    $r->post('/api/alerts/{id}/verify', [AlertController::class, 'verify']);
    $r->post('/api/emergency/dispatch-log', [EmergencyController::class, 'log']);
    $r->get('/api/emergency/dispatch-log', [EmergencyController::class, 'index']);

    // Module 1 — Feedback: ratings and reviews
    $r->post('/api/ratings/delivery', [ReviewController::class, 'rateDelivery']);
    $r->post('/api/reviews/pharmacy', [ReviewController::class, 'createPharmacyReview']);
    $r->put('/api/reviews/pharmacy/{id}', [ReviewController::class, 'updatePharmacyReview']);

    // Module 2 — Store / Module 4 — Inventory
    $r->post('/api/merchants/profile', [StoreController::class, 'saveProfile']);
    $r->patch('/api/merchants/{id}/flags', [StoreController::class, 'updateFlags']);
    $r->put('/api/merchants/{id}/hours', [StoreController::class, 'updateHours']);
    $r->post('/api/products', [ProductController::class, 'create']);
    $r->put('/api/products/{id}', [ProductController::class, 'update']);
    $r->delete('/api/products/{id}', [ProductController::class, 'archive']);
    $r->post('/api/products/{id}/restore', [ProductController::class, 'restore']);

    // Module 3 — Return and Refund
    $r->post('/api/returns', [ReturnController::class, 'create']);
    $r->patch('/api/returns/{id}/merchant-respond', [ReturnController::class, 'merchantRespond']);
    $r->post('/api/returns/{id}/escalate', [ReturnController::class, 'escalate']);
    $r->patch('/api/returns/{id}/cs-resolve', [ReturnController::class, 'csResolve']);

    // Module 5 — Rider
    $r->post('/api/riders/profile', [RiderController::class, 'saveProfile']);
    $r->patch('/api/riders/me/online', [RiderController::class, 'setOnline']);
    $r->patch('/api/riders/{id}/vehicle', [RiderController::class, 'updateVehicle']);
    $r->post('/api/riders/earnings', [RiderController::class, 'upsertEarning']);

    // Module 6 — Delivery
    $r->post('/api/deliveries/{deliveryId}/claim', [DeliveryController::class, 'claim']);
    $r->put('/api/orders/{id}/delivery', [DeliveryController::class, 'upsert']);
    $r->post('/api/orders/{id}/delivery/verify-code', [DeliveryController::class, 'verifyCode']);
    $r->post('/api/delivery-management/deliveries/{orderId}/assign', [DeliveryManagementController::class, 'assignRider']);
    $r->patch('/api/delivery-management/riders/{riderId}/operational-status', [DeliveryManagementController::class, 'setRiderStatus']);

    // Module 7 — Coupons Handler
    $r->post('/api/coupons', [CouponController::class, 'create']);
    $r->put('/api/coupons/{id}', [CouponController::class, 'update']);
    $r->delete('/api/coupons/{id}', [CouponController::class, 'delete']);
    $r->post('/api/coupons/claim', [CouponController::class, 'claim']);
    $r->post('/api/coupons/validate', [CouponController::class, 'validate']);

    // Module 8 — Customer Service: reports / complaints, notifications
    $r->post('/api/reports', [ReportController::class, 'create']);
    $r->patch('/api/reports/{id}/status', [ReportController::class, 'updateStatus']);
    $r->patch('/api/reports/{id}/priority', [ReportController::class, 'setPriority']);
    $r->post('/api/reports/{id}/escalate', [ReportController::class, 'escalate']);
    $r->post('/api/notifications/read-all', [NotificationController::class, 'readAll']);
    $r->post('/api/notifications/notify-admins', [NotificationController::class, 'notifyAdmins']);

    // Module 9 — Admin
    $r->patch('/api/admin/users/{id}/status', [AdminController::class, 'setUserStatus']);
    $r->patch('/api/admin/users/{id}/role', [AdminController::class, 'setUserRole']);
    $r->post('/api/admin/internal-accounts', [AdminController::class, 'createInternalAccount']);
    $r->patch('/api/admin/internal-accounts/{id}/permissions', [AdminController::class, 'setPermissions']);
    $r->post('/api/admin/barangays', [AdminController::class, 'createBarangay']);

    // Files (private documents need a signed-in, authorized user)
    $r->get('/uploads/products/{fileName}', [UploadController::class, 'productImage']);
    $r->get('/api/uploads/prescriptions/{fileName}', [UploadController::class, 'prescription']);
    $r->get('/api/uploads/merchant-docs/{fileName}', [UploadController::class, 'merchantDocument']);
    $r->get('/api/uploads/rider-docs/{fileName}', [UploadController::class, 'riderDocument']);
};
