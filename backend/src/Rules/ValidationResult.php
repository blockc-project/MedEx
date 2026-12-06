<?php

declare(strict_types=1);

namespace MedEx\Rules;

/** Outcome of a validation rule: valid or not, the error message, and the cleaned-up value. */
final class ValidationResult
{
    private function __construct(
        public readonly bool $valid,
        public readonly ?string $error,
        public readonly mixed $normalized
    ) {
    }

    public static function ok(mixed $normalized = null): self
    {
        return new self(true, null, $normalized);
    }

    public static function fail(string $error, mixed $normalized = null): self
    {
        return new self(false, $error, $normalized);
    }
}
