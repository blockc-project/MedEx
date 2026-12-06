<?php

declare(strict_types=1);

namespace MedEx\Core;

use MedEx\Exceptions\DatabaseUnavailableException;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * PDO wrapper around the MedEx MySQL / MariaDB database.
 *
 * - One connection per request, opened lazily on first use.
 * - Every query is a prepared statement (no string-built SQL with user values).
 * - Values come back with real PHP types (int / float / null), so the JSON the
 *   React app receives matches what the old Node server sent (e.g. 0 not "0").
 * - transaction() wraps a unit of work in BEGIN / COMMIT, rolling back on any error (ACID).
 */
final class Database
{
    private ?PDO $pdo = null;
    private ?bool $connected = null;
    private string $diagnostic = 'not_configured';
    private int $transactionDepth = 0;

    /** @param array<string,mixed>|null $config */
    public function __construct(private readonly ?array $config)
    {
    }

    public static function fromEnv(): self
    {
        return new self(Config::mysql());
    }

    public function isConfigured(): bool
    {
        return $this->config !== null;
    }

    /** Opens the connection if needed. Never throws; returns false and records a diagnostic instead. */
    public function isConnected(bool $force = false): bool
    {
        if ($this->config === null) {
            $this->diagnostic = 'not_configured';
            return false;
        }
        if ($this->connected !== null && !$force) {
            return $this->connected;
        }
        try {
            $this->pdo = $this->connect();
            $this->pdo->query('SELECT 1');
            $this->connected = true;
            $this->diagnostic = 'connected';
        } catch (Throwable $e) {
            $this->pdo = null;
            $this->connected = false;
            $this->diagnostic = self::classifyError($e);
            error_log('[MedEx MySQL] Connection failed (' . $this->diagnostic . '): ' . $e->getMessage());
        }
        return $this->connected;
    }

