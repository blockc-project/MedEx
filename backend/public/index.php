<?php

declare(strict_types=1);

/**
 * Front controller: every request that is not a real file comes here.
 *  - /api/... and /uploads/products/...  -> the PHP OOP API (MedEx\Core\App)
 *  - anything else                         -> the built React app (dist/index.html)
 */

require dirname(__DIR__) . '/bootstrap.php';

// Errors go to the server log, never into the JSON the browser receives.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

use MedEx\Core\App;
use MedEx\Core\Config;
use MedEx\Http\Request;
use MedEx\Http\Response;

$path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');

if (str_starts_with($path, '/api/') || str_starts_with($path, '/uploads/products/')) {
    try {
        $request = Request::fromGlobals();
        $response = App::create()->handle($request);
    } catch (\MedEx\Exceptions\HttpException $e) {
        $response = Response::error($e->status(), $e->getMessage());
    }
    $response->send();
    return;
}

// ---- Single-page React app (production build in dist/) ----
$dist = Config::frontendDistDir();
$file = realpath($dist . $path);
if ($file !== false && str_starts_with($file, realpath($dist) . DIRECTORY_SEPARATOR) && is_file($file)) {
    $types = [
        'js' => 'text/javascript', 'mjs' => 'text/javascript', 'css' => 'text/css', 'html' => 'text/html; charset=utf-8',
        'json' => 'application/json', 'webmanifest' => 'application/manifest+json', 'svg' => 'image/svg+xml',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp',
        'ico' => 'image/x-icon', 'woff2' => 'font/woff2', 'txt' => 'text/plain', 'pdf' => 'application/pdf',
    ];
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
    if (str_contains($path, '/assets/')) {
        header('Cache-Control: public, max-age=31536000, immutable');
    }
    readfile($file);
    return;
}

$index = $dist . '/index.html';
if (is_file($index)) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    readfile($index);
    return;
}

http_response_code(200);
header('Content-Type: text/plain; charset=utf-8');
echo "MedEx PHP API is running. Build the React app with `npm run build` to serve the website from here.\n";
