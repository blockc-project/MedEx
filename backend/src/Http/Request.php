<?php

declare(strict_types=1);

namespace MedEx\Http;

use MedEx\Exceptions\HttpException;

/**
 * One incoming HTTP request: method, path, query string, headers, JSON body and route parameters.
 */
final class Request
{
    /** @var array<string,string> */
    private array $params = [];

    /**
     * @param array<string,mixed>  $query
     * @param array<string,string> $headers lower-cased header names
     * @param array<string,mixed>  $body    decoded JSON body
     */
    public function __construct(
        private readonly string $method,
        private readonly string $path,
        private readonly array $query,
        private readonly array $headers,
        private array $body,
        private readonly string $rawBody,
        private readonly string $ip
    ) {
    }

    /** Build from PHP's globals. JSON bodies up to 16 MB (base64 photos and documents). */
    public static function fromGlobals(): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = rawurldecode((string) (parse_url($uri, PHP_URL_PATH) ?: '/'));

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (!isset($headers['authorization']) && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }

        $raw = '';
        $body = [];
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            $raw = (string) file_get_contents('php://input', false, null, 0, 16 * 1024 * 1024 + 1);
            if (strlen($raw) > 16 * 1024 * 1024) {
                throw new HttpException(413, 'Request body is too large (16 MB limit).');
            }
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $body = $decoded;
                } elseif (str_contains(strtolower($headers['content-type'] ?? ''), 'application/json')) {
                    throw HttpException::badRequest('Invalid JSON request body.');
                }
            }
        }

        return new self($method, $path, $_GET, $headers, $body, $raw, (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function ip(): string
    {
        return $this->ip;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /** Whole JSON body. */
    public function body(): array
    {
        return $this->body;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    /** One JSON body field (null when missing). */
    public function input(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->body) ? $this->body[$key] : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->body);
    }

    /** Used by middleware to tidy fields (e.g. collapse double spaces) before controllers read them. */
    public function setInput(string $key, mixed $value): void
    {
        $this->body[$key] = $value;
    }

    public function param(string $name): string
    {
        return $this->params[$name] ?? '';
    }

    /** Route parameter as a positive integer, or 0 when it is not one. */
    public function intParam(string $name): int
    {
        $v = $this->params[$name] ?? '';
        return preg_match('/^\d+$/', $v) ? (int) $v : 0;
    }

    /** @param array<string,string> $params */
    public function withParams(array $params): self
    {
        $clone = clone $this;
        $clone->params = $params;
        return $clone;
    }

    /** "Authorization: Bearer <token>" => token (at least 16 characters), else null. */
    public function bearerToken(): ?string
    {
        $raw = trim((string) $this->header('authorization'));
        if (stripos($raw, 'bearer ') !== 0) {
            return null;
        }
        $token = trim(substr($raw, 7));
        return strlen($token) >= 16 ? $token : null;
    }
}
