<?php

// Router script for PHP's built-in development server:
//   php -S localhost:8000 -t backend/public backend/public/router.php
// Real files in public/ are served directly; everything else goes to index.php.

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/' && is_file(__DIR__ . $path) && !str_ends_with($path, '.php')) {
    return false;
}
require __DIR__ . '/index.php';
