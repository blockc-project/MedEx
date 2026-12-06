<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Http\Request;
use MedEx\Http\Response;
use MedEx\Services\UploadService;

/**
 * Serves uploaded files. Product photos are public; prescriptions and verification
 * documents are only shown to their owner, the store involved, or an Admin.
 */
final class UploadController extends Controller
{
    /** GET /uploads/products/{fileName} (public) */
    public function productImage(Request $request): Response
    {
        $path = $this->container->uploads()->existingFile(UploadService::KIND_PRODUCT, $request->param('fileName'));
        if ($path === null) {
            $this->fail(404, 'Image not found.');
        }
        return Response::file($path, UploadService::mimeFor($path), 'public, max-age=86400');
    }

    /** GET /api/uploads/prescriptions/{fileName} — the customer, the pharmacy, or an Admin. */
    public function prescription(Request $request): Response
    {
        $user = $this->requireUser($request);
        $fileName = $request->param('fileName');
        $path = $this->container->uploads()->existingFile(UploadService::KIND_PRESCRIPTION, $fileName);
        if ($path === null) {
            $this->fail(400, 'Invalid file name.');
        }
        $rx = $this->db->selectOne(
            'SELECT resident_id, merchant_id FROM prescriptions WHERE storage_path = ? OR storage_path = ? LIMIT 1',
            [$fileName, "/api/uploads/prescriptions/{$fileName}"]
        );
        if ($rx === null || (!$user->isApprovedAdmin() && (int) $rx['resident_id'] !== $user->userId && (int) $rx['merchant_id'] !== $user->userId)) {
            $this->fail(403, 'Not authorized to view this prescription.');
        }
        return Response::file($path, UploadService::mimeFor($path));
    }

    /** GET /api/uploads/merchant-docs/{fileName} — the store owner or an Admin. */
    public function merchantDocument(Request $request): Response
    {
        $user = $this->requireUser($request);
        $fileName = $request->param('fileName');
        $path = $this->container->uploads()->existingFile(UploadService::KIND_MERCHANT_DOC, $fileName);
        if ($path === null) {
            $this->fail(400, 'Invalid file name.');
        }
        $apiPath = "/api/uploads/merchant-docs/{$fileName}";
        $owner = $this->db->selectOne(
            'SELECT user_id FROM merchant_profiles WHERE business_permit_url = ? OR government_id_url = ? LIMIT 1',
            [$apiPath, $apiPath]
        );
        if ($owner === null || (!$user->isApprovedAdmin() && (int) $owner['user_id'] !== $user->userId)) {
            $this->fail(403, 'Not authorized to view this merchant verification document.');
        }
        return Response::file($path, UploadService::mimeFor($path));
    }

    /** GET /api/uploads/rider-docs/{fileName} — the rider or an Admin. */
    public function riderDocument(Request $request): Response
    {
        $user = $this->requireUser($request);
        $fileName = $request->param('fileName');
        $path = $this->container->uploads()->existingFile(UploadService::KIND_RIDER_DOC, $fileName);
        if ($path === null) {
            $this->fail(400, 'Invalid file name.');
        }
        $apiPath = "/api/uploads/rider-docs/{$fileName}";
        $owner = $this->db->selectOne(
            'SELECT user_id FROM rider_profiles WHERE driver_license_url = ? OR vehicle_registration_url = ? LIMIT 1',
            [$apiPath, $apiPath]
        );
        if ($owner === null || (!$user->isApprovedAdmin() && (int) $owner['user_id'] !== $user->userId)) {
            $this->fail(403, 'Not authorized to view this rider verification document.');
        }
        return Response::file($path, UploadService::mimeFor($path));
    }
}
