<?php

declare(strict_types=1);

namespace MedEx\Support;

/**
 * Small, explicit conversions for untrusted JSON input.
 * They follow the same rules the original TypeScript server used
 * (String(x || ''), Number(x), Boolean(x)) so validation behaves the same.
 */
final class Val
{
    /** String(value || '') then trimmed: null/false/''/0 become ''. */
    public static function str(mixed $value): string
    {
        if ($value === null || $value === false || $value === '' || $value === 0 || $value === 0.0) {
            return '';
        }
        if ($value === true) {
            return 'true';
        }
        if (is_array($value)) {
            return '';
        }
        return trim((string) $value);
    }

    /** Like str() but keeps the original spacing (for passwords). */
    public static function raw(mixed $value): string
    {
        if ($value === null || $value === false || is_array($value)) {
            return '';
        }
        return (string) $value;
    }

    /** Only real strings are accepted (typeof x === 'string'), trimmed. Anything else => ''. */
    public static function strict(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    /** Number(value): returns a float, or NAN when it is not a number. null/''/false => 0. */
    public static function num(mixed $value): float
    {
        if ($value === null || $value === false || $value === '') {
            return 0.0;
        }
        if ($value === true) {
            return 1.0;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            $t = trim($value);
            if ($t === '') {
                return 0.0;
            }
            return is_numeric($t) ? (float) $t : NAN;
        }
        return NAN;
    }

    /** Number(value) when the key is missing (undefined) gives NaN; use this for optional fields. */
    public static function numOrNan(array $body, string $key): float
    {
        return array_key_exists($key, $body) ? self::num($body[$key]) : NAN;
    }

    public static function isFinite(float $n): bool
    {
        return is_finite($n);
    }

    /** Positive whole number, or 0. */
    public static function id(mixed $value): int
    {
        $n = self::num($value);
        return (is_finite($n) && $n > 0 && floor($n) === $n) ? (int) $n : 0;
    }

    /** Number(value) || 0, as an int (truncated). */
    public static function int(mixed $value): int
    {
        $n = self::num($value);
        return is_finite($n) ? (int) $n : 0;
    }

    public static function isInteger(float $n): bool
    {
        return is_finite($n) && floor($n) === $n;
    }

    /** JavaScript truthiness. */
    public static function bool(mixed $value): bool
    {
        if (is_float($value) && is_nan($value)) {
            return false;
        }
        // Note: in JavaScript the string '0' is truthy, so it is NOT listed here.
        return !($value === null || $value === false || $value === 0 || $value === 0.0 || $value === '');
    }

    /** Round half away from zero to 2 decimals (money). */
    public static function money(float $n): float
    {
        return round($n, 2);
    }

    /** Array of strings from a JSON array (anything else => []). */
    public static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_map('strval', array_filter($value, fn ($v) => is_string($v) || is_int($v) || is_float($v))));
    }

    /** Array of finite numbers from an array or JSON string column. */
    public static function numberList(mixed $value): array
    {
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $v) {
            $n = self::num($v);
            if (is_finite($n)) {
                $out[] = floor($n) === $n ? (int) $n : $n;
            }
        }
        return $out;
    }

    /** ISO-8601 UTC timestamp like JavaScript's new Date().toISOString(). */
    public static function isoNow(): string
    {
        return gmdate('Y-m-d\TH:i:s.v\Z');
    }

    /** Random hex string of $bytes bytes. */
    public static function hex(int $bytes): string
    {
        return bin2hex(random_bytes($bytes));
    }
}
