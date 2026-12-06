<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Auth\AuthUser;
use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;

/**
 * Loads the data each screen needs, filtered by role so nobody receives rows they
 * are not allowed to see (e.g. a customer only gets their own orders and addresses;
 * store documents and delivery PINs are hidden from everyone but the owner/Admin).
 */
final class StateController extends Controller
{
    /** Columns of merchant_profiles that are public; documents only for the owner. */
    private const PUBLIC_MERCHANT_SELECT = "SELECT mp.merchant_id, mp.user_id, mp.shop_name, mp.shop_address_id, mp.is_pharmacist,
            mp.pharmacist_name, mp.pharmacist_license_no, mp.is_24_hours, mp.is_temporarily_closed,
            mp.contact_no, mp.documents_verified_at, mp.documents_verified_by,
            CASE WHEN mp.user_id = ? THEN mp.business_permit_name ELSE NULL END AS business_permit_name,
            CASE WHEN mp.user_id = ? THEN mp.business_permit_url ELSE NULL END AS business_permit_url,
            CASE WHEN mp.user_id = ? THEN mp.government_id_name ELSE NULL END AS government_id_name,
            CASE WHEN mp.user_id = ? THEN mp.government_id_url ELSE NULL END AS government_id_url
        FROM merchant_profiles mp
        JOIN users u ON u.user_id = mp.user_id
        WHERE u.status = 'approved' OR mp.user_id = ?
        ORDER BY mp.merchant_id ASC";

    /** GET /api/state/inventory — fast refresh of stores, hours, products and store addresses. */
    public function inventory(Request $request): Response
    {
        $this->requireDatabase();
        $user = $this->optionalUser($request);
        $isAdmin = $user?->isApprovedAdmin() ?? false;
        $uid = $user?->userId ?? -1;
        $allStores = $isAdmin || $this->can($user, 'stores:read_all', 'inventory:read_oversight', 'deliveries:read_all');

        return $this->ok([
            'merchants' => $this->merchants($allStores, $uid),
            'merchantHours' => $this->merchantHours($allStores, $uid),
            'products' => $this->products($isAdmin || $this->can($user, 'products:read_all'), $uid),
            'addresses' => ($isAdmin || $this->can($user, 'deliveries:read_all'))
                ? $this->db->select('SELECT * FROM addresses ORDER BY address_id ASC')
                : $this->ownAndStoreAddresses($uid),
            'users' => $isAdmin
                ? $this->db->select('SELECT ' . self::SAFE_USER_COLS . ' FROM users ORDER BY user_id ASC')
                : ($user ? $this->db->select('SELECT ' . self::SAFE_USER_COLS . ' FROM users WHERE user_id = ? ORDER BY user_id ASC', [$uid]) : []),
        ]);
    }

