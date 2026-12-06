<?php

declare(strict_types=1);

namespace MedEx\Rules;

/**
 * Field rules shared with the sign-up, profile, address and store forms.
 * Each check*() returns an error message, or null when the value is fine.
 */
final class InputRules
{
    public const LIMIT_NAME = 50;
    public const LIMIT_EMAIL = 254;
    public const LIMIT_LANDMARK = 100;
    public const LIMIT_STREET = 150;
    public const LIMIT_SHOP_NAME = 100;
    public const LIMIT_PLATE = 10;

    /** Trim the ends and turn runs of spaces into one space. */
    public static function tidySpaces(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    public static function checkLandmark(string $value): ?string
    {
        $v = self::tidySpaces($value);
        if ($v === '') {
            return null; // optional
        }
        if (mb_strlen($v) > self::LIMIT_LANDMARK) {
            return 'Landmark must be at most ' . self::LIMIT_LANDMARK . ' characters.';
        }
        if (preg_match('/[^\p{L}\p{N}\s.,\'"\-#&()\/:;!?]/u', $v)) {
            return 'Landmark can only use letters, numbers and normal punctuation.';
        }
        if (preg_match_all('/\p{L}/u', $v) < 3) {
            return 'Landmark should describe a place in words (e.g. Near SM City Olongapo).';
        }
        if (preg_match('/(.)\1{3,}/u', (string) preg_replace('/\s/u', '', $v))) {
            return 'Landmark looks invalid (too many repeated characters).';
        }
        if (preg_match('/https?:|www\.|\.(com|net|ph|org)\b|@/i', $v)) {
            return 'Landmark cannot contain links or emails.';
        }
        if (preg_match('/\d{7,}/', (string) preg_replace('/[\s-]/', '', $v))) {
            return 'Landmark cannot contain a phone number.';
        }
        return null;
    }

    public static function checkStreet(string $value, bool $required = true): ?string
    {
        $v = self::tidySpaces($value);
        if ($v === '') {
            return $required ? 'House number & street is required.' : null;
        }
        if (mb_strlen($v) > self::LIMIT_STREET) {
            return 'Street must be at most ' . self::LIMIT_STREET . ' characters.';
        }
        return null;
    }

    public static function checkShopName(string $value): ?string
    {
        $v = self::tidySpaces($value);
        if ($v === '') {
            return 'Pharmacy name is required.';
        }
        if (mb_strlen($v) > self::LIMIT_SHOP_NAME) {
            return 'Pharmacy name must be at most ' . self::LIMIT_SHOP_NAME . ' characters.';
        }
        if (preg_match('/[^\p{L}\p{N}\s&\'\-.,()]/u', $v)) {
            return "Pharmacy name can only use letters, numbers and & ' - . , ( ).";
        }
        if (preg_match_all('/\p{L}/u', $v) < 3) {
            return 'Pharmacy name must contain real words.';
        }
        return null;
    }
}
