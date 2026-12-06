<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Auth\AuthUser;
use MedEx\Core\Database;
use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Rules\MedexRules;
use MedEx\Services\UploadService;
use MedEx\Support\Val;

/**
 * Module 2 (Store) / Module 4 (Inventory): pharmacy product catalog.
 * Products are archived instead of deleted so old orders keep their history.
 */
final class ProductController extends Controller
{
    /** POST /api/products */
    public function create(Request $request): Response
    {
        $user = $this->requireUser($request);
        $b = $request->body();
        $merchantId = ($user->isApprovedAdmin() && Val::bool($b['merchant_id'] ?? null)) ? Val::int($b['merchant_id']) : $user->userId;
        if (!$user->isApprovedAdmin() && ($user->role !== 'merchant' || !$user->isApproved())) {
            $this->fail(403, 'Only approved pharmacy merchants can add products.');
        }
        $fields = $this->validatedFields($b);
        $imagePath = $this->resolveImage($b, Val::str($b['image_path'] ?? ''), "m{$merchantId}");

        $id = $this->db->insert(
            'INSERT INTO products (merchant_id, category_id, name, dosage_strength, description, image_path, unit, purchase_limit, is_listed, requires_prescription, regular_price, stock_quantity, low_stock_threshold, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$merchantId, $fields['category_id'], $fields['name'], $fields['dosage_strength'], $fields['description'], $imagePath,
                $fields['unit'], $fields['purchase_limit'], $fields['is_listed'], $fields['requires_prescription'],
                $fields['regular_price'], $fields['stock_quantity'], $fields['low_stock_threshold'], Database::now()]
        );
        $created = $this->db->selectOne('SELECT * FROM products WHERE product_id = ? LIMIT 1', [$id]);

