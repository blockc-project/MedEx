<?php

declare(strict_types=1);

namespace MedEx\Services;

use MedEx\Core\Database;

/**
 * Live updates without a long-running server.
 *
 * When data changes, a small event row is written to `realtime_events`.
 * Each open browser asks GET /api/realtime/poll?since=<last id> every few seconds
 * and refreshes the parts of the screen that changed.
 *
 * Event types (same frames the old Server-Sent-Events stream used):
 *   {type:"sync", scope:"inventory"|"full"}                     -> reload data
 *   {type:"delta", table, eventType, newRow, oldRow}            -> patch one public row
 * Frames never contain private data (no names, addresses or phone numbers).
 */
final class RealtimeBus
{
    private const KEEP_SECONDS = 600;

    /** @var array<string,bool> one sync per scope per request is enough */
    private array $syncSent = [];

    public function __construct(private readonly Database $db)
    {
    }

    public function sync(string $scope = 'full'): void
    {
        if (isset($this->syncSent[$scope])) {
            return;
        }
        $this->syncSent[$scope] = true;
        $this->publish(['type' => 'sync', 'scope' => $scope === 'inventory' ? 'inventory' : 'full']);
    }

    /** Public catalog / store-status change: products, merchant_profiles, merchant_hours, addresses. */
    public function delta(string $table, string $eventType, ?array $newRow, ?array $oldRow): void
    {
        $this->publish([
            'type' => 'delta',
            'table' => $table,
            'eventType' => $eventType,
            'newRow' => $newRow,
            'oldRow' => $oldRow,
        ]);
    }

    /**
     * Events after $sinceId (max 200). With $sinceId = null only the current cursor is returned.
     *
     * @return array{cursor:int,events:array<int,array<string,mixed>>,reset:bool}
     */
    public function since(?int $sinceId): array
    {
        $latest = (int) ($this->db->scalar('SELECT COALESCE(MAX(event_id), 0) FROM realtime_events') ?? 0);
        if ($sinceId === null || $sinceId > $latest) {
            return ['cursor' => $latest, 'events' => [], 'reset' => $sinceId !== null];
        }
        $oldest = (int) ($this->db->scalar('SELECT COALESCE(MIN(event_id), 0) FROM realtime_events') ?? 0);
        $rows = $this->db->select(
            'SELECT event_id, frame FROM realtime_events WHERE event_id > ? ORDER BY event_id ASC LIMIT 200',
            [$sinceId]
        );
        $events = [];
        $cursor = $sinceId;
        foreach ($rows as $row) {
            $frame = json_decode((string) $row['frame'], true);
            if (is_array($frame)) {
                $events[] = $frame;
            }
            $cursor = (int) $row['event_id'];
        }
        // If the client fell behind further than we keep events, tell it to do a full reload.
        $reset = $oldest > 0 && $sinceId < $oldest - 1;
        return ['cursor' => $cursor, 'events' => $events, 'reset' => $reset];
    }

    private function publish(array $frame): void
    {
        $frame['ts'] = (int) (microtime(true) * 1000);
        try {
            $this->db->execute(
                'INSERT INTO realtime_events (frame, created_at) VALUES (?, ?)',
                [json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), Database::now()]
            );
            if (random_int(1, 50) === 1) {
                $this->db->execute(
                    'DELETE FROM realtime_events WHERE created_at < ?',
                    [gmdate('Y-m-d H:i:s', time() - self::KEEP_SECONDS)]
                );
            }
        } catch (\Throwable $e) {
            // Live updates are best-effort; never fail the user's action because of them.
            error_log('[MedEx Realtime] ' . $e->getMessage());
        }
    }
}
