<?php

declare(strict_types=1);

namespace MedEx\Rules;

/**
 * Validation and business rules used by the API (same rules the React forms apply).
 * Methods returning ValidationResult carry: valid, error, and an optional normalized value.
 */
final class MedexRules
{
    /** A pharmacy has this many hours to acknowledge a report before it moves to Customer Service. */
    public const STORE_RESPONSE_DEADLINE_HOURS = 24;
    /** A rider can carry at most this many active deliveries. */
    public const MAX_ACTIVE_DELIVERIES_PER_RIDER = 3;

    public const ORDER_STATUS_VALUES = [
        'awaiting_prescription_review',
        'pending',
        'placed',
        'preparing',
        'ready_for_pickup',
        'out_for_delivery',
        'delivered',
        'cancelled',
    ];

    public const REPORT_STATUS_VALUES = ['open', 'acknowledged', 'escalated', 'resolved', 'dismissed'];

    public const OLONGAPO_DEFAULT_CENTER = ['lat' => 14.8315, 'lng' => 120.2835];

    private const BARANGAY_CENTERS = [
        1 => ['lat' => 14.8355, 'lng' => 120.2842], // East Bajac-Bajac
        2 => ['lat' => 14.8328, 'lng' => 120.2788], // West Bajac-Bajac
        3 => ['lat' => 14.8268, 'lng' => 120.2816], // Pag-asa
        4 => ['lat' => 14.8308, 'lng' => 120.2872], // East Tapinac
        5 => ['lat' => 14.8492, 'lng' => 120.2647], // Barretto
        6 => ['lat' => 14.8414, 'lng' => 120.2738], // Kalaklan
    ];

    private const SAFE_DATA_URI_PREFIXES = [
        'data:image/jpeg;base64,',
        'data:image/jpg;base64,',
        'data:image/png;base64,',
        'data:image/webp;base64,',
        'data:image/gif;base64,',
        'data:application/pdf;base64,',
    ];

    /** Normalize Philippine mobile numbers to +639XXXXXXXXX, or null if invalid. */
    public static function normalizePhPhoneNumber(string $raw): ?string
    {
        $c = (string) preg_replace('/[\s\-()]/', '', $raw);
        if (preg_match('/^\+639\d{9}$/', $c)) {
            return $c;
        }
        if (preg_match('/^639\d{9}$/', $c)) {
            return '+' . $c;
        }
        if (preg_match('/^09\d{9}$/', $c)) {
            return '+63' . substr($c, 1);
        }
        if (preg_match('/^9\d{9}$/', $c)) {
            return '+63' . $c;
        }
        return null;
    }

