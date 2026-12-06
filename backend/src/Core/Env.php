<?php

declare(strict_types=1);

namespace MedEx\Core;

/**
 * Minimal .env loader. Real environment variables (e.g. set in Sevalla) always win
 * over values in the file, so production secrets never need to be in a file.
 */
final class Env
{
    /** @param string[] $files */
    public static function load(array $files): void
    {
        foreach ($files as $file) {
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#')) {
                    continue;
                }
                if (str_starts_with($line, 'export ')) {
                    $line = substr($line, 7);
                }
                $eq = strpos($line, '=');
                if ($eq === false) {
                    continue;
                }
                $key = trim(substr($line, 0, $eq));
                $value = self::unquote(trim(substr($line, $eq + 1)));
                if ($key === '' || getenv($key) !== false) {
                    continue; // real environment wins
                }
                putenv("{$key}={$value}");
                $_ENV[$key] = $value;
            }
            return; // first file found is used
        }
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        $value = getenv($key);
        if ($value === false) {
            $value = $_ENV[$key] ?? $_SERVER[$key] ?? null;
        }
        if ($value === null) {
            return $default;
        }
        return self::unquote(trim((string) $value));
    }

    private static function unquote(string $value): string
    {
        $len = strlen($value);
        if ($len >= 2) {
            $first = $value[0];
            $last = $value[$len - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                return substr($value, 1, -1);
            }
        }
        // strip trailing inline comment for unquoted values ("abc # note")
        $hash = strpos($value, ' #');
        return $hash !== false ? rtrim(substr($value, 0, $hash)) : $value;
    }
}