    /** GET /api/state — everything the signed-in user may see (or the public catalog for guests). */
    public function full(Request $request): Response
    {
        $this->requireDatabase();
        $this->container->reportEscalation()->runIfDue();

        $user = $this->optionalUser($request);
        $isAdmin = $user?->isApprovedAdmin() ?? false;
        $uid = $user?->userId ?? -1;

        $canSeeAllStores = $isAdmin || $this->can($user, 'stores:read_all', 'inventory:read_oversight', 'deliveries:read_all', 'feedback:read_all');
        $canSeeAllProducts = $isAdmin || $this->can($user, 'products:read_all');
        $canSeeDeliveries = $isAdmin || $this->can($user, 'deliveries:read_all');
        $canSeeRiders = $isAdmin || $this->can($user, 'riders:read_all');
        $canSeeAllCoupons = $isAdmin || $this->can($user, 'coupons:read_all');
        $canSeeRedemptions = $isAdmin || $this->can($user, 'coupons:view_redemptions');
        $canSeeInvHistory = $isAdmin || $this->can($user, 'inventory:read_history');
        $canSeeAllFeedback = $isAdmin || $this->can($user, 'feedback:read_all', 'complaints:manage_cs');
        $canSeeReturnsOversight = $isAdmin || $this->can($user, 'returns:read_oversight', 'returns:resolve_dispute');
        $isApprovedRider = $user !== null && $user->role === 'rider' && $user->isApproved();
        $isApprovedMerchant = $user !== null && $user->role === 'merchant' && $user->isApproved();

        $public = [
            'barangays' => $this->db->select('SELECT * FROM barangays ORDER BY barangay_id ASC'),
            'categories' => $this->db->select('SELECT * FROM product_categories ORDER BY category_id ASC'),
            'feedbackCategories' => $this->db->select('SELECT * FROM feedback_categories ORDER BY category_id ASC'),
            'merchants' => $this->merchants($canSeeAllStores, $uid),
            'merchantHours' => $this->merchantHours($canSeeAllStores, $uid),
            'products' => $this->products($canSeeAllProducts, $uid),
            'addresses' => $this->addressesFor($canSeeDeliveries, $isApprovedRider, $uid),
            'pharmacyReviews' => $this->pharmacyReviews($canSeeAllFeedback),
            'deliveryRatings' => $this->db->select('SELECT * FROM public_delivery_ratings ORDER BY created_at DESC'),
            'coupons' => $canSeeAllCoupons
                ? $this->db->select('SELECT * FROM coupons ORDER BY created_at DESC')
                : $this->db->select('SELECT * FROM coupons WHERE is_active = 1 AND expires_at >= ? ORDER BY created_at DESC', [Database::now()]),
        ];

        if ($user === null) {
            $empty = array_fill_keys([
                'customerCoupons', 'couponRedemptions', 'inventoryMovements', 'returnRequests', 'users',
                'householdFlags', 'emergencyContacts', 'alerts', 'alertVerifications', 'riderProfiles', 'orders',
                'orderItems', 'orderStatusHistory', 'prescriptions', 'payments', 'deliveries', 'riderEarnings',
                'problemReports', 'problemReportStatusHistory', 'notifications', 'auditLogs',
            ], []);
            return $this->ok(['currentAuthUserId' => null] + $public + $empty);
        }

        $canSeeStoreOwners = $canSeeAllStores || $canSeeRiders || $canSeeAllFeedback;
        $cols = self::SAFE_USER_COLS;

        $rawUsers = match (true) {
            $isAdmin => $this->db->select("SELECT {$cols} FROM users ORDER BY user_id ASC"),
            $canSeeRiders => $this->db->select("SELECT {$cols} FROM users WHERE user_id = ? OR role = 'rider' OR role = 'merchant' ORDER BY user_id ASC", [$uid]),
            $canSeeStoreOwners => $this->db->select("SELECT {$cols} FROM users WHERE user_id = ? OR role = 'merchant' ORDER BY user_id ASC", [$uid]),
            default => $this->db->select("SELECT {$cols} FROM users WHERE user_id = ?", [$uid]),
        };
        $overrideRows = $isAdmin
            ? $this->db->select('SELECT user_id, permission_code, effect FROM user_permission_overrides')
            : $this->db->select('SELECT user_id, permission_code, effect FROM user_permission_overrides WHERE user_id = ?', [$uid]);
        $overridesByUser = [];
        foreach ($overrideRows as $ov) {
            $overridesByUser[(int) $ov['user_id']][$ov['effect'] === 'grant' ? 'grant' : 'revoke'][] = (string) $ov['permission_code'];
        }
        $users = array_map(function (array $u) use ($overridesByUser) {
            $o = $overridesByUser[(int) $u['user_id']] ?? [];
            $u['permission_overrides'] = ['grant' => $o['grant'] ?? [], 'revoke' => $o['revoke'] ?? []];
            return $u;
        }, $rawUsers);

        $orders = match (true) {
            $canSeeDeliveries || $canSeeReturnsOversight || $canSeeAllFeedback => $this->db->select('SELECT * FROM orders ORDER BY placed_at DESC'),
            $isApprovedRider => $this->db->select(
                "SELECT DISTINCT o.* FROM orders o
                 LEFT JOIN deliveries d ON d.order_id = o.order_id
                 WHERE o.resident_id = ? OR (d.delivery_id IS NOT NULL AND (d.rider_id = ? OR d.status = 'requested'))
                 ORDER BY o.placed_at DESC",
                [$uid, $uid]
            ),
            $isApprovedMerchant => $this->db->select('SELECT * FROM orders WHERE resident_id = ? OR merchant_id = ? ORDER BY placed_at DESC', [$uid, $uid]),
            default => $this->db->select('SELECT * FROM orders WHERE resident_id = ? ORDER BY placed_at DESC', [$uid]),
        };

        $private = [
            'householdFlags' => match (true) {
                $isAdmin => $this->db->select('SELECT * FROM household_flags'),
                $user->can('complaints:manage_cs') => $this->db->select('SELECT * FROM household_flags WHERE user_id = ? OR user_id IN (SELECT DISTINCT user_id FROM problem_reports)', [$uid]),
                default => $this->db->select('SELECT * FROM household_flags WHERE user_id = ?', [$uid]),
            },
            'emergencyContacts' => $isAdmin
                ? $this->db->select('SELECT * FROM emergency_contacts ORDER BY contact_id ASC')
                : $this->db->select('SELECT * FROM emergency_contacts WHERE user_id = ? ORDER BY contact_id ASC', [$uid]),
            'alerts' => $isAdmin
                ? $this->db->select('SELECT * FROM emergency_alerts ORDER BY created_at DESC')
                : $this->db->select('SELECT * FROM emergency_alerts WHERE user_id = ? ORDER BY created_at DESC', [$uid]),
            'alertVerifications' => $isAdmin
                ? $this->db->select('SELECT * FROM alert_verifications')
                : $this->db->select('SELECT av.* FROM alert_verifications av JOIN emergency_alerts ea ON ea.alert_id = av.alert_id WHERE ea.user_id = ?', [$uid]),
            'riderProfiles' => match (true) {
                $canSeeRiders => $this->db->select('SELECT * FROM rider_profiles'),
                $isApprovedRider => $this->db->select('SELECT * FROM rider_profiles WHERE user_id = ?', [$uid]),
                default => [],
            },
            'riderEarnings' => $canSeeRiders
                ? $this->db->select('SELECT * FROM rider_earnings ORDER BY created_at DESC')
                : $this->db->select('SELECT * FROM rider_earnings WHERE rider_id = ? ORDER BY created_at DESC', [$uid]),
            'problemReports' => match (true) {
                $canSeeAllFeedback => $this->db->select('SELECT * FROM problem_reports ORDER BY created_at DESC'),
                $isApprovedMerchant => $this->db->select('SELECT * FROM problem_reports WHERE user_id = ? OR merchant_id = ? ORDER BY created_at DESC', [$uid, $uid]),
                default => $this->db->select('SELECT * FROM problem_reports WHERE user_id = ? ORDER BY created_at DESC', [$uid]),
            },
            'notifications' => $isAdmin
                ? $this->db->select('SELECT * FROM notifications ORDER BY created_at DESC LIMIT 200')
                : $this->db->select('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 100', [$uid]),
            'auditLogs' => $user->can('audit_logs:read')
                ? $this->db->select('SELECT * FROM audit_logs ORDER BY created_at DESC LIMIT 200')
                : [],
            'customerCoupons' => $canSeeAllCoupons
                ? $this->db->select('SELECT * FROM customer_coupons ORDER BY claimed_at DESC')
                : $this->db->select('SELECT * FROM customer_coupons WHERE resident_id = ? ORDER BY claimed_at DESC', [$uid]),
            'couponRedemptions' => $canSeeRedemptions
                ? $this->db->select('SELECT * FROM coupon_redemptions ORDER BY created_at DESC LIMIT 300')
                : [],
            'inventoryMovements' => match (true) {
                $canSeeInvHistory => $this->db->select('SELECT * FROM inventory_movements ORDER BY created_at DESC LIMIT 300'),
                $isApprovedMerchant => $this->db->select('SELECT * FROM inventory_movements WHERE merchant_id = ? ORDER BY created_at DESC LIMIT 200', [$uid]),
                default => [],
            },
            'returnRequests' => match (true) {
                $canSeeReturnsOversight => $this->db->select('SELECT * FROM return_refund_requests ORDER BY created_at DESC'),
                $isApprovedMerchant => $this->db->select('SELECT * FROM return_refund_requests WHERE merchant_id = ? OR resident_id = ? ORDER BY created_at DESC', [$uid, $uid]),
                default => $this->db->select('SELECT * FROM return_refund_requests WHERE resident_id = ? ORDER BY created_at DESC', [$uid]),
            },
        ];

        // Order details for the visible orders only.
        $orderIds = array_map(fn ($o) => (int) $o['order_id'], $orders);
        $details = ['orderItems' => [], 'orderStatusHistory' => [], 'prescriptions' => [], 'payments' => [], 'deliveries' => []];
        if ($orderIds !== []) {
            $in = Database::inPlaceholders($orderIds);
            $residentByOrder = [];
            foreach ($orders as $o) {
                $residentByOrder[(int) $o['order_id']] = (int) $o['resident_id'];
            }
            $details['orderItems'] = $this->db->select("SELECT * FROM order_items WHERE order_id IN ({$in})", $orderIds);
            $details['orderStatusHistory'] = $this->db->select("SELECT * FROM order_status_history WHERE order_id IN ({$in}) ORDER BY created_at ASC", $orderIds);
            $details['prescriptions'] = $isAdmin
                ? $this->db->select("SELECT * FROM prescriptions WHERE order_id IN ({$in})", $orderIds)
                : $this->db->select("SELECT * FROM prescriptions WHERE order_id IN ({$in}) AND (resident_id = ? OR merchant_id = ?)", [...$orderIds, $uid, $uid]);
            $details['payments'] = $this->db->select("SELECT * FROM payments WHERE order_id IN ({$in})", $orderIds);
            // The 4-digit delivery PIN is only visible to the customer who placed the order (and Admin).
            $details['deliveries'] = array_map(function (array $d) use ($isAdmin, $residentByOrder, $uid) {
                if (!$isAdmin && ($residentByOrder[(int) $d['order_id']] ?? null) !== $uid) {
                    $d['confirmation_code'] = '****';
                }
                return $d;
            }, $this->db->select("SELECT * FROM deliveries WHERE order_id IN ({$in})", $orderIds));
        }

        $reportIds = array_map(fn ($r) => (int) $r['report_id'], $private['problemReports']);
        $reportHistory = $reportIds === [] ? [] : $this->db->select(
            'SELECT * FROM problem_report_status_history WHERE report_id IN (' . Database::inPlaceholders($reportIds) . ') ORDER BY created_at ASC',
            $reportIds
        );

        return $this->ok(
            ['currentAuthUserId' => $user->userId]
            + $public
            + $private
            + ['users' => $users, 'orders' => $orders]
            + $details
            + ['problemReportStatusHistory' => $reportHistory]
        );
    }