    /** Exact age >= 18 from a YYYY-MM-DD date of birth. */
    public static function isAtLeast18(string $dateOfBirth, ?\DateTimeImmutable $now = null): bool
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dateOfBirth, $m)) {
            return false;
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if (!checkdate($mo, $d, $y)) {
            return false;
        }
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $age = (int) $now->format('Y') - $y;
        $monthDiff = (int) $now->format('n') - $mo;
        if ($monthDiff < 0 || ($monthDiff === 0 && (int) $now->format('j') < $d)) {
            $age--;
        }
        return $age >= 18;
    }

    public static function validateRegularPrice(float $price): ValidationResult
    {
        if (is_nan($price) || $price <= 0) {
            return ValidationResult::fail('Regular price must be greater than zero.');
        }
        return ValidationResult::ok();
    }

    /** Blocks emails, phone numbers, street addresses and Rx numbers in public feedback text. */
    public static function validateCommentPrivacy(string $text, int $maxLength = 500): ValidationResult
    {
        $t = trim($text);
        if (mb_strlen($t) > $maxLength) {
            return ValidationResult::fail("Comment must be {$maxLength} characters or fewer.", $t);
        }
        if (preg_match('/[<>]/', $t)) {
            return ValidationResult::fail('Plain text only — angle brackets or HTML tags are not allowed.', $t);
        }
        if (preg_match('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i', $t)) {
            return ValidationResult::fail('For your privacy, do not include email addresses in public feedback.', $t);
        }
        if (preg_match('/(?:\+?63[\s-]?9\d{2}|09\d{2})[\s-]?\d{3}[\s-]?\d{4}|\b\d{7,11}\b/', $t)) {
            return ValidationResult::fail('For your privacy, do not include phone or contact numbers.', $t);
        }
        if (preg_match('/\b(?:brgy\.?|barangay|street|st\.|ave\.?|avenue|blk\.?\s*\d+|lot\s*\d+|purok)\b/i', $t)) {
            return ValidationResult::fail('For your privacy, do not include home street or barangay details.', $t);
        }
        if (preg_match('/\b(?:rx\s*#?\s*\d+|prc-\d+|reseta\s*#?\s*\d+)\b/i', $t)) {
            return ValidationResult::fail('For your privacy, do not include prescription or license reference numbers.', $t);
        }
        return ValidationResult::ok($t);
    }

    /** A store review can be edited only within 24 hours of submission. */
    public static function canEditPharmacyReview(string $createdAt, ?int $nowTs = null): bool
    {
        $created = strtotime($createdAt . (preg_match('/[zZ]|[+-]\d{2}:?\d{2}$/', $createdAt) ? '' : ' UTC'));
        if ($created === false) {
            return false;
        }
        return (($nowTs ?? time()) - $created) <= 24 * 60 * 60;
    }

    /** @param string[] $tags */
    public static function validateStoreReviewInput(float $stars, array $tags, string $comment): ValidationResult
    {
        if (!is_finite($stars) || floor($stars) !== $stars || $stars < 1 || $stars > 5) {
            return ValidationResult::fail('Please select a star rating from 1 to 5.');
        }
        $privacy = self::validateCommentPrivacy($comment, 500);
        if (!$privacy->valid) {
            return $privacy;
        }
        if ($stars <= 2 && count($tags) === 0 && $privacy->normalized === '') {
            return ValidationResult::fail('For 1 or 2 star ratings, please choose at least one quick tag or add a short note.');
        }
        return ValidationResult::ok();
    }

    public static function validateRiderRatingInput(float $stars, string $comment): ValidationResult
    {
        if (!is_finite($stars) || floor($stars) !== $stars || $stars < 1 || $stars > 5) {
            return ValidationResult::fail('Please select a rider rating from 1 to 5 stars.');
        }
        $privacy = self::validateCommentPrivacy($comment, 500);
        return $privacy->valid ? ValidationResult::ok() : $privacy;
    }

    /** @return array{lat:float,lng:float} */
    public static function getBarangayCenterCoords(int $barangayId): array
    {
        return self::BARANGAY_CENTERS[$barangayId] ?? self::OLONGAPO_DEFAULT_CENTER;
    }

    /** Coordinates must fall inside Olongapo City / Subic Bay. Rounds to 5 decimals. */
    public static function validateOlongapoCoordinates(float $lat, float $lng): ValidationResult
    {
        if (!is_finite($lat) || !is_finite($lng)) {
            return ValidationResult::fail('Map coordinates must be valid numbers.');
        }
        if ($lat < 14.74 || $lat > 14.96 || $lng < 120.14 || $lng > 120.42) {
            return ValidationResult::fail('Please drop the store pin inside Olongapo City / Subic Bay service bounds.');
        }
        return ValidationResult::ok(['lat' => round($lat, 5), 'lng' => round($lng, 5)]);
    }

    /** Letters, spaces, hyphen and apostrophe; capitalizes each word. */
    public static function validatePersonName(string $raw, string $label = 'Name'): ValidationResult
    {
        $n = str_replace(["\u{2018}", "\u{2019}"], "'", $raw);
        $n = trim((string) preg_replace('/\s+/u', ' ', trim($n)));
        $n = (string) preg_replace_callback(
            '/(^|[\s-])(\p{L})/u',
            fn (array $m) => $m[1] . mb_strtoupper($m[2]),
            $n
        );
        if ($n === '') {
            return ValidationResult::fail("{$label} is required.", '');
        }
        if (!preg_match("/^\p{L}+(?:[\s'-]\p{L}+)*$/u", $n)) {
            return ValidationResult::fail("{$label} must contain letters only (hyphen and apostrophe allowed, no numbers).", $n);
        }
        if (mb_strlen((string) preg_replace('/\s+/u', '', $n)) < 2) {
            return ValidationResult::fail("{$label} must be at least 2 letters long.", $n);
        }
        return ValidationResult::ok($n);
    }

    /** At least 8 characters with upper, lower, number and special character. */
    public static function validatePasswordStrength(string $password): ValidationResult
    {
        $missing = [];
        if (strlen($password) < 8) {
            $missing[] = 'at least 8 characters';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $missing[] = 'one uppercase letter (A-Z)';
        }
        if (!preg_match('/[a-z]/', $password)) {
            $missing[] = 'one lowercase letter (a-z)';
        }
        if (!preg_match('/[0-9]/', $password)) {
            $missing[] = 'one number (0-9)';
        }
        if (!preg_match('/[^A-Za-z0-9\s]/', $password)) {
            $missing[] = 'one special character (!@#$%^&*)';
        }
        return $missing === []
            ? ValidationResult::ok()
            : ValidationResult::fail('Password must include ' . implode(', ', $missing) . '.');
    }

    public static function isStrictGmailAddress(string $email): bool
    {
        $e = strtolower(trim($email));
        if ($e === '' || str_contains($e, '..')) {
            return false;
        }
        return (bool) preg_match('/^[a-z0-9](?:[a-z0-9._+-]{0,62}[a-z0-9])?@gmail\.com$/', $e);
    }

    public static function validateSignupEmail(string $email): ValidationResult
    {
        $e = strtolower(trim($email));
        if (!self::isStrictGmailAddress($e)) {
            return ValidationResult::fail('Only valid @gmail.com email addresses are accepted for sign up (e.g., juandelacruz@gmail.com).', $e);
        }
        return ValidationResult::ok($e);
    }

    /** Gmail for customers/partners; @medex.ph (or known staff emails) for internal accounts. */
    public static function validateSignInEmail(string $email, bool $isAdminAccount = false, array $knownAdminEmails = []): ValidationResult
    {
        $e = strtolower(trim($email));
        if ($e === '') {
            return ValidationResult::fail('Please enter your email address.', '');
        }
        if (self::isStrictGmailAddress($e)) {
            return ValidationResult::ok($e);
        }
        $known = array_map(fn ($x) => strtolower(trim((string) $x)), $knownAdminEmails);
        if ($isAdminAccount || $e === 'admin@medex.ph' || preg_match('/^[a-z0-9._+-]+@medex\.ph$/', $e) || in_array($e, $known, true)) {
            return ValidationResult::ok($e);
        }
        return ValidationResult::fail('Only @gmail.com accounts can sign in (non-Gmail access is restricted to Admin & Internal Staff only).', $e);
    }

    /** 7-digit PRC pharmacist license, normalized to "PRC-0084512". */
    public static function validateAndNormalizePrcLicense(string $raw): ValidationResult
    {
        $t = strtoupper(trim($raw));
        if ($t === '') {
            return ValidationResult::fail('PRC Pharmacist License Number (7 digits) is required.', '');
        }
        if (!preg_match('/^(?:(?:PRC(?:[-\s]?RPH)?|RPH)[-\s]?)?(\d{7})$/', $t, $m)) {
            return ValidationResult::fail('Enter a valid 7-digit PRC Pharmacist License No. (e.g., 0084512 or PRC-0084512).', $t);
        }
        if (preg_match('/^(\d)\1{6}$/', $m[1])) {
            return ValidationResult::fail('Please enter your real 7-digit PRC Pharmacist License No.', $t);
        }
        return ValidationResult::ok('PRC-' . $m[1]);
    }

    /** Philippine LTO plate numbers (motorcycle and 4-wheel formats). */
    public static function validateAndNormalizePhPlateNumber(string $raw, ?string $vehicleType = null): ValidationResult
    {
        $t = strtoupper(trim($raw));
        if ($t === '') {
            return ValidationResult::fail('Philippine LTO plate number is required.', '');
        }
        $c = (string) preg_replace('/[\s-]+/', '', $t);
        $blocked = ['PENDING', 'NONE', 'NA', 'TEST', 'TEMP', 'DUMMY', 'PLATE'];
        if (in_array($c, $blocked, true) || !preg_match('/^[A-Z0-9]+$/', $c)) {
            return ValidationResult::fail('Enter a valid Philippine LTO plate number (e.g., AB-12345, 342-OBX, ABC-123, or ZMB-4821).', $t);
        }
        $digits = (string) preg_replace('/[A-Z]/', '', $c);
        if ($digits === '' || preg_match('/^0+$/', $digits)) {
            return ValidationResult::fail('Plate number digits cannot be all zeros.', $t);
        }
        $v = strtolower((string) $vehicleType);
        $isFourWheel = str_contains($v, 'car') || str_contains($v, 'sedan') || str_contains($v, 'van');

        if (preg_match('/^([A-Z]{2})(\d{5})$/', $c, $m)) {
            if ($isFourWheel) {
                return ValidationResult::fail('4-wheel vehicles use 3 letters + 4 digits (e.g., ZMB-4821) or 3 letters + 3 digits.', $t);
            }
            return ValidationResult::ok("{$m[1]}-{$m[2]}");
        }
        foreach (['/^([A-Z]{3})(\d{4})$/', '/^([A-Z]{3})(\d{3})$/', '/^(\d{3})([A-Z]{3})$/', '/^([A-Z]{2})(\d{4})$/', '/^(\d{4})([A-Z]{2})$/'] as $re) {
            if (preg_match($re, $c, $m)) {
                return ValidationResult::ok("{$m[1]}-{$m[2]}");
            }
        }
        if (preg_match('/^[A-Z]\d{4}[A-Z]$/', $c) || preg_match('/^[A-Z]\d{3}[A-Z]{2}$/', $c) || preg_match('/^\d{2}[A-Z]\d{3}$/', $c)) {
            return ValidationResult::ok(substr($c, 0, 3) . '-' . substr($c, 3));
        }
        return ValidationResult::fail('Invalid PH LTO plate format. Motorcycles typically use 2 letters + 5 digits (e.g., AB-12345) or transitional 6-char formats (342-OBX, ABC-123, AB-1234).', $t);
    }

    /** Safe for <img src> / <a href>: app paths, https, raster/PDF data URIs. Blocks javascript:, svg, html. */
    public static function isSafeImageOrDocUrl(?string $rawUrl): bool
    {
        $url = trim((string) $rawUrl);
        if ($url === '') {
            return false;
        }
        $lower = strtolower($url);
        if (str_starts_with($lower, '/assets/') || str_starts_with($lower, '/uploads/') || str_starts_with($lower, '/api/')) {
            return !str_contains($lower, '..');
        }
        if (str_starts_with($lower, 'blob:')) {
            return true;
        }
        foreach (self::SAFE_DATA_URI_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return true;
            }
        }
        return self::isSafeHttpsUrl($url);
    }

    public static function isSafeHttpsUrl(?string $rawUrl): bool
    {
        $url = trim((string) $rawUrl);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $parts = parse_url($url);
        return is_array($parts) && strtolower($parts['scheme'] ?? '') === 'https' && !empty($parts['host']);
    }

    /** "HH:MM" 24-hour opening/closing times; closing must be after opening. */
    public static function validateOperatingHoursRange(string $opensAt, string $closesAt, bool $isClosed): ValidationResult
    {
        if ($isClosed) {
            return ValidationResult::ok();
        }
        $re = '/^([01]\d|2[0-3]):([0-5]\d)$/';
        if (!preg_match($re, $opensAt) || !preg_match($re, $closesAt)) {
            return ValidationResult::fail('Use valid 24-hour HH:MM opening and closing times.');
        }
        if (strcmp($closesAt, $opensAt) <= 0) {
            return ValidationResult::fail('Closing time must be later than opening time.');
        }
        return ValidationResult::ok();
    }
}
