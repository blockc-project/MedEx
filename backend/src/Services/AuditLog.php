<?php

declare(strict_types=1);

namespace MedEx\Services;

use MedEx\Auth\AuthUser;
use MedEx\Core\Database;

/**
 * Module 9 (Admin): permanent record of sensitive staff actions in `audit_logs`
 * (creating staff accounts, permission changes, rider assignment and suspension, ...).
 */
final class AuditLog
{
    public function __construct(private readonly Database $db)
    {
    }

    public function write(AuthUser $actor, string $action, string $entity, string|int $entityId, string $details): void
    {
        $this->db->execute(
            'INSERT INTO audit_logs (user_id, actor_name, action, entity, entity_id, before_after, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$actor->userId, $actor->fullName(), $action, $entity, (string) $entityId, $details, Database::now()]
        );
    }
}
