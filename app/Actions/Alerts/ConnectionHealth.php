<?php

namespace App\Actions\Alerts;

use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Link;
use App\Models\NetworkInterface;
use App\Models\Outage;
use App\Support\SpeedHistory;
use App\Support\Upstreams;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The connection_health condition: an internet connection that is worse than it usually is.
 * It watches internet devices and every device with a WAN port (by description, the same
 * `mymate.baselines.wan_pattern` the baselines use), compares sliding windows of raw ping
 * samples with the device's nightly baseline (device_baselines), and reports:
 *
 * - latency: the fastest 10% of the last 10 minutes is above the usual p90 plus a margin
 *   (max(5 ms, 25% of the usual median)) AND at least 1.3x the usual p10. The floor ignores
 *   congestion spikes and moves when the path or the provider gets slower;
 * - loss: lost / sent over the last 60 minutes at or over 3% (5% is critical) AND at least 10x
 *   the device's usual loss. Samples within a minute of a drop don't count, so a flapping link
 *   isn't reported twice;
 * - flapping: 3 or more drops in the last 30 minutes, where a drop is a recorded outage: the device
 *   missed enough sweeps in a row to be marked down (ping.fail_threshold). The saved samples are too
 *   coarse for this, one a minute: they missed most outages shorter than a minute, though each one
 *   can send a device down alert. A lone sample that lost every ping isn't a drop, it's common on
 *   satellite and wireless links;
 * - port speed: a WAN port negotiated slower than the fastest speed it held in the last 30 days.
 *
 * Latency, loss and flapping on one device make one event (`device:{id}:health`), with a likely
 * cause from what else is going on: flapping, saturated (the WAN port is near its speed or its
 * busiest), path_change (slower with no loss) or provider (losing packets on a quiet link). A
 * port speed drop is its own event per port (`device:{id}:iface:{id}:speed`), because it tends
 * to last for days and shouldn't hide a later latency problem. Down devices are left to
 * device_down, except for flapping: a flapping device is down much of the time, and skipping it
 * then would clear the alert (and restart a policy's hold) on every drop. A device whose upstream
 * is unhealthy too is grouped under the upstream's alert (see group()). The thresholds come from
 * backtests against production ping history.
 */
final class ConnectionHealth
{
    public const LATENCY_WINDOW_MIN = 10;

    public const LOSS_WINDOW_MIN = 60;

    public const FLAP_WINDOW_MIN = 30;

    public const SPEED_HISTORY_DAYS = 30;

    /** Defaults for the policy params, also the editor's defaults. */
    public const DEFAULTS = [
        'latency_margin_ms' => 5.0,
        'latency_margin_pct' => 25.0,
        'latency_ratio' => 1.3,
        'loss_pct' => 3.0,
        'loss_critical_pct' => 5.0,
        'loss_ratio' => 10.0,
        'flap_drops' => 3,
        'upstream_grace_minutes' => 20,
    ];

    /** Answered samples a window needs before it is judged (a window is one sample a minute). */
    private const MIN_LATENCY_SAMPLES = 5;

    private const MIN_LOSS_SAMPLES = 30;

    /**
     * @param  array<string, mixed>  $params  the policy params
     * @param  callable(Builder, string): void  $scope  narrows a device query to the policy's scope
     * @return array<string, ActiveAlert>
     */
    public function __invoke(array $params, callable $scope, ?CarbonInterface $now = null): array
    {
        $now = ($now ?? now())->copy()->startOfMinute();
        $p = $this->params($params);

        $targets = $this->targets($scope);
        if ($targets === []) {
            return [];
        }
        $wanPorts = $this->wanPorts($targets);

        return $this->group($this->health($targets, $wanPorts, $p, $now), $targets, $p)
            + $this->speedDrops($targets, array_filter(
                $wanPorts,
                fn (int $id) => $targets[$id]->status !== DeviceStatus::Down,
                ARRAY_FILTER_USE_KEY,
            ), $now);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, float>
     */
    private function params(array $params): array
    {
        $out = [];
        foreach (self::DEFAULTS as $key => $default) {
            $v = $params[$key] ?? null;
            $out[$key] = is_numeric($v) ? (float) $v : (float) $default;
        }

        return $out;
    }

    /**
     * Devices on watch, keyed by id. Down ones are included, but only judged for flapping.
     *
     * @param  callable(Builder, string): void  $scope
     * @return array<int, Device>
     */
    private function targets(callable $scope): array
    {
        $wan = NetworkInterface::query()
            ->whereRaw('description ~* ?', [self::wanPattern()])
            ->select('device_id');

        $query = Device::query()
            ->where(fn (Builder $q) => $q->where('device_type', DeviceType::Internet)->orWhereIn('id', $wan));
        $scope($query, 'id');

        return $query->get(['id', 'name', 'mgmt_ip', 'device_type', 'status'])->keyBy('id')->all();
    }

    /**
     * The WAN ports whose traffic tells a device's story: a router's own WAN-described ports, and
     * for an internet device the port at the other end of its links (the router port it hangs
     * off). Ports with no speed and no description still count for traffic.
     *
     * @param  array<int, Device>  $targets
     * @return array<int, list<array{id: int, device_id: int, name: string, speed_mbps: int|null, oper_status: string|null, own: bool}>>
     */
    private function wanPorts(array $targets): array
    {
        $out = [];
        $ids = array_keys($targets);
        $own = NetworkInterface::query()
            ->whereIntegerInRaw('device_id', $ids)
            ->whereRaw('description ~* ?', [self::wanPattern()])
            ->get(['id', 'device_id', 'name', 'speed_mbps', 'oper_status']);
        foreach ($own as $if) {
            $out[$if->device_id][] = self::port($if, true);
        }

        // Only internet devices borrow their neighbour's port: a router's links to its LAN
        // switches aren't its connection.
        $ids = array_keys(array_filter($targets, fn (Device $d) => $d->device_type === DeviceType::Internet));
        if ($ids === []) {
            return $out;
        }
        $links = Link::query()
            ->where(fn (Builder $q) => $q
                ->whereIntegerInRaw('a_device_id', $ids)->whereNotNull('b_interface_id')
                ->orWhere(fn (Builder $q) => $q->whereIntegerInRaw('b_device_id', $ids)->whereNotNull('a_interface_id')))
            ->get(['a_device_id', 'a_interface_id', 'b_device_id', 'b_interface_id']);
        $far = [];
        foreach ($links as $l) {
            if (in_array($l->a_device_id, $ids, true) && $l->b_interface_id !== null) {
                $far[$l->a_device_id][] = (int) $l->b_interface_id;
            }
            if (in_array($l->b_device_id, $ids, true) && $l->a_interface_id !== null) {
                $far[$l->b_device_id][] = (int) $l->a_interface_id;
            }
        }
        if ($far !== []) {
            $ifs = NetworkInterface::query()
                ->whereIntegerInRaw('id', array_merge(...array_values($far)))
                ->get(['id', 'device_id', 'name', 'speed_mbps', 'oper_status'])->keyBy('id');
            foreach ($far as $deviceId => $ifIds) {
                foreach (array_unique($ifIds) as $ifId) {
                    if (isset($ifs[$ifId])) {
                        $out[$deviceId][] = self::port($ifs[$ifId], false);
                    }
                }
            }
        }

        return $out;
    }

    /** @return array{id: int, device_id: int, name: string, speed_mbps: int|null, oper_status: string|null, own: bool} */
    private static function port(NetworkInterface $if, bool $own): array
    {
        return [
            'id' => (int) $if->id,
            'device_id' => (int) $if->device_id,
            'name' => (string) $if->name,
            'speed_mbps' => $if->speed_mbps !== null && (int) $if->speed_mbps > 0 ? (int) $if->speed_mbps : null,
            'oper_status' => $if->oper_status,
            'own' => $own,
        ];
    }

    /**
     * Latency, loss and flapping, one event per device.
     *
     * @param  array<int, Device>  $targets
     * @param  array<int, list<array{id: int, device_id: int, name: string, speed_mbps: int|null, oper_status: string|null, own: bool}>>  $wanPorts
     * @param  array<string, float>  $p
     * @return array<string, ActiveAlert>
     */
    private function health(array $targets, array $wanPorts, array $p, CarbonInterface $now): array
    {
        $to = $now->copy();
        $latFrom = $now->copy()->subMinutes(self::LATENCY_WINDOW_MIN);
        $lossFrom = $now->copy()->subMinutes(self::LOSS_WINDOW_MIN);
        $flapFrom = $now->copy()->subMinutes(self::FLAP_WINDOW_MIN);
        $from = $lossFrom->copy()->subMinute(); // one more minute, so the first sample's neighbour is seen

        $rows = DB::select(<<<'SQL'
            WITH s AS (
                SELECT device_id, ts, rtt_ms, loss_pct, (rtt_ms IS NULL OR loss_pct >= 100) AS down
                FROM ping_samples
                WHERE device_id = ANY (?::bigint[]) AND ts >= ? AND ts < ?
            ),
            m AS (
                SELECT *,
                    bool_or(down) OVER (PARTITION BY device_id ORDER BY ts
                        RANGE BETWEEN INTERVAL '1 minute' PRECEDING AND INTERVAL '1 minute' FOLLOWING) AS near_down
                FROM s
            )
            SELECT device_id,
                percentile_cont(0.1) WITHIN GROUP (ORDER BY rtt_ms) FILTER (WHERE NOT down AND ts >= ?) AS lat_p10,
                percentile_cont(0.5) WITHIN GROUP (ORDER BY rtt_ms) FILTER (WHERE NOT down AND ts >= ?) AS lat_p50,
                count(*) FILTER (WHERE NOT down AND ts >= ?) AS lat_n,
                avg(loss_pct) FILTER (WHERE NOT near_down AND ts >= ?) AS loss,
                count(*) FILTER (WHERE NOT near_down AND ts >= ?) AS loss_n
            FROM m
            GROUP BY device_id
        SQL, [
            '{'.implode(',', array_keys($targets)).'}', self::ts($from), self::ts($to),
            self::ts($latFrom), self::ts($latFrom), self::ts($latFrom),
            self::ts($lossFrom), self::ts($lossFrom),
        ]);
        if ($rows === []) {
            return [];
        }

        $baselines = DB::table('device_baselines')
            ->whereIntegerInRaw('device_id', array_column($rows, 'device_id'))
            ->get(['device_id', 'rtt_p10', 'rtt_p50', 'rtt_p90', 'loss_pct'])->keyBy('device_id');

        $traffic = $this->traffic($wanPorts, $latFrom, $to);

        // Up to the end of this minute: an outage counts as soon as it's recorded.
        $dropsBy = Outage::query()->toBase()
            ->whereIntegerInRaw('device_id', array_column($rows, 'device_id'))
            ->whereBetween('started_at', [$flapFrom, $now->copy()->endOfMinute()])
            ->groupBy('device_id')->selectRaw('device_id, count(*) AS n')->pluck('n', 'device_id');

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r->device_id;
            $b = $baselines[$id] ?? null;
            $isDown = $targets[$id]->status === DeviceStatus::Down;
            $signals = [];
            $evidence = ['windows' => [
                'latency_min' => self::LATENCY_WINDOW_MIN,
                'loss_min' => self::LOSS_WINDOW_MIN,
                'flap_min' => self::FLAP_WINDOW_MIN,
            ]];

            // Latency: needs a baseline.
            if ($b !== null && $r->lat_p10 !== null && (int) $r->lat_n >= self::MIN_LATENCY_SAMPLES) {
                $p10 = (float) $r->lat_p10;
                $limit = (float) $b->rtt_p90 + max($p['latency_margin_ms'], $p['latency_margin_pct'] / 100 * (float) $b->rtt_p50);
                $evidence['latency'] = [
                    'p10_ms' => round($p10, 2),
                    'p50_ms' => round((float) $r->lat_p50, 2),
                    'samples' => (int) $r->lat_n,
                    'usual_p10_ms' => round((float) $b->rtt_p10, 2),
                    'usual_p50_ms' => round((float) $b->rtt_p50, 2),
                    'usual_p90_ms' => round((float) $b->rtt_p90, 2),
                    'limit_ms' => round($limit, 2),
                ];
                if (! $isDown && $p10 > $limit && $p10 >= $p['latency_ratio'] * (float) $b->rtt_p10) {
                    $signals[] = 'latency';
                }
            }

            // Loss: needs a baseline too, so a naturally lossy link is judged against itself.
            if ($b !== null && $r->loss !== null && (int) $r->loss_n >= self::MIN_LOSS_SAMPLES) {
                $loss = (float) $r->loss;
                $usual = (float) $b->loss_pct;
                $limit = max($p['loss_pct'], $p['loss_ratio'] * $usual);
                $evidence['loss'] = [
                    'pct' => round($loss, 2),
                    'samples' => (int) $r->loss_n,
                    'usual_pct' => round($usual, 3),
                    'limit_pct' => round($limit, 2),
                ];
                if (! $isDown && $loss >= $limit) {
                    $signals[] = 'loss';
                    $evidence['loss']['level'] = $loss >= $p['loss_critical_pct'] ? 'critical' : 'warning';
                }
            }

            // Flapping: drops are drops, baseline or not, and also while the device is in one. A device
            // that stays down stops counting once its drops are older than the window.
            $drops = (int) ($dropsBy[$id] ?? 0);
            $evidence['drops'] = $drops;
            if ($drops >= $p['flap_drops']) {
                $signals[] = 'flapping';
            }

            if ($signals === []) {
                continue;
            }

            $t = $traffic[$id] ?? null;
            if ($t !== null) {
                $evidence['traffic'] = $t;
            }
            $evidence['signals'] = $signals;
            $cause = self::cause($signals, $t);

            $out["device:{$id}:health"] = new ActiveAlert(
                self::message($targets[$id], $signals, $evidence, $cause),
                $evidence,
                $cause,
            );
        }

        return $out;
    }

    /**
     * Upstream grouping. A device whose upstream (explicit parent, or the internet device its link
     * leads to) is unhealthy too is most likely suffering from that upstream: its alert is put under
     * the highest unhealthy ancestor's, which lists it, and isn't sent on its own. So a sick provider
     * makes one alert, not one for the provider's IP and another for the router behind it.
     *
     * A device with upstreams holds at least `upstream_grace_minutes` before it fires alone, so an
     * upstream that crosses the line a little later still takes it in. And a device that is worse
     * while one of its upstreams is down is most likely running on its other connection: cause
     * failover.
     *
     * @param  array<string, ActiveAlert>  $alerts  the health alerts, keyed device:{id}:health
     * @param  array<int, Device>  $targets
     * @param  array<string, float>  $p
     * @return array<string, ActiveAlert>
     */
    private function group(array $alerts, array $targets, array $p): array
    {
        if ($alerts === []) {
            return [];
        }
        $up = Upstreams::build();
        $unhealthy = [];
        foreach (array_keys($alerts) as $key) {
            $unhealthy[self::deviceId($key)] = true;
        }
        $grace = (int) $p['upstream_grace_minutes'];

        // Upstreams that are down, by name, for the failover cause. A paused one isn't: its status
        // is only the last thing it read before it was paused.
        $upIds = [];
        foreach (array_keys($unhealthy) as $id) {
            array_push($upIds, ...$up->of($id));
        }
        $down = $upIds === [] ? collect() : Device::query()
            ->whereIntegerInRaw('id', array_unique($upIds))
            ->where('status', DeviceStatus::Down)
            ->get(['id', 'name', 'mgmt_ip', 'monitored'])
            ->filter(fn (Device $d) => Device::countsAsLive($d->monitored))->keyBy('id');

        $out = [];
        $behind = [];
        foreach ($alerts as $key => $alert) {
            $id = self::deviceId($key);
            $root = $up->highestIn($id, $unhealthy);
            $hold = $up->of($id) === [] ? 0 : $grace;
            if ($root !== null) {
                $behind[$root][] = self::label($targets[$id]);
                $out[$key] = $alert->with([
                    'message' => $alert->message.' Upstream '.self::label($targets[$root]).' is unhealthy too.',
                    'evidence' => $alert->evidence + ['upstream' => ['device_id' => $root, 'name' => $targets[$root]->name]],
                    'rootKey' => "device:{$root}:health",
                    'holdMinutes' => $hold,
                ]);

                continue;
            }
            $downUp = array_values(array_filter($up->of($id), fn (int $u) => isset($down[$u])));
            if ($downUp !== [] && $alert->cause !== 'flapping') {
                $names = array_map(fn (int $u) => self::label($down[$u]), $downUp);
                $out[$key] = $alert->with([
                    'message' => preg_replace('/ Likely cause: .*$/', '', $alert->message)
                        .' Likely cause: failover, '.implode(', ', $names).(count($names) === 1 ? ' is' : ' are').' down.',
                    'evidence' => $alert->evidence + ['upstream_down' => $downUp],
                    'cause' => 'failover',
                    'holdMinutes' => $hold,
                ]);

                continue;
            }
            $out[$key] = $alert->with(['holdMinutes' => $hold]);
        }

        // Each root lists what's behind it.
        foreach ($behind as $root => $names) {
            $key = "device:{$root}:health";
            $alert = $out[$key];
            sort($names);
            $out[$key] = $alert->with([
                'message' => $alert->message.' Also affected behind it: '.implode(', ', $names).'.',
                'evidence' => $alert->evidence + ['behind' => count($names)],
            ]);
        }

        return $out;
    }

    private static function deviceId(string $key): int
    {
        return (int) explode(':', $key)[1];
    }

    /**
     * The busiest WAN port per device over the window, with its speed and usual peak. Also used by
     * site_health, to tell a site whose WAN is full from a slow segment inside it.
     *
     * @param  array<int, list<array{id: int, device_id: int, name: string, speed_mbps: int|null, oper_status: string|null, own: bool}>>  $wanPorts
     * @return array<int, array{port: string, interface_id: int, device_id: int, peak_bps: float, speed_mbps: int|null, usual_peak_bps: float|null, saturated: bool}>
     */
    public function traffic(array $wanPorts, CarbonInterface $from, CarbonInterface $to): array
    {
        $portIds = [];
        foreach ($wanPorts as $ports) {
            foreach ($ports as $port) {
                $portIds[] = $port['id'];
            }
        }
        if ($portIds === []) {
            return [];
        }

        $peaks = DB::table('interface_samples')
            ->whereIntegerInRaw('interface_id', $portIds)
            ->where('ts', '>=', self::ts($from))->where('ts', '<', self::ts($to))
            ->groupBy('interface_id')
            ->selectRaw('interface_id, max(greatest(coalesce(bps_in, 0), coalesce(bps_out, 0))) AS peak')
            ->pluck('peak', 'interface_id');
        $usual = DB::table('interface_baselines')
            ->whereIntegerInRaw('interface_id', $portIds)
            ->pluck('peak_bps_max', 'interface_id');

        $out = [];
        foreach ($wanPorts as $deviceId => $ports) {
            foreach ($ports as $port) {
                if (! isset($peaks[$port['id']])) {
                    continue;
                }
                $peak = (float) $peaks[$port['id']];
                $usualPeak = isset($usual[$port['id']]) ? (float) $usual[$port['id']] : null;
                $saturated = ($port['speed_mbps'] !== null && $peak >= 0.8 * $port['speed_mbps'] * 1e6)
                    || ($usualPeak !== null && $usualPeak > 0 && $peak >= 0.9 * $usualPeak);
                $row = [
                    'port' => $port['name'],
                    // Where its graph lives: an internet device's port is on the router at the other end.
                    'interface_id' => $port['id'],
                    'device_id' => $port['device_id'],
                    'peak_bps' => round($peak),
                    'speed_mbps' => $port['speed_mbps'],
                    'usual_peak_bps' => $usualPeak === null ? null : round($usualPeak),
                    'saturated' => $saturated,
                ];
                // Keep the port that tells the most: a saturated one, else the busiest.
                $cur = $out[$deviceId] ?? null;
                if ($cur === null || ($saturated && ! $cur['saturated'])
                    || ($saturated === $cur['saturated'] && $peak > $cur['peak_bps'])) {
                    $out[$deviceId] = $row;
                }
            }
        }

        return $out;
    }

    /**
     * WAN ports that negotiated slower than the fastest speed they held in the last 30 days, from
     * the speed history. A port that is down is interface_down's business.
     *
     * @param  array<int, Device>  $targets
     * @param  array<int, list<array{id: int, device_id: int, name: string, speed_mbps: int|null, oper_status: string|null, own: bool}>>  $wanPorts
     * @return array<string, ActiveAlert>
     */
    private function speedDrops(array $targets, array $wanPorts, CarbonInterface $now): array
    {
        $ports = [];
        foreach ($wanPorts as $deviceId => $list) {
            foreach ($list as $port) {
                if ($port['own'] && $port['speed_mbps'] !== null && $port['oper_status'] !== 'down') {
                    $ports[$port['id']] = ['device_id' => $deviceId] + $port;
                }
            }
        }
        if ($ports === []) {
            return [];
        }

        $best = SpeedHistory::fastestSince(array_keys($ports), $now->copy()->subDays(self::SPEED_HISTORY_DAYS));

        $out = [];
        foreach ($best as $interfaceId => $row) {
            $port = $ports[$interfaceId];
            $was = $row['best'];
            $is = (int) $port['speed_mbps'];
            if ($is >= $was) {
                continue;
            }
            $device = $targets[$port['device_id']];
            $evidence = [
                'port' => $port['name'],
                'interface_id' => $port['id'],
                'speed_mbps' => $is,
                'usual_speed_mbps' => $was,
                'changed_at' => $row['last_change'],
                'history_days' => self::SPEED_HISTORY_DAYS,
            ];
            $out["device:{$port['device_id']}:iface:{$port['id']}:speed"] = new ActiveAlert(
                'WAN port '.$port['name'].' on '.self::label($device).' is at '.self::mbps($is)
                    .', it was '.self::mbps($was).' in the last '.self::SPEED_HISTORY_DAYS.' days.',
                $evidence,
                'port_speed',
            );
        }

        return $out;
    }

    /**
     * @param  list<string>  $signals
     * @param  array{saturated: bool}|null  $traffic
     */
    private static function cause(array $signals, ?array $traffic): string
    {
        return match (true) {
            in_array('flapping', $signals, true) => 'flapping',
            $traffic !== null && $traffic['saturated'] => 'saturated',
            ! in_array('loss', $signals, true) => 'path_change',
            default => 'provider',
        };
    }

    /**
     * "Branch ISP (203.0.113.1): latency 75 ms, usually 30 ms; loss 6.1% over 60 min (usually
     * 0.1%), critical. WAN traffic 96 Mbps of 100 Mbps. Likely cause: the link is saturated."
     *
     * @param  list<string>  $signals
     * @param  array<string, mixed>  $e
     */
    private static function message(Device $device, array $signals, array $e, string $cause): string
    {
        $parts = [];
        if (in_array('latency', $signals, true)) {
            $l = $e['latency'];
            $parts[] = 'latency '.self::ms($l['p50_ms']).', usually '.self::ms($l['usual_p50_ms'])
                .' (fastest '.self::ms($l['p10_ms']).', usually '.self::ms($l['usual_p10_ms']).')';
        }
        if (in_array('loss', $signals, true)) {
            $l = $e['loss'];
            $parts[] = 'loss '.self::pct($l['pct']).' over '.self::LOSS_WINDOW_MIN.' min (usually '
                .self::pct($l['usual_pct']).'), '.$l['level'];
        }
        if (in_array('flapping', $signals, true)) {
            $parts[] = $e['drops'].' drops in '.self::FLAP_WINDOW_MIN.' min';
        }
        $text = self::label($device).': '.implode('; ', $parts).'.';

        if (isset($e['traffic'])) {
            $t = $e['traffic'];
            $text .= ' WAN traffic '.self::bps($t['peak_bps'])
                .($t['speed_mbps'] !== null ? ' of '.self::mbps($t['speed_mbps']) : '')
                .($t['usual_peak_bps'] !== null ? ', usual peak '.self::bps($t['usual_peak_bps']) : '').'.';
        }

        return $text.' Likely cause: '.match ($cause) {
            'flapping' => 'the connection keeps dropping.',
            'saturated' => 'the link is saturated.',
            'path_change' => 'a slower path or provider route (no loss).',
            default => 'the provider (losing packets on a link that isn\'t busy).',
        };
    }

    private static function label(Device $d): string
    {
        $name = $d->name !== null && $d->name !== '' ? $d->name : "device {$d->id}";

        return $d->mgmt_ip !== null && $d->mgmt_ip !== '' ? "{$name} ({$d->mgmt_ip})" : $name;
    }

    private static function ms(float $v): string
    {
        return ($v < 10 ? number_format($v, 1) : (string) (int) round($v)).' ms';
    }

    private static function pct(float $v): string
    {
        return ($v < 1 ? number_format($v, 2) : number_format($v, 1)).'%';
    }

    private static function mbps(int $v): string
    {
        return $v >= 1000 && $v % 1000 === 0 ? ($v / 1000).' Gbps' : "{$v} Mbps";
    }

    private static function bps(float $v): string
    {
        return $v >= 1e9 ? number_format($v / 1e9, 2).' Gbps' : (string) (int) round($v / 1e6).' Mbps';
    }

    public static function wanPattern(): string
    {
        return (string) config('mymate.baselines.wan_pattern', '^\s*wan[0-9]*([^[:alnum:]]|$)');
    }

    private static function ts(CarbonInterface $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }
}
