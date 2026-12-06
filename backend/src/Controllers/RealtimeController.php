<?php

declare(strict_types=1);

namespace MedEx\Controllers;

use MedEx\Http\Request;
use MedEx\Http\Response;

/**
 * GET /api/realtime/poll?since=<cursor> — live updates by short polling (see RealtimeBus).
 * Returns {cursor, events[], reset}. The browser calls it every few seconds.
 */
final class RealtimeController extends Controller
{
    public function poll(Request $request): Response
    {
        $this->requireDatabase();
        $since = $request->query('since');
        $sinceId = (is_string($since) && preg_match('/^\d+$/', $since)) ? (int) $since : null;
        return $this->ok($this->realtime->since($sinceId));
    }
}
