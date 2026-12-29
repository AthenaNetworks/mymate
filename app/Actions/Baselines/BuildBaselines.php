<?php

namespace App\Actions\Baselines;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Rebuild every device's and every WAN port's "usual" figures (device_baselines,
 * interface_baselines). The connection health alerts compare live windows with these, so an
 * alert means "worse than this link normally is" rather than "over a fixed number".
 *
 * Devices: latency percentiles and the latency floor over the last `mymate.baselines.days` of raw
 * ping samples. The floor is the fastest 10% of each 10-minute window: queueing and spikes
 * barely move it, a slower path or a degraded provider does. Loss only counts answered sweeps,
 * so an outage shows up as an outage and not as weeks of "loss". A device needs
 * `min_samples` answered sweeps to get a baseline.
 *
 * WAN ports: the busiest direction's peak per day over `peak_days` of the hourly rollup, plus the
 * speed the port has negotiated now. A port counts as WAN when its description matches
 * `wan_pattern` ("wan - isp1 - ..." and the like).
 *
 * A device or port that no longer qualifies loses its row, so a stale baseline can never stand in
 * for a current one. Everything runs inside Postgres: on a 950-device fleet with a week of
 * one-minute samples and 166 WAN ports it takes about 20 seconds.
 */
class BuildBaselines
{
    /** @return array{devices: int, interfaces: int} rows written */
    public function __invoke(?CarbonInterface $now = null): array
    {
        $now = ($now ?? now())->copy()->startOfMinute();
        $days = max(1, (int) config('mymate.baselines.days', 7));
        $from = $now->copy()->subDays($days);
        $peakFrom = $now->copy()->subDays(max(1, (int) config('mymate.baselines.peak_days', 30)));

        return DB::transaction(function () use ($now, $from, $peakFrom): array {
            $devices = $this->devices($from, $now);
            $interfaces = $this->interfaces($peakFrom, $now);

            DB::table('device_baselines')->where('computed_at', '<', $now)->delete();
            DB::table('interface_baselines')->where('computed_at', '<', $now)->delete();

            return ['devices' => $devices, 'interfaces' => $interfaces];
        });
    }

