<?php

declare(strict_types=1);

namespace MedEx\Services;

use MedEx\Core\Config;
use MedEx\Exceptions\HttpException;

/**
 * Saves base64 "data:" uploads (product photos, prescriptions, store/rider documents)
 * to disk and returns the URL the app uses to show them.
 *
 * - Product photos are public:          /uploads/products/<file>
 * - Everything else needs a signed-in, authorized user: /api/uploads/<kind>/<file>
 * Files live outside the web root (the project's uploads/ folder by default, or UPLOADS_DIR).
 */
final class UploadService
{
    public const KIND_PRODUCT = 'product';
    public const KIND_PRESCRIPTION = 'prescription';
    public const KIND_MERCHANT_DOC = 'merchant_doc';
    public const KIND_RIDER_DOC = 'rider_doc';

    private const IMAGE_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    private const RX_MIMES = ['image/jpeg', 'image/png', 'application/pdf'];
    private const DOC_MIMES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
    ];
    private const FOLDERS = [
        self::KIND_PRODUCT => 'products',
        self::KIND_PRESCRIPTION => 'prescriptions',
        self::KIND_MERCHANT_DOC => 'merchant-docs',
        self::KIND_RIDER_DOC => 'rider-docs',
    ];

    public function __construct(private readonly ?string $baseDir = null)
    {
    }

    /**
     * @return string URL path to store in the database
     * @throws HttpException 400 when the file is not an allowed type or is too large
     */
    public function saveDataUrl(string $kind, string $prefix, string $dataUrl): string
    {
        $allowed = match ($kind) {
            self::KIND_PRODUCT => self::IMAGE_MIMES,
            self::KIND_MERCHANT_DOC, self::KIND_RIDER_DOC => self::DOC_MIMES,
            default => self::RX_MIMES,
        };
        $maxBytes = $kind === self::KIND_PRODUCT ? 4 * 1024 * 1024 : 10 * 1024 * 1024;
        [$mime, $bytes] = $this->decode($dataUrl, $allowed, $maxBytes);

        $dir = $this->folder($kind);
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new HttpException(500, 'Upload folder is not writable.');
        }
        $safePrefix = substr((string) preg_replace('/[^a-zA-Z0-9_-]/', '', $prefix), 0, 32) ?: 'file';
        $fileName = sprintf('%s-%d-%s.%s', $safePrefix, (int) (microtime(true) * 1000), bin2hex(random_bytes(4)), self::EXTENSIONS[$mime]);
        $path = $this->confinedPath($kind, $fileName);
        if ($path === null || file_put_contents($path, $bytes) === false) {
            throw new HttpException(500, 'Could not save the uploaded file.');
        }

        return match ($kind) {
            self::KIND_PRODUCT => "/uploads/products/{$fileName}",
            self::KIND_MERCHANT_DOC => "/api/uploads/merchant-docs/{$fileName}",
            self::KIND_RIDER_DOC => "/api/uploads/rider-docs/{$fileName}",
            default => "/api/uploads/prescriptions/{$fileName}",
        };
    }

    /** Absolute path of a stored file, or null if the name is unsafe or the file is missing. */
    public function existingFile(string $kind, string $fileName): ?string
    {
        $path = $this->confinedPath($kind, $fileName);
        return ($path !== null && is_file($path)) ? $path : null;
    }

    public static function mimeFor(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'pdf' => 'application/pdf',
            default => 'application/octet-stream',
        };
    }

    /** @return array{0:string,1:string} [mime, binary] */
    private function decode(string $dataUrl, array $allowed, int $maxBytes): array
    {
        if (!preg_match('#^data:([a-zA-Z0-9/+.-]+);base64,([A-Za-z0-9+/=\s]+)$#', $dataUrl, $m)) {
            throw HttpException::badRequest('Invalid file upload format.');
        }
        $mime = strtolower($m[1]);
        if (!in_array($mime, $allowed, true)) {
            throw HttpException::badRequest("Unsupported file type: {$mime}.");
        }
        $bytes = base64_decode((string) preg_replace('/\s+/', '', $m[2]), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > $maxBytes) {
            $mb = max(1, (int) round($maxBytes / (1024 * 1024)));
            throw HttpException::badRequest("File exceeds the {$mb} MB upload limit.");
        }
        return [$mime, $bytes];
    }

    private function folder(string $kind): string
    {
        $base = $this->baseDir ?? Config::uploadsDir();
        return $base . DIRECTORY_SEPARATOR . (self::FOLDERS[$kind] ?? 'prescriptions');
    }

    /** Blocks "../" tricks: the name must be a plain file name inside the folder. */
    private function confinedPath(string $kind, string $fileName): ?string
    {
        $clean = (string) preg_replace('/[^a-zA-Z0-9._-]/', '', basename($fileName));
        if ($clean === '' || $clean !== $fileName || str_starts_with($clean, '.')) {
            return null;
        }
        return $this->folder($kind) . DIRECTORY_SEPARATOR . $clean;
    }
}
