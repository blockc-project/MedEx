<?php

declare(strict_types=1);

namespace MedEx\Auth;

use MedEx\Core\Database;
use MedEx\Exceptions\HttpException;

/**
 * Sliding-window rate limit stored in the `auth_rate_limits` table, so it works
 * across PHP processes and survives restarts. Used for login and admin-setup.
 */
final class RateLimiter
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Record one attempt for $bucket, or throw 429 when the limit is already reached.
     *
     * @throws HttpException
     */
    public function hit(string $bucket, int $maxAttempts, int $windowSeconds, string $message): void
    {
        $now = microtime(true);
        $cutoff = gmdate('Y-m-d H:i:s', (int) floor($now - $windowSeconds));
        $this->db->execute('DELETE FROM auth_rate_limits WHERE bucket_key = ? AND attempted_at < ?', [$bucket, $cutoff]);
        $row = $this->db->selectOne(
            'SELECT COUNT(*) AS attempts, MIN(attempted_at) AS oldest FROM auth_rate_limits WHERE bucket_key = ?',
            [$bucket]
        );
        $attempts = (int) ($row['attempts'] ?? 0);
        if ($attempts >= $maxAttempts) {
            $oldest = strtotime(((string) $row['oldest']) . ' UTC') ?: (int) $now;
            $retryAfter = max(1, (int) ceil($oldest + $windowSeconds - $now));
            throw HttpException::tooManyRequests(str_replace('{seconds}', (string) $retryAfter, $message), $retryAfter);
        }
        $this->db->execute(
            'INSERT INTO auth_rate_limits (bucket_key, attempted_at) VALUES (?, ?)',
            [$bucket, gmdate('Y-m-d H:i:s', (int) $now)]
        );
    }
}
