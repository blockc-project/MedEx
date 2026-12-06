<?php

declare(strict_types=1);

namespace MedEx\Http;

/**
 * An HTTP response (JSON or a file) that the front controller sends to the browser.
 */
final class Response
{
    /** @param array<string,string> $headers */
    private function __construct(
        private int $status,
        private array $headers,
        private string $body = '',
        private ?string $filePath = null
    ) {
    }

    public static function json(array $data, int $status = 200): self
    {
        $json = json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE
        );
        return new self($status, ['Content-Type' => 'application/json; charset=utf-8'], $json === false ? '{}' : $json);
    }

    public static function error(int $status, string $message, array $extra = []): self
    {
        return self::json(['ok' => false, 'error' => $message] + $extra, $status);
    }

    public static function file(string $path, string $mime, string $cacheControl = 'private, no-store'): self
    {
        return new self(200, ['Content-Type' => $mime, 'Cache-Control' => $cacheControl], '', $path);
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** @return array<string,mixed> decoded JSON body (used by tests) */
    public function data(): array
    {
        $d = json_decode($this->body, true);
        return is_array($d) ? $d : [];
    }

    public function send(): void
    {
        http_response_code($this->status);
        header_remove('X-Powered-By');
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        if ($this->filePath !== null) {
            header('Content-Length: ' . (string) filesize($this->filePath));
            readfile($this->filePath);
            return;
        }
        echo $this->body;
    }
}
