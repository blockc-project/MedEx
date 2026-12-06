<?php

declare(strict_types=1);

// Prints every API route: php backend/bin/routes.php
require dirname(__DIR__) . '/bootstrap.php';

foreach (MedEx\Core\App::create()->router()->list() as $route) {
    echo $route, PHP_EOL;
}
