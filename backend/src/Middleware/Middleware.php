<?php

declare(strict_types=1);

namespace MedEx\Middleware;

use MedEx\Http\Request;
use MedEx\Http\Response;

/**
 * A step that runs before (and/or after) the controller.
 * Call $next($request) to continue, or return a Response to stop early.
 */
interface Middleware
{
    /** @param callable(Request):Response $next */
    public function handle(Request $request, callable $next): Response;
}
