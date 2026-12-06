<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Support\Val;

/**
 * Module 1 (Feedback feature) / Module 8 (Customer Service): rider ratings and pharmacy reviews.
 * Only the customer of a delivered order can rate it. Customer Service can hide reviews.
 */
final class ReviewController extends Controller
{
    /** POST /api/ratings/delivery — rate the rider of a delivered order (1–5 stars). */
    public function rateDelivery(Request $request): Response
    {
        $user = $this->requireUser($request);
        $r = $request->body();
        $orderId = $this->validOrderId($r);
        $stars = Val::numOrNan($r, 'stars');
        $comment = Val::raw($r['comment'] ?? '');
        $check = MedexRules::validateRiderRatingInput($stars, $comment);
        if (!$check->valid) {
            $this->fail(400, $check->error ?? 'Invalid rider rating.');
        }
        $tags = $this->tags($r['tags'] ?? null);

        $ord = $this->db->selectOne('SELECT resident_id, status FROM orders WHERE order_id = ? LIMIT 1', [$orderId]);
        if (!$user->isApprovedAdmin() && ($ord === null || (int) $ord['resident_id'] !== $user->userId || $ord['status'] !== 'delivered')) {
            $this->fail(403, 'Only delivered orders can be rated by the ordering resident.');
        }
        $deliv = $this->db->selectOne('SELECT delivery_id, rider_id, status FROM deliveries WHERE order_id = ? LIMIT 1', [$orderId]);
        if ($deliv === null || empty($deliv['rider_id']) || $deliv['status'] !== 'delivered') {
            $this->fail(400, 'Delivered courier record not found for order.');
        }
        $riderId = (int) $deliv['rider_id'];

        $this->db->execute(
            'INSERT INTO delivery_ratings (delivery_id, order_id, resident_id, rider_id, stars, tags, comment, is_anonymous, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE stars = VALUES(stars), tags = VALUES(tags), comment = VALUES(comment), is_anonymous = VALUES(is_anonymous)',
            [
                (int) $deliv['delivery_id'], $orderId, $user->userId, $riderId,
                (int) min(5, max(1, round($stars))),
                json_encode($tags, JSON_UNESCAPED_UNICODE),
                mb_substr(trim($comment), 0, 500),
                Val::bool($r['is_anonymous'] ?? null) ? 1 : 0,
                Database::toDateTime($r['created_at'] ?? null) ?? Database::now(),
            ]
        );
        // Keep the rider's average rating up to date.
        $this->db->execute(
            'UPDATE rider_profiles SET rating = COALESCE((SELECT ROUND(AVG(stars), 2) FROM delivery_ratings WHERE rider_id = ?), 5.00) WHERE user_id = ?',
            [$riderId, $riderId]
        );
        $this->realtime->sync('full');
        return $this->ok();
    }

    /** POST /api/reviews/pharmacy — review the pharmacy of a delivered order. */
    public function createPharmacyReview(Request $request): Response
    {
        $user = $this->requireUser($request);
        $rev = $request->body();
        $orderId = $this->validOrderId($rev);
        $rating = Val::numOrNan($rev, 'rating');
        $tags = $this->tags($rev['tags'] ?? null);
        $comment = Val::raw($rev['comment'] ?? '');
        $check = MedexRules::validateStoreReviewInput($rating, $tags, $comment);
        if (!$check->valid) {
            $this->fail(400, $check->error ?? 'Invalid pharmacy review.');
        }

        $ord = $this->db->selectOne('SELECT resident_id, merchant_id, status FROM orders WHERE order_id = ? LIMIT 1', [$orderId]);
        if (!$user->isApprovedAdmin() && ($ord === null || (int) $ord['resident_id'] !== $user->userId || $ord['status'] !== 'delivered')) {
            $this->fail(403, 'Only delivered orders can be reviewed by the ordering resident.');
        }
        $now = Database::now();
        $this->db->execute(
            "INSERT INTO pharmacy_reviews (order_id, resident_id, merchant_id, rating, tags, comment, is_anonymous, status, idempotency_key, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, 'visible', ?, ?, ?)
             ON DUPLICATE KEY UPDATE rating = VALUES(rating), tags = VALUES(tags), comment = VALUES(comment), is_anonymous = VALUES(is_anonymous), updated_at = VALUES(updated_at)",
            [
                $orderId,
                $ord !== null ? (int) $ord['resident_id'] : $user->userId,
                (int) ($ord['merchant_id'] ?? Val::int($rev['merchant_id'] ?? null)),
                (int) min(5, max(1, round($rating))),
                json_encode($tags, JSON_UNESCAPED_UNICODE),
                mb_substr(trim($comment), 0, 500),
                Val::bool($rev['is_anonymous'] ?? null) ? 1 : 0,
                substr(Val::str($rev['idempotency_key'] ?? '') ?: 'rev-' . $orderId . '-' . (int) (microtime(true) * 1000), 0, 100),
                $now,
                $now,
            ]
        );
        $saved = $this->db->selectOne('SELECT * FROM pharmacy_reviews WHERE order_id = ? LIMIT 1', [$orderId]);
        $this->realtime->sync('full');
        return $this->ok(['review' => $saved], 201);
    }