    private function can(?AuthUser $user, string ...$permissions): bool
    {
        if ($user === null) {
            return false;
        }
        foreach ($permissions as $p) {
            if ($user->can($p)) {
                return true;
            }
        }
        return false;
    }

    private function merchants(bool $all, int $uid): array
    {
        return $all
            ? $this->db->select('SELECT * FROM merchant_profiles ORDER BY merchant_id ASC')
            : $this->db->select(self::PUBLIC_MERCHANT_SELECT, [$uid, $uid, $uid, $uid, $uid]);
    }

    private function merchantHours(bool $all, int $uid): array
    {
        return $all
            ? $this->db->select('SELECT * FROM merchant_hours ORDER BY hours_id ASC')
            : $this->db->select(
                "SELECT mh.* FROM merchant_hours mh JOIN users u ON u.user_id = mh.merchant_id
                 WHERE u.status = 'approved' OR mh.merchant_id = ? ORDER BY mh.hours_id ASC",
                [$uid]
            );
    }

    private function products(bool $all, int $uid): array
    {
        return $all
            ? $this->db->select('SELECT * FROM products ORDER BY product_id ASC')
            : $this->db->select(
                "SELECT p.* FROM products p JOIN users u ON u.user_id = p.merchant_id
                 WHERE (p.is_listed = 1 AND p.is_archived = 0 AND u.status = 'approved') OR p.merchant_id = ?
                 ORDER BY p.product_id ASC",
                [$uid]
            );
    }

