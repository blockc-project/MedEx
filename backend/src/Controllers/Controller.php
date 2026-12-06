<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Auth\AuthUser;
use MedEx\Core\Container;
use MedEx\Core\Database;
use MedEx\Exceptions\DatabaseUnavailableException;
use MedEx\Exceptions\HttpException;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Services\Notifier;
use MedEx\Services\RealtimeBus;

/**
 * Base class for every API controller: shared access to the database, the signed-in user,
 * notifications and live updates, plus small helpers for JSON answers.
 */
abstract class Controller
{
    /** User columns that are safe to send to the browser (never password_hash). */
    protected const SAFE_USER_COLS = 'user_id, role, phone_number, email, first_name, last_name, date_of_birth, status, status_reason, policy_accepted_at, policy_version, created_by_admin_id, department_label, created_at';

    protected readonly Database $db;
    protected readonly Notifier $notifier;
    protected readonly RealtimeBus $realtime;

    private ?AuthUser $resolvedUser = null;
    private bool $userResolved = false;

    public function __construct(protected readonly Container $container)
    {
        $this->db = $container->db();
        $this->notifier = $container->notifier();
        $this->realtime = $container->realtime();
    }

    /** 503 when MySQL is not reachable. */
    protected function requireDatabase(string $message = 'MySQL database is not connected.'): void
    {
        if (!$this->db->isConnected()) {
            throw new DatabaseUnavailableException($message);
        }
    }

    /** The signed-in user, or 503 (no database) / 401 (no valid token). */
    protected function requireUser(Request $request): AuthUser
    {
        $this->requireDatabase('MySQL database is not connected. Start your MySQL server and verify .env settings.');
        $user = $this->optionalUser($request);
        if ($user === null) {
            throw HttpException::unauthorized();
        }
        return $user;
    }

    protected function optionalUser(Request $request): ?AuthUser
    {
        if (!$this->userResolved) {
            $this->resolvedUser = $this->container->authenticator()->userFromRequest($request);
            $this->userResolved = true;
        }
        return $this->resolvedUser;
    }

    /** {"ok": true, ...$data} */
    protected function ok(array $data = [], int $status = 200): Response
    {
        return Response::json(['ok' => true] + $data, $status);
    }

    /** Stop the request with an error answer. */
    protected function fail(int $status, string $message, array $extra = []): never
    {
        throw new HttpException($status, $message, [], $extra);
    }

    /** Remove keys from a row before sending it (e.g. password_hash). */
    protected static function without(array $row, string ...$keys): array
    {
        foreach ($keys as $k) {
            unset($row[$k]);
        }
        return $row;
    }

    /** Store documents (permit / ID) are private: never include them in public data. */
    protected static function redactMerchant(array $row): array
    {
        return self::without($row, 'business_permit_url', 'government_id_url', 'business_permit_name', 'government_id_name');
    }

    /** Constant-time comparison for the 4-digit delivery PIN. */
    protected static function pinMatches(string $stored, string $submitted): bool
    {
        $a = trim($stored);
        $b = trim($submitted);
        return $a !== '' && strlen($a) === strlen($b) && hash_equals($a, $b);
    }

    /** MySQL duplicate-key error (UNIQUE constraint). */
    protected static function isDuplicateKey(\Throwable $e): bool
    {
        return $e instanceof \PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
