<?php

declare(strict_types=1);

namespace MedEx\Middleware;

use MedEx\Http\Request;
use MedEx\Http\Response;

/** Adds safe default HTTP headers to every API response. */
final class SecurityHeaders implements Middleware
{
    public function handle(Request $request, callable $next): Response
    {
        return $next($request)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=()');
    }
}