    private function ownAndStoreAddresses(int $uid): array
    {
        return $this->db->select(
            "SELECT DISTINCT a.* FROM addresses a
             LEFT JOIN merchant_profiles mp ON mp.shop_address_id = a.address_id
             LEFT JOIN users mu ON mu.user_id = mp.user_id
             WHERE a.user_id = ? OR (mp.merchant_id IS NOT NULL AND mu.status = 'approved')
             ORDER BY a.address_id ASC",
            [$uid]
        );
    }

    /** Riders also see the drop-off address of deliveries assigned to them or still open for claiming. */
    private function addressesFor(bool $canSeeDeliveries, bool $isApprovedRider, int $uid): array
    {
        if ($canSeeDeliveries) {
            return $this->db->select('SELECT * FROM addresses ORDER BY address_id ASC');
        }
        if ($isApprovedRider) {
            return $this->db->select(
                "SELECT DISTINCT a.* FROM addresses a
                 LEFT JOIN merchant_profiles mp ON mp.shop_address_id = a.address_id
                 LEFT JOIN users mu ON mu.user_id = mp.user_id
                 LEFT JOIN orders o ON o.address_id = a.address_id
                 LEFT JOIN deliveries d ON d.order_id = o.order_id
                 WHERE a.user_id = ?
                    OR (mp.merchant_id IS NOT NULL AND mu.status = 'approved')
                    OR (d.delivery_id IS NOT NULL AND (d.rider_id = ? OR d.status = 'requested'))
                 ORDER BY a.address_id ASC",
                [$uid, $uid]
            );
        }
        return $this->ownAndStoreAddresses($uid);
    }