    private function devices(CarbonInterface $from, CarbonInterface $to): int
    {
        $minSamples = max(1, (int) config('mymate.baselines.min_samples', 1440));

        return DB::affectingStatement(<<<'SQL'
            WITH raw AS (
                SELECT device_id, ts, rtt_ms, loss_pct, jitter_ms
                FROM ping_samples
                WHERE ts >= ? AND ts < ?
            ),
            answered AS (
                SELECT * FROM raw WHERE rtt_ms IS NOT NULL AND loss_pct < 100
            ),
            stats AS (
                SELECT device_id,
                    count(*) AS samples,
                    percentile_cont(0.1) WITHIN GROUP (ORDER BY rtt_ms) AS rtt_p10,
                    percentile_cont(0.5) WITHIN GROUP (ORDER BY rtt_ms) AS rtt_p50,
                    percentile_cont(0.9) WITHIN GROUP (ORDER BY rtt_ms) AS rtt_p90,
                    avg(loss_pct) AS loss_pct,
                    percentile_cont(0.5) WITHIN GROUP (ORDER BY jitter_ms) AS jitter_p50
                FROM answered
                GROUP BY device_id
            ),
            downs AS (
                SELECT device_id, count(*) AS down_samples FROM raw WHERE loss_pct >= 100 GROUP BY device_id
            ),
            win AS (
                SELECT device_id, percentile_cont(0.1) WITHIN GROUP (ORDER BY rtt_ms) AS f
                FROM answered
                GROUP BY device_id, date_bin('10 minutes', ts, TIMESTAMP '2000-01-01')
            ),
            wstat AS (
                SELECT device_id, count(*) AS windows,
                    percentile_cont(0.5) WITHIN GROUP (ORDER BY f) AS floor_p50,
                    percentile_cont(0.95) WITHIN GROUP (ORDER BY f) AS floor_p95
                FROM win
                GROUP BY device_id
            ),
            wmad AS (
                SELECT w.device_id, percentile_cont(0.5) WITHIN GROUP (ORDER BY abs(w.f - s.floor_p50)) AS floor_mad
                FROM win w JOIN wstat s USING (device_id)
                GROUP BY w.device_id
            )
            INSERT INTO device_baselines (device_id, window_from, window_to, samples, down_samples,
                rtt_p10, rtt_p50, rtt_p90, windows, floor_p50, floor_p95, floor_mad, loss_pct, jitter_p50, computed_at)
            SELECT s.device_id, ?, ?, s.samples, coalesce(d.down_samples, 0),
                s.rtt_p10, s.rtt_p50, s.rtt_p90, w.windows, w.floor_p50, w.floor_p95, m.floor_mad, s.loss_pct, s.jitter_p50, ?
            FROM stats s
            JOIN wstat w USING (device_id)
            JOIN wmad m USING (device_id)
            JOIN devices dev ON dev.id = s.device_id
            LEFT JOIN downs d USING (device_id)
            WHERE s.samples >= ?
            ON CONFLICT (device_id) DO UPDATE SET
                window_from = EXCLUDED.window_from, window_to = EXCLUDED.window_to,
                samples = EXCLUDED.samples, down_samples = EXCLUDED.down_samples,
                rtt_p10 = EXCLUDED.rtt_p10, rtt_p50 = EXCLUDED.rtt_p50, rtt_p90 = EXCLUDED.rtt_p90,
                windows = EXCLUDED.windows, floor_p50 = EXCLUDED.floor_p50, floor_p95 = EXCLUDED.floor_p95,
                floor_mad = EXCLUDED.floor_mad, loss_pct = EXCLUDED.loss_pct, jitter_p50 = EXCLUDED.jitter_p50,
                computed_at = EXCLUDED.computed_at
        SQL, [
            $this->ts($from), $this->ts($to),
            $this->ts($from), $this->ts($to), $this->ts($to),
            $minSamples,
        ]);
    }

    private function interfaces(CarbonInterface $from, CarbonInterface $to): int
    {
        $pattern = (string) config('mymate.baselines.wan_pattern', '^\s*wan[0-9]*([^[:alnum:]]|$)');
        $minDays = max(1, (int) config('mymate.baselines.min_peak_days', 3));

        return DB::affectingStatement(<<<'SQL'
            WITH wan AS (
                SELECT id, device_id, speed_mbps FROM interfaces WHERE description ~* ?
            ),
            daily AS (
                SELECT r.interface_id, date_trunc('day', r.bucket) AS day,
                    max(greatest(coalesce(r.bps_in_max, 0), coalesce(r.bps_out_max, 0))) AS peak
                FROM interface_rollup_1h r
                JOIN wan ON wan.id = r.interface_id
                WHERE r.bucket >= ? AND r.bucket < ?
                GROUP BY r.interface_id, date_trunc('day', r.bucket)
            )
            INSERT INTO interface_baselines (interface_id, device_id, speed_mbps, days, peak_bps_p50, peak_bps_max, computed_at)
            SELECT wan.id, wan.device_id, nullif(wan.speed_mbps, 0), count(*),
                percentile_cont(0.5) WITHIN GROUP (ORDER BY daily.peak), max(daily.peak), ?
            FROM daily JOIN wan ON wan.id = daily.interface_id
            GROUP BY wan.id, wan.device_id, wan.speed_mbps
            HAVING count(*) >= ?
            ON CONFLICT (interface_id) DO UPDATE SET
                device_id = EXCLUDED.device_id, speed_mbps = EXCLUDED.speed_mbps, days = EXCLUDED.days,
                peak_bps_p50 = EXCLUDED.peak_bps_p50, peak_bps_max = EXCLUDED.peak_bps_max,
                computed_at = EXCLUDED.computed_at
        SQL, [$pattern, $this->ts($from), $this->ts($to), $this->ts($to), $minDays]);
    }

    private function ts(CarbonInterface $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }
}
