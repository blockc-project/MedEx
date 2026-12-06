<?php

declare(strict_types=1);

namespace MedEx\Services;

use MedEx\Core\Database;

/**
 * In-app notifications (the bell icon), stored in the `notifications` table.
 */
final class Notifier
{
    public function __construct(private readonly Database $db)
    {
    }

    public function toUser(int $userId, string $title, string $message, string $type): void
    {
        if ($userId <= 0) {
            return;
        }
        $this->db->execute(
            'INSERT INTO notifications (user_id, title, message, notification_type, is_read, created_at) VALUES (?, ?, ?, ?, 0, ?)',
            [$userId, $title, $message, $type, Database::now()]
        );
    }

    /** Every approved Global Admin. */
    public function toAdmins(string $title, string $message, string $type): void
    {
        $this->db->execute(
            "INSERT INTO notifications (user_id, title, message, notification_type, is_read, created_at)
             SELECT user_id, ?, ?, ?, 0, ? FROM users WHERE role = 'admin' AND status = 'approved'",
            [$title, $message, $type, Database::now()]
        );
    }

    /** Every approved user with one of the given roles (e.g. customer_service + admin). */
    public function toRoles(array $roles, string $title, string $message, string $type): void
    {
        if ($roles === []) {
            return;
        }
        $this->db->execute(
            'INSERT INTO notifications (user_id, title, message, notification_type, is_read, created_at)
             SELECT user_id, ?, ?, ?, 0, ? FROM users WHERE role IN (' . Database::inPlaceholders($roles) . ") AND status = 'approved'",
            array_merge([$title, $message, $type, Database::now()], $roles)
        );
    }
}
