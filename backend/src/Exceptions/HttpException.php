<?php

declare(strict_types=1);

namespace MedEx\Exceptions;

use RuntimeException;

/**
 * Thrown anywhere in a request to stop and answer with an error.
 * The App turns it into JSON: {"ok": false, "error": "<message>"} with the given status.
 */
class HttpException extends RuntimeException
{
    /** @param array<string,string> $headers */
    public function __construct(
        private readonly int $status,
        string $message,
        private readonly array $headers = [],
        private readonly array $extra = []
    ) {
        parent::__construct($message);
    }

    public function status(): int
    {
        return $this->status;
    }

    /** @return array<string,string> */
    public function headers(): array
    {
        return $this->headers;
    }

    /** Extra JSON fields to include next to "error". */
    public function extra(): array
    {
        return $this->extra;
    }

    public static function badRequest(string $message, array $extra = []): self
    {
        return new self(400, $message, [], $extra);
    }

    public static function unauthorized(string $message = 'Authentication required. Please sign in again.'): self
    {
        return new self(401, $message);
    }

    public static function forbidden(string $message, array $extra = []): self
    {
        return new self(403, $message, [], $extra);
    }

    public static function notFound(string $message): self
    {
        return new self(404, $message);
    }

    public static function conflict(string $message, array $extra = []): self
    {
        return new self(409, $message, [], $extra);
    }

    public static function tooManyRequests(string $message, int $retryAfterSeconds): self
    {
        return new self(429, $message, ['Retry-After' => (string) $retryAfterSeconds]);
    }
}