    public function diagnostic(): string
    {
        return $this->diagnostic;
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null && !$this->isConnected()) {
            throw new DatabaseUnavailableException();
        }
        return $this->pdo;
    }

    /**
     * @param array<int,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    public function select(string $sql, array $params = []): array
    {
        $stmt = $this->run($sql, $params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $this->normalizeTypes($stmt, $rows);
    }

    /**
     * @param array<int,mixed> $params
     * @return array<string,mixed>|null
     */
    public function selectOne(string $sql, array $params = []): ?array
    {
        $rows = $this->select($sql, $params);
        return $rows[0] ?? null;
    }

    /** First column of the first row (e.g. COUNT(*)), or null. */
    public function scalar(string $sql, array $params = []): mixed
    {
        $row = $this->selectOne($sql, $params);
        return $row === null ? null : reset($row);
    }

    /** INSERT / UPDATE / DELETE. Returns the number of affected rows. */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /** INSERT and return the new AUTO_INCREMENT id. */
    public function insert(string $sql, array $params = []): int
    {
        $this->run($sql, $params);
        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * Run $work inside one database transaction. Commits when it returns,
     * rolls back if it throws (the exception is re-thrown).
     *
     * @template T
     * @param callable(Database):T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        $pdo = $this->pdo();
        if ($this->transactionDepth > 0) {
            // Already inside a transaction: join it.
            return $work($this);
        }
        $pdo->beginTransaction();
        $this->transactionDepth++;
        try {
            $result = $work($this);
            $this->transactionDepth--;
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            $this->transactionDepth--;
            if ($pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable) {
                    // ignore rollback errors
                }
            }
            throw $e;
        }
    }

    /**
     * Placeholders for an IN (...) list: inPlaceholders([1,2,3]) => "?, ?, ?".
     * Returns "NULL" for an empty list so `IN (NULL)` safely matches nothing.
     */
    public static function inPlaceholders(array $values): string
    {
        return $values === [] ? 'NULL' : implode(', ', array_fill(0, count($values), '?'));
    }

    /** Current UTC time in MySQL DATETIME format. */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** Convert an ISO date string (or timestamp) to MySQL DATETIME in UTC, or null if invalid. */
    public static function toDateTime(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return gmdate('Y-m-d H:i:s', $value);
        }
        $ts = strtotime((string) $value);
        return $ts === false ? null : gmdate('Y-m-d H:i:s', $ts);
    }

    // ------------------------------------------------------------------

    private function connect(): PDO
    {
        $c = $this->config;
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $c['host'], $c['port'], $c['database']);
        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false, // real prepared statements; ints come back as ints
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 15,
        ];
        if ($c['ssl']) {
            $ca = $c['sslCa'] ?? null;
            if ($ca === null && is_file('/etc/ssl/certs/ca-certificates.crt')) {
                $ca = '/etc/ssl/certs/ca-certificates.crt';
            }
            if ($ca !== null) {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $ca;
            }
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = (bool) $c['sslVerify'];
        }
        $pdo = new PDO($dsn, $c['user'], $c['password'], $options);
        // Store and compare all DATETIME values in UTC (same as the old server's toMySqlDateTime()).
        $pdo->exec("SET time_zone = '+00:00'");
        return $pdo;
    }

    private function run(string $sql, array $params): PDOStatement
    {
        $stmt = $this->pdo()->prepare($sql);
        $i = 1;
        foreach (array_values($params) as $value) {
            if ($value === null) {
                $stmt->bindValue($i, null, PDO::PARAM_NULL);
            } elseif (is_bool($value)) {
                $stmt->bindValue($i, $value ? 1 : 0, PDO::PARAM_INT);
            } elseif (is_int($value)) {
                $stmt->bindValue($i, $value, PDO::PARAM_INT);
            } elseif (is_float($value)) {
                $stmt->bindValue($i, (string) $value, PDO::PARAM_STR);
            } elseif (is_array($value) || is_object($value)) {
                $stmt->bindValue($i, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PDO::PARAM_STR);
            } else {
                $stmt->bindValue($i, (string) $value, PDO::PARAM_STR);
            }
            $i++;
        }
        $stmt->execute();
        return $stmt;
    }

    /**
     * DECIMAL columns (prices, totals, SUM()) come back from PDO as strings; turn them into floats.
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array<int,array<string,mixed>>
     */
    private function normalizeTypes(PDOStatement $stmt, array $rows): array
    {
        if ($rows === []) {
            return $rows;
        }
        $decimalCols = [];
        $count = $stmt->columnCount();
        for ($i = 0; $i < $count; $i++) {
            $meta = $stmt->getColumnMeta($i);
            $type = strtoupper((string) ($meta['native_type'] ?? ''));
            if ($meta !== false && in_array($type, ['NEWDECIMAL', 'DECIMAL'], true)) {
                $decimalCols[] = $meta['name'];
            }
        }
        if ($decimalCols === []) {
            return $rows;
        }
        foreach ($rows as &$row) {
            foreach ($decimalCols as $col) {
                if (isset($row[$col]) && is_string($row[$col]) && is_numeric($row[$col])) {
                    $row[$col] = (float) $row[$col];
                }
            }
        }
        unset($row);
        return $rows;
    }

    private static function classifyError(Throwable $e): string
    {
        $msg = strtolower($e->getMessage());
        $code = $e instanceof PDOException ? (int) ($e->errorInfo[1] ?? $e->getCode()) : 0;
        return match (true) {
            $code === 1045 || $code === 1044 => 'auth_failed',
            $code === 1049 => 'unknown_database',
            str_contains($msg, 'getaddrinfo') || str_contains($msg, 'name or service not known') => 'dns_not_found',
            str_contains($msg, 'refused') => 'connection_refused',
            str_contains($msg, 'timed out') || str_contains($msg, 'timeout') => 'timeout',
            str_contains($msg, 'ssl') || str_contains($msg, 'tls') => 'tls_error',
            default => 'connection_failed',
        };
    }
}