        if ($created !== null) {
            if (!empty($created['is_listed']) && empty($created['is_archived'])) {
                $this->realtime->delta('products', 'INSERT', $created, null);
            }
            $stock = (int) $created['stock_quantity'];
            $ledger = $this->container->inventory();
            $ledger->recordBy($user, $id, $merchantId, (string) $created['name'], 'initial_stock', $stock, 0, $stock, null, 'Initial product catalog listing');
            if ($ledger->warnIfLow($created, $merchantId, '{name} currently has {stock} unit(s) left (alert threshold: {threshold}). Please restock soon.')) {
                $this->realtime->sync('full');
            }
        }
        return $this->ok(['product' => $created], 201);
    }

    /** PUT /api/products/{id} */
    public function update(Request $request): Response
    {
        $user = $this->requireUser($request);
        $productId = $request->intParam('id');
        $b = $request->body();
        $fields = $this->validatedFields($b);

        $existing = $this->ownedProduct($user, $productId, 'Not authorized to update this product.', 'merchant_id, image_path, stock_quantity');
        $merchantId = (int) $existing['merchant_id'];
        $currentImage = array_key_exists('image_path', $b) && $b['image_path'] !== null ? Val::raw($b['image_path']) : (string) ($existing['image_path'] ?? '');
        $imagePath = $this->resolveImage($b, trim($currentImage), "m{$merchantId}-p{$productId}");

        $prevStock = (int) $existing['stock_quantity'];
        $nextStock = $fields['stock_quantity'];
        $this->db->execute(
            'UPDATE products SET category_id = ?, name = ?, dosage_strength = ?, description = ?, image_path = ?,
                    unit = ?, purchase_limit = ?, is_listed = ?, requires_prescription = ?,
                    regular_price = ?, stock_quantity = ?, low_stock_threshold = ?, updated_at = ?
             WHERE product_id = ?',
            [$fields['category_id'], $fields['name'], $fields['dosage_strength'], $fields['description'], $imagePath,
                $fields['unit'], $fields['purchase_limit'], $fields['is_listed'], $fields['requires_prescription'],
                $fields['regular_price'], $nextStock, $fields['low_stock_threshold'], Database::now(), $productId]
        );
        $updated = $this->db->selectOne('SELECT * FROM products WHERE product_id = ? LIMIT 1', [$productId]);

        if ($updated !== null) {
            if (!empty($updated['is_listed']) && empty($updated['is_archived'])) {
                $this->realtime->delta('products', 'UPDATE', $updated, null);
            } else {
                $this->realtime->delta('products', 'DELETE', null, ['product_id' => $productId]);
            }
            $ledger = $this->container->inventory();
            if ($nextStock !== $prevStock) {
                $delta = $nextStock - $prevStock;
                $ledger->recordBy(
                    $user, $productId, $merchantId, (string) $updated['name'],
                    $delta > 0 ? 'restock' : 'manual_adjustment', $delta, $prevStock, $nextStock, null,
                    $delta > 0 ? 'Merchant restocked inventory' : 'Merchant adjusted stock count'
                );
            }
            if ($ledger->warnIfLow($updated, $merchantId, '{name} is running low with {stock} unit(s) remaining (threshold: {threshold}).')) {
                $this->realtime->sync('full');
            }
        }
        return $this->ok(['product' => $updated]);
    }

    /** DELETE /api/products/{id} — archive (hide) instead of deleting. */
    public function archive(Request $request): Response
    {
        $user = $this->requireUser($request);
        $productId = $request->intParam('id');
        $this->ownedProduct($user, $productId, 'Not authorized to archive this product.');
        $now = Database::now();
        $this->db->execute('UPDATE products SET is_archived = 1, is_listed = 0, archived_at = ?, updated_at = ? WHERE product_id = ?', [$now, $now, $productId]);
        $updated = $this->db->selectOne('SELECT * FROM products WHERE product_id = ? LIMIT 1', [$productId]);
        if ($updated !== null) {
            $this->realtime->delta('products', 'UPDATE', $updated, null);
        }
        return $this->ok(['archived' => true, 'unlistedInstead' => true, 'product' => $updated]);
    }

    /** POST /api/products/{id}/restore */
    public function restore(Request $request): Response
    {
        $user = $this->requireUser($request);
        $productId = $request->intParam('id');
        $this->ownedProduct($user, $productId, 'Not authorized to restore this product.');
        $this->db->execute('UPDATE products SET is_archived = 0, archived_at = NULL, is_listed = 1, updated_at = ? WHERE product_id = ?', [Database::now(), $productId]);
        $updated = $this->db->selectOne('SELECT * FROM products WHERE product_id = ? LIMIT 1', [$productId]);
        if ($updated !== null) {
            $this->realtime->delta('products', 'UPDATE', $updated, null);
        }
        return $this->ok(['product' => $updated]);
    }

    // ------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function validatedFields(array $b): array
    {
        $name = Val::str($b['name'] ?? '');
        if ($name === '') {
            $this->fail(400, 'Product name is required.');
        }
        $price = Val::numOrNan($b, 'regular_price');
        $priceCheck = MedexRules::validateRegularPrice($price);
        if (!$priceCheck->valid) {
            $this->fail(400, $priceCheck->error);
        }
        $purchaseLimit = Val::int($b['purchase_limit'] ?? null);
        $lowThreshold = Val::int($b['low_stock_threshold'] ?? null);
        return [
            'name' => $name,
            'category_id' => Val::int($b['category_id'] ?? null) ?: 1,
            'dosage_strength' => Val::str($b['dosage_strength'] ?? '') ?: null,
            'description' => Val::raw($b['description'] ?? ''),
            'unit' => Val::str($b['unit'] ?? '') ?: 'unit',
            'purchase_limit' => max(1, $purchaseLimit ?: 5),
            'is_listed' => ($b['is_listed'] ?? null) === false ? 0 : 1,
            'requires_prescription' => Val::bool($b['requires_prescription'] ?? null) ? 1 : 0,
            'regular_price' => $price,
            'stock_quantity' => max(0, Val::int($b['stock_quantity'] ?? null)),
            'low_stock_threshold' => max(0, $lowThreshold ?: 10),
        ];
    }

    /** New photo upload (data URL) wins; otherwise the given path must be a safe image URL. */
    private function resolveImage(array $b, string $imagePath, string $prefix): string
    {
        $upload = is_string($b['uploadedImageDataUrl'] ?? null) ? $b['uploadedImageDataUrl'] : '';
        if ($upload !== '' && str_starts_with($upload, 'data:')) {
            return $this->container->uploads()->saveDataUrl(UploadService::KIND_PRODUCT, $prefix, $upload);
        }
        if ($imagePath !== '' && !MedexRules::isSafeImageOrDocUrl($imagePath)) {
            $this->fail(400, 'Invalid product image path or URL.');
        }
        return $imagePath;
    }

    private function ownedProduct(AuthUser $user, int $productId, string $forbidden, string $columns = 'merchant_id'): array
    {
        $row = $this->db->selectOne("SELECT {$columns} FROM products WHERE product_id = ? LIMIT 1", [$productId]);
        if ($row === null) {
            $this->fail(404, 'Product not found.');
        }
        if (!$user->isApprovedAdmin() && ((int) $row['merchant_id'] !== $user->userId || !$user->isApproved())) {
            $this->fail(403, $forbidden);
        }
        return $row;
    }
}
