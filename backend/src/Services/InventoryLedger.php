<?php

declare(strict_types=1);

namespace MedEx\Services;

use MedEx\Auth\AuthUser;
use MedEx\Core\Database;

/**
 * Module 4 (Inventory Management): every stock change is written to `inventory_movements`
 * (who, what, how much, before/after), and the pharmacy is warned when stock runs low.
 */
final class InventoryLedger
{
    public const TYPES = ['restock', 'sale_deduction', 'cancel_restock', 'return_restock', 'manual_adjustment', 'initial_stock'];

    public function __construct(private readonly Database $db, private readonly Notifier $notifier)
    {
    }

    public function record(
        int $productId,
        int $merchantId,
        string $productName,
        int $actorId,
        string $actorName,
        string $actorRole,
        string $type,
        int $delta,
        int $before,
        int $after,
        ?int $orderId,
        string $note
    ): void {
        $this->db->execute(
            'INSERT INTO inventory_movements (product_id, merchant_id, product_name, actor_id, actor_name, actor_role, movement_type, quantity_delta, stock_before, stock_after, reference_order_id, note, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$productId, $merchantId, $productName, $actorId, $actorName, $actorRole, $type, $delta, $before, $after, $orderId, $note, Database::now()]
        );
    }

    public function recordBy(AuthUser $actor, int $productId, int $merchantId, string $productName, string $type, int $delta, int $before, int $after, ?int $orderId, string $note): void
    {
        $this->record($productId, $merchantId, $productName, $actor->userId, "{$actor->firstName} {$actor->lastName}", $actor->role, $type, $delta, $before, $after, $orderId, $note);
    }

    /** Notify the pharmacy when a product is at or below its low-stock threshold. Returns true if notified. */
    public function warnIfLow(array $product, int $merchantId, string $messageTemplate): bool
    {
        $stock = (int) ($product['stock_quantity'] ?? 0);
        $threshold = (int) ($product['low_stock_threshold'] ?? 10);
        if (!empty($product['is_archived']) || $stock > $threshold) {
            return false;
        }
        $name = (string) $product['name'];
        $this->notifier->toUser(
            $merchantId,
            $stock <= 0 ? "Out of stock: {$name}" : "Low stock alert: {$name}",
            strtr($messageTemplate, ['{name}' => $name, '{stock}' => (string) $stock, '{threshold}' => (string) $threshold]),
            'System'
        );
        return true;
    }
}
