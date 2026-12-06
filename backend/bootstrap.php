<?php

declare(strict_types=1);

/**
 * Shared startup for the web entry point (public/index.php), CLI scripts (bin/*) and tests.
 *
 * 1. Loads classes through Composer's PSR-4 autoloader (vendor/autoload.php).
 *    If `composer install` has not been run yet (e.g. a fresh XAMPP copy), a small
 *    PSR-4 fallback autoloader with the same MedEx\ => src/ mapping is used instead.
 * 2. Loads settings from the project's .env file into the environment.
 */

define('MEDEX_BACKEND_ROOT', __DIR__);
define('MEDEX_PROJECT_ROOT', dirname(__DIR__));

$composerAutoload = __DIR__ . '/vendor/autoload.php';
if (is_file($composerAutoload)) {
    require $composerAutoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'MedEx\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $relative = substr($class, strlen($prefix));
        $baseDir = str_starts_with($relative, 'Tests\\') ? __DIR__ . '/tests/' : __DIR__ . '/src/';
        if (str_starts_with($relative, 'Tests\\')) {
            $relative = substr($relative, strlen('Tests\\'));
        }
        $file = $baseDir . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
}

// .env lives in the project root (same file the frontend docs refer to); backend/.env also works.
\MedEx\Core\Env::load([MEDEX_PROJECT_ROOT . '/.env', __DIR__ . '/.env']);

date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');
