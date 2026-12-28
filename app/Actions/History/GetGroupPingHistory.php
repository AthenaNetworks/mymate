<?php

namespace App\Actions\History;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * One ping history for several alike devices (Smokeshow's "7 access points"): at each moment the
 * group's typical latency, which is the median of its devices, and the worst packet loss any of
 * them had. So one bad device shows, and one slow one doesn't pass for the whole group. The shape
 * is GetDeviceHistory's, plus which device lost the most.
 *
 * The loss average is that device's own. Averaging the worst of every moment would add up different
 * devices' losses and make the group look worse than any device in it.
 */
class GetGroupPingHistory
{
    public function __construct(private readonly HistoryQuery $history) {}

    /**
     * @param  non-empty-list<int>  $ids
     * @return array<string, mixed>
     */
    public function __invoke(array $ids, Carbon $from, Carbon $to, ?int $points = null): array
    {
        $grid = HistoryGrid::build($from, $to, $points);
        $in = 'device_id IN ('.implode(',', array_fill(0, count($ids), '?')).')';
        [$inner, $params] = $this->history->sql('ping', $grid, $to, ['rtt_ms' => ['avg', 'min', 'max'], 'loss_pct' => ['avg'], 'jitter_ms' => ['avg']], $in, $ids);

        $median = fn (string $col) => "percentile_cont(0.5) WITHIN GROUP (ORDER BY {$col}) AS {$col}";
        $rows = DB::select(
            "WITH per AS MATERIALIZED ({$inner})
            SELECT bucket, NULL::bigint AS device_id, {$median('rtt_ms')}, {$median('rtt_ms_min')}, {$median('rtt_ms_max')}, {$median('jitter_ms')}, max(loss_pct) AS loss_pct
            FROM per GROUP BY bucket
            UNION ALL
            SELECT NULL, device_id, NULL, NULL, NULL, NULL, avg(loss_pct) FROM per GROUP BY device_id",
            $params,
        );

        $blank = array_fill(0, count($grid['buckets']), null);
        $rtt = ['avg' => $blank, 'min' => $blank, 'max' => $blank];
        $loss = $jitter = $blank;
        $worst = null;
        $num = fn (mixed $v): ?float => $v === null ? null : round((float) $v, 3);
        foreach ($rows as $r) {
            if ($r->bucket === null) {
                if ($r->loss_pct !== null && ($worst === null || [(float) $r->loss_pct, -$r->device_id] > [$worst['loss'], -$worst['device_id']])) {
                    $worst = ['device_id' => (int) $r->device_id, 'loss' => (float) $r->loss_pct];
                }

                continue;
            }
            $i = $grid['indexOf'][$r->bucket] ?? null;
            if ($i === null) {
                continue;
            }
            $rtt['avg'][$i] = $num($r->rtt_ms);
            $rtt['min'][$i] = $num($r->rtt_ms_min);
            $rtt['max'][$i] = $num($r->rtt_ms_max);
            $jitter[$i] = $num($r->jitter_ms);
            $loss[$i] = $num($r->loss_pct);
        }

        $series = fn (string $metric, string $label, string $unit, array $data, array $stats = []) => [
            'key' => null, 'metric' => $metric, 'label' => $label, 'unit' => $unit,
            'avg' => $data['avg'], 'max' => $data['max'] ?? null, 'min' => $data['min'] ?? null,
            'stats' => $stats + GetDeviceHistory::stats($data['avg'], $data['max'] ?? null),
        ];

        return [
            'family' => 'ping',
            'tier' => $grid['tier'],
            'step' => $grid['bucketSeconds'],
            'origin' => $grid['origin']->format('Y-m-d H:i:s'),
            'count' => count($blank),
            'from' => $from->toIso8601ZuluString(),
            'to' => $to->toIso8601ZuluString(),
            'aggregate' => true,
            'p95_resolution' => null,
            'series' => [
                $series('rtt_ms', 'Round trip', 'ms', $rtt),
                $series('loss_pct', 'Packet loss', '%', ['avg' => $loss], $worst === null ? [] : ['avg' => $num($worst['loss'])]),
                $series('jitter_ms', 'Jitter', 'ms', ['avg' => $jitter]),
            ],
            'worst' => $worst === null ? null : ['device_id' => $worst['device_id'], 'loss_pct' => $num($worst['loss'])],
        ];
    }
}
