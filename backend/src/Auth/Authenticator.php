<?php

declare(strict_types=1);

namespace MedEx\Auth;

use MedEx\Core\Database;
use MedEx\Http\Request;

/**
 * Turns the request's bearer token into the signed-in AuthUser (or null).
 * Suspended and rejected accounts are treated as signed out.
 */
final class Authenticator
{
    public function __construct(
        private readonly Database $db,
        private readonly TokenService $tokens
    ) {
    }

    public function userFromRequest(Request $request): ?AuthUser
    {
        $token = $request->bearerToken();
        if ($token === null || !$this->db->isConnected()) {
            return null;
        }
        $payload = $this->tokens->verify($token);
        if ($payload === null) {
            return null;
        }
        $row = $this->db->selectOne(
            'SELECT user_id, role, status, email, first_name, last_name FROM users WHERE user_id = ? LIMIT 1',
            [$payload['userId']]
        );
        if ($row === null || in_array($row['status'], ['suspended', 'rejected'], true)) {
            return null;
        }
        $grant = [];
        $revoke = [];
        foreach ($this->db->select('SELECT permission_code, effect FROM user_permission_overrides WHERE user_id = ?', [$row['user_id']]) as $o) {
            if ($o['effect'] === 'grant') {
                $grant[] = (string) $o['permission_code'];
            } elseif ($o['effect'] === 'revoke') {
                $revoke[] = (string) $o['permission_code'];
            }
        }
        return new AuthUser(
            (int) $row['user_id'],
            (string) $row['role'],
            (string) $row['status'],
            strtolower((string) $row['email']),
            (string) $row['first_name'],
            (string) $row['last_name'],
            $grant,
            $revoke
        );
    }
}
