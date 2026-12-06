<?php

declare(strict_types=1);

namespace MedEx\Core;

/**
 * Makes sure the PHP backend's own tables exist (database/medex_php_backend.sql).
 * Checked on every API request with one cheap query; created only when missing.
 */
final class SchemaManager
{
    public function __construct(private readonly Database $db)
    {
    }

    public function ensure(): void
    {
        if (!$this->db->isConnected()) {
            return;
        }
        // One fast check per request: `system_jobs` is the last table in the file,
        // so if it exists, all of them do. (Also covers a database that was dropped and re-imported.)
        if ($this->db->selectOne("SHOW TABLES LIKE 'system_jobs'") !== null) {
            return;
        }
        $file = MEDEX_PROJECT_ROOT . '/database/medex_php_backend.sql';
        if (!is_file($file)) {
            return;
        }
        foreach (self::statements((string) file_get_contents($file)) as $sql) {
            try {
                $this->db->pdo()->exec($sql);
            } catch (\Throwable $e) {
                error_log('[MedEx Schema] ' . $e->getMessage());
                return; // try again on the next request
            }
        }
    }

    /** Split a .sql file into statements (no stored procedures in this file). */
    public static function statements(string $sql): array
    {
        $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
        return array_values(array_filter(array_map('trim', explode(';', $sql)), fn ($s) => $s !== ''));
    }
}