    /**
     * PUT /api/reviews/pharmacy/{id}
     *  - Customer Service / Admin: hide or show (moderation)
     *  - Pharmacy: post a reply
     *  - Customer: edit within 24 hours
     */
    public function updatePharmacyReview(Request $request): Response
    {
        $user = $this->requireUser($request);
        $reviewId = $request->intParam('id');
        if ($reviewId <= 0) {
            $this->fail(400, 'Invalid review ID.');
        }
        $rev = $request->body();
        $existing = $this->db->selectOne('SELECT resident_id, merchant_id, status, created_at FROM pharmacy_reviews WHERE review_id = ? LIMIT 1', [$reviewId]);
        if ($existing === null) {
            $this->fail(404, 'Review not found.');
        }
        $canModerate = $user->isApprovedAdmin() || $user->can('feedback:moderate');
        $isResidentOwner = (int) $existing['resident_id'] === $user->userId;
        $isStoreOwner = (int) $existing['merchant_id'] === $user->userId && $user->isApproved();
        if (!$canModerate && !$isResidentOwner && !$isStoreOwner) {
            $this->fail(403, 'Not authorized.');
        }
        $now = Database::now();

        if ($canModerate) {
            $status = ($rev['status'] ?? null) === 'hidden' ? 'hidden' : 'visible';
            $this->db->execute(
                'UPDATE pharmacy_reviews SET status = ?, moderation_reason = ?, moderated_by = ?, moderated_at = ?, updated_at = ? WHERE review_id = ?',
                [
                    $status,
                    Val::bool($rev['moderation_reason'] ?? null) ? mb_substr((string) $rev['moderation_reason'], 0, 300) : null,
                    $status === 'hidden' ? $user->userId : null,
                    $status === 'hidden' ? $now : null,
                    $now,
                    $reviewId,
                ]
            );
        } elseif ($isStoreOwner && !$isResidentOwner) {
            $reply = Val::str($rev['merchant_reply'] ?? '');
            $check = MedexRules::validateCommentPrivacy($reply, 500);
            if (!$check->valid) {
                $this->fail(400, $check->error ?? 'Invalid pharmacy reply.');
            }
            $this->db->execute('UPDATE pharmacy_reviews SET merchant_reply = ?, replied_at = ?, updated_at = ? WHERE review_id = ?', [$reply, $now, $now, $reviewId]);
        } else {
            if ($existing['status'] === 'hidden') {
                $this->fail(403, 'Hidden reviews cannot be edited.');
            }
            if (!MedexRules::canEditPharmacyReview((string) $existing['created_at'])) {
                $this->fail(400, 'Reviews can only be edited within 24 hours of posting.');
            }
            $rating = Val::numOrNan($rev, 'rating');
            $tags = $this->tags($rev['tags'] ?? null);
            $comment = Val::raw($rev['comment'] ?? '');
            $check = MedexRules::validateStoreReviewInput($rating, $tags, $comment);
            if (!$check->valid) {
                $this->fail(400, $check->error ?? 'Invalid review input.');
            }
            $this->db->execute(
                'UPDATE pharmacy_reviews SET rating = ?, tags = ?, comment = ?, is_anonymous = ?, updated_at = ? WHERE review_id = ?',
                [(int) min(5, max(1, round($rating))), json_encode($tags, JSON_UNESCAPED_UNICODE), mb_substr(trim($comment), 0, 500), Val::bool($rev['is_anonymous'] ?? null) ? 1 : 0, $now, $reviewId]
            );
        }

        $saved = $this->db->selectOne('SELECT * FROM pharmacy_reviews WHERE review_id = ? LIMIT 1', [$reviewId]);
        $this->realtime->sync('full');
        return $this->ok(['review' => $saved]);
    }

    private function validOrderId(array $body): int
    {
        $n = Val::num($body['order_id'] ?? null);
        if (!Val::isInteger($n) || $n <= 0) {
            $this->fail(400, 'Valid order ID is required.');
        }
        return (int) $n;
    }

    /** Up to 10 tags of up to 60 characters each. */
    private function tags(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        return array_slice(array_map(fn ($t) => mb_substr(is_scalar($t) ? (string) $t : '', 0, 60), array_values($raw)), 0, 10);
    }
}
