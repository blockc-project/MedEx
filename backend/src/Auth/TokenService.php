<?php

declare(strict_types=1);

namespace MedEx\Auth;

use MedEx\Core\Config;
use MedEx\Core\Database;

/**
 * Signed session tokens (sent by the React app as "Authorization: Bearer <token>").
 *
 * Token = base64url(JSON payload) . "." . base64url(HMAC-SHA256(payload, SESSION_SECRET))
 * Payload: userId, role, email, jti (unique id), iat, exp (24 hours).
 *
 * Every token is also recorded in the `user_sessions` table, so it can be revoked:
 *  - on logout (one token), and
 *  - when an Admin suspends a user or changes their role/permissions (all their tokens).
 */
final class TokenService
{
    private const TTL_SECONDS = 24 * 60 * 60;
    private static ?string $ephemeralSecret = null;

    public function __construct(private readonly Database $db)
    {
    }

    public function issue(int $userId, string $role, string $email): string
    {
        $now = time();
        $payload = [
            'userId' => $userId,
            'role' => $role,
            'email' => strtolower($email),
            'jti' => bin2hex(random_bytes(16)),
            'iat' => $now * 1000,
            'exp' => ($now + self::TTL_SECONDS) * 1000,
        ];
        $encoded = self::b64(json_encode($payload, JSON_UNESCAPED_SLASHES));
        $token = $encoded . '.' . self::b64(hash_hmac('sha256', $encoded, self::secret(), true));

        $this->db->execute(
            'INSERT INTO user_sessions (jti, user_id, issued_at, expires_at) VALUES (?, ?, ?, ?)',
            [$payload['jti'], $userId, gmdate('Y-m-d H:i:s', $now), gmdate('Y-m-d H:i:s', $now + self::TTL_SECONDS)]
        );
        return $token;
    }

    /** @return array{userId:int,role:string,email:string,jti:string,iat:int,exp:int}|null */
    public function verify(?string $token): ?array
    {
        $payload = $this->decode($token);
        if ($payload === null) {
            return null;
        }
        $session = $this->db->selectOne(
            'SELECT revoked_at, expires_at FROM user_sessions WHERE jti = ? AND user_id = ? LIMIT 1',
            [$payload['jti'], $payload['userId']]
        );
        if ($session === null || $session['revoked_at'] !== null) {
            return null;
        }
        return $payload;
    }

    /** Revoke one token (logout). */
    public function revoke(?string $token): bool
    {
        $payload = $this->decode($token);
        if ($payload === null) {
            return false;
        }
        return $this->db->execute(
            'UPDATE user_sessions SET revoked_at = ? WHERE jti = ? AND revoked_at IS NULL',
            [Database::now(), $payload['jti']]
        ) > 0;
    }

    /** Revoke every token of a user (suspension, rejection, role or permission change). */
    public function revokeAllForUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        $this->db->execute(
            'UPDATE user_sessions SET revoked_at = ? WHERE user_id = ? AND revoked_at IS NULL',
            [Database::now(), $userId]
        );
    }

    /** Remove expired rows (called occasionally). */
    public function purgeExpired(): void
    {
        $this->db->execute('DELETE FROM user_sessions WHERE expires_at < ?', [gmdate('Y-m-d H:i:s', time() - 86400)]);
    }

    /** Signature and expiry check only (no database). */
    public function decode(?string $token): ?array
    {
        if (!is_string($token) || $token === '') {
            return null;
        }
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return null;
        }
        [$encoded, $sig] = $parts;
        $expected = self::b64(hash_hmac('sha256', $encoded, self::secret(), true));
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $json = base64_decode(strtr($encoded, '-_', '+/'), true);
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data)
            || !is_int($data['userId'] ?? null) || $data['userId'] <= 0
            || !is_string($data['role'] ?? null) || !is_string($data['email'] ?? null)
            || !is_numeric($data['exp'] ?? null) || !is_string($data['jti'] ?? null)) {
            return null;
        }
        if (time() * 1000 > (int) $data['exp']) {
            return null;
        }
        return $data;
    }

    private static function secret(): string
    {
        $configured = Config::sessionSecret();
        if ($configured !== null) {
            return $configured;
        }
        // No SESSION_SECRET: tokens only work within this PHP process (development only).
        if (Config::isProduction()) {
            error_log('[MedEx Auth] SESSION_SECRET is unset or too short; set it in the environment.');
        }
        return self::$ephemeralSecret ??= hash('sha256', __FILE__ . php_uname() . (Config::mysql()['password'] ?? ''));
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
