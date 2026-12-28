<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Reads the port speed history (`interface_speed_changes`): the fastest speed each port held over
 * a period, counting the speed already in effect when the period started. A port running slower
 * than that has dropped. Shared by the WAN port check (connection_health) and the uplink check
 * (site_health).
 */
final class SpeedHistory
{
    /**
     * @param  list<int>  $interfaceIds
     * @return array<int, array{best: int, last_change: string|null}> by interface id; ports with no history are left out
     */
    public static function fastestSince(array $interfaceIds, CarbonInterface $since): array
    {
        if ($interfaceIds === []) {
            return [];
        }
        $at = $since->format('Y-m-d H:i:s');
        $ids = '{'.implode(',', $interfaceIds).'}';

        $rows = DB::select(<<<'SQL'
            SELECT interface_id, max(new_speed_mbps) AS best,
                max(changed_at) FILTER (WHERE changed_at >= ?) AS last_change
            FROM (
                SELECT interface_id, new_speed_mbps, changed_at FROM interface_speed_changes
                WHERE interface_id = ANY (?::bigint[]) AND changed_at >= ?
                UNION ALL
                SELECT DISTINCT ON (interface_id) interface_id, new_speed_mbps, changed_at FROM interface_speed_changes
                WHERE interface_id = ANY (?::bigint[]) AND changed_at < ?
                ORDER BY interface_id, changed_at DESC
            ) h
            GROUP BY interface_id
        SQL, [$at, $ids, $at, $ids, $at]);

        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r->interface_id] = ['best' => (int) $r->best, 'last_change' => $r->last_change];
        }

        return $out;
    }
}