    /** Staff see every review; everyone else sees the public view with anonymous names hidden. */
    private function pharmacyReviews(bool $all): array
    {
        $rows = $all
            ? $this->db->select(
                'SELECT pr.*, u.first_name AS _rev_first_name, u.last_name AS _rev_last_name
                 FROM pharmacy_reviews pr LEFT JOIN users u ON u.user_id = pr.resident_id
                 ORDER BY pr.created_at DESC'
            )
            : $this->db->select(
                'SELECT ppr.*,
                        CASE WHEN ppr.is_anonymous = 1 THEN NULL ELSE u.first_name END AS _rev_first_name,
                        CASE WHEN ppr.is_anonymous = 1 THEN NULL ELSE u.last_name END AS _rev_last_name
                 FROM public_pharmacy_reviews ppr LEFT JOIN users u ON u.user_id = ppr.resident_id
                 ORDER BY ppr.created_at DESC'
            );
        return array_map(function (array $row) {
            $first = $row['_rev_first_name'] ?? null;
            $last = (string) ($row['_rev_last_name'] ?? '');
            unset($row['_rev_first_name'], $row['_rev_last_name']);
            $name = 'Verified Resident (Anonymous)';
            if (empty($row['is_anonymous']) && $first) {
                $f = trim((string) $first) ?: 'Resident';
                $initial = mb_strtoupper(mb_substr(trim($last), 0, 1));
                $name = $initial !== '' ? "{$f} {$initial}." : $f;
            }
            $row['reviewer_display_name'] = $name;
            return $row;
        }, $rows);
    }
}
