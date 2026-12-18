<?php

namespace App\Actions\Alerts;

use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\DeviceUpgrade;
use App\Models\Link;
use App\Models\NetworkInterface;
use App\Support\SiteGroups;
use App\Support\SpeedHistory;
use App\Support\Upstreams;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The site_health condition: problems inside a site, behind its router. Stage 2 of the connection
 * health work (context/intelligent-latency-loss-monitor.md). It watches switches, access points,
 * servers and the rest (not routers or internet devices, which connection_health covers):
 *
 * - restarting: a device that restarted 2+ times in 24 hours (a single restart is often planned;
 *   restarts during a firmware upgrade don't count). Devices that restarted together with a device
 *   above them (an AP losing PoE when its switch reboots) are grouped under that device's alert;
 * - uplink speed: the port a device hangs off its upstream by (its own end of the link, else the
 *   upstream's) negotiated slower than the fastest it held in the last 30 days;
 * - segment slow: a device and the devices behind it answer slower than the rest of the site.
 *   Each device's rise (fastest pings of the last 10 minutes minus its usual fastest) is compared
 *   with the median rise of the other devices at the site, leaving out its own branch so a faulty
 *   segment can't drag the reference up. A device that is slow on its own isn't a network fault (a
 *   switch's management CPU, a printer waking up): it takes at least half of the devices behind
 *   it, or a sibling end device, being slow too. Unconfirmed devices, and segments at a site whose
 *   WAN is full, go on the "slow to answer" list instead (cached, GET /api/site-health/slow).
 *
 * Sites come from SiteGroups (the device's Site, then topology, then an address block guess).
 * Replayed on production for 14-18 Dec (30 min hold): 5 slow segments a day, 13 of the 20 on one
 * router that wrongly parents 23 devices from other sites; restarts 1.75 a day after grouping;
 * about 5 devices on the slow to answer list at a time. Notes in context/intelligent-latency-loss-monitor.md.
 */
final class SiteHealth
{
    public const WINDOW_MIN = 10;

    public const SPEED_HISTORY_DAYS = 30;

    /** Defaults for the policy params, also the editor's defaults. */
    public const DEFAULTS = [
        'restart_count' => 2,
        'restart_hours' => 24,
        'segment_margin_ms' => 5.0,
        'segment_margin_pct' => 25.0,
    ];

    /** Where the last evaluation's "slow to answer" devices are kept, and for how long. */
    public const SLOW_CACHE_KEY = 'site_health:slow';

    private const SLOW_CACHE_MINUTES = 15;

    /** Answered sweeps a device needs in the window to be judged. */
    private const MIN_SAMPLES = 5;

    /** Devices with a reading a reference needs, after leaving out the device's own branch. */
    private const MIN_REFERENCE = 3;

    /** Restarts this close together count as one event (the device and those behind it). */
    private const TOGETHER_MIN = 10;

    /** Restarts in this much time around a firmware upgrade are planned. */
    private const UPGRADE_BEFORE_MIN = 5;

    private const UPGRADE_AFTER_MIN = 15;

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
        $up = Upstreams::build();

        return $this->restarts($targets, $up, $p, $now)
            + $this->uplinkSpeeds($targets, $up, $now)
            + $this->segments($targets, $up, $p, $now);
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
     * Devices on watch: not routers or internet devices, not down, narrowed by the policy scope.
     *
     * @param  callable(Builder, string): void  $scope
     * @return array<int, Device>
     */
    private function targets(callable $scope): array
    {
        $query = Device::query()
            ->where('status', '!=', DeviceStatus::Down)
            ->whereNotIn('device_type', [DeviceType::Router, DeviceType::Internet]);
        $scope($query, 'id');

        return $query->get(['id', 'name', 'mgmt_ip', 'device_type'])->keyBy('id')->all();
    }

    // ---- Restarts -------------------------------------------------------------------------

    /**
     * @param  array<int, Device>  $targets
     * @param  array<string, float>  $p
     * @return array<string, ActiveAlert>
     */
    private function restarts(array $targets, Upstreams $up, array $p, CarbonInterface $now): array
    {
        $hours = max(1, (int) $p['restart_hours']);
        $count = max(1, (int) $p['restart_count']);
        $since = $now->copy()->subHours($hours);
        $ids = array_keys($targets);

        $boots = DB::table('device_reboots')
            ->whereIntegerInRaw('device_id', $ids)
            ->where('booted_at', '>=', self::ts($since))->where('booted_at', '<=', self::ts($now))
            ->orderBy('booted_at')
            ->get(['device_id', 'booted_at', 'previous_uptime_s'])
            ->groupBy('device_id');
        if ($boots->isEmpty()) {
            return [];
        }

        // Firmware upgrades around then: their restarts are planned.
        $upgrades = DeviceUpgrade::query()
            ->whereIntegerInRaw('device_id', $boots->keys()->all())
            ->where(fn (Builder $q) => $q->whereNull('finished_at')->orWhere('finished_at', '>=', $since->copy()->subMinutes(self::UPGRADE_AFTER_MIN)))
            ->whereNotNull('started_at')
            ->get(['device_id', 'started_at', 'finished_at'])
            ->groupBy('device_id');

        $alerts = [];
        $last = [];
        foreach ($boots as $deviceId => $rows) {
            $deviceId = (int) $deviceId;
            $planned = 0;
            $kept = [];
            foreach ($rows as $r) {
                $at = Carbon::parse($r->booted_at, 'UTC');
                $inUpgrade = false;
                foreach ($upgrades[$deviceId] ?? [] as $u) {
                    $from = $u->started_at->copy()->subMinutes(self::UPGRADE_BEFORE_MIN);
                    $to = ($u->finished_at ?? $now)->copy()->addMinutes(self::UPGRADE_AFTER_MIN);
                    if ($at->betweenIncluded($from, $to)) {
                        $inUpgrade = true;
                        break;
                    }
                }
                if ($inUpgrade) {
                    $planned++;

                    continue;
                }
                $kept[] = ['at' => $at, 'previous_uptime_s' => $r->previous_uptime_s === null ? null : (int) $r->previous_uptime_s];
            }
            if (count($kept) < $count) {
                continue;
            }
            $latest = end($kept);
            $last[$deviceId] = $latest['at'];
            $device = $targets[$deviceId];
            $alerts["device:{$deviceId}:restarts"] = new ActiveAlert(
                self::label($device).': restarted '.count($kept).' times in the last '.$hours.' h, the last at '
                    .$latest['at']->format('Y-m-d H:i').' UTC'
                    .($latest['previous_uptime_s'] !== null ? ' (it had been up '.self::duration($latest['previous_uptime_s']).')' : '').'.',
                [
                    'device_id' => $deviceId,
                    'restarts' => count($kept),
                    'hours' => $hours,
                    'planned_skipped' => $planned,
                    'boots' => array_map(fn (array $b) => [
                        'at' => $b['at']->format('Y-m-d H:i:s'),
                        'previous_uptime_s' => $b['previous_uptime_s'],
                    ], array_slice($kept, -10)),
                ],
                'restarting',
            );
        }

        return $this->groupRestarts($alerts, $last, $targets, $up);
    }

    /**
     * A device that restarted at the same time as a restarting device above it most likely lost
     * power or PoE from it: its alert goes under the one above, which lists it.
     *
     * @param  array<string, ActiveAlert>  $alerts
     * @param  array<int, Carbon>  $last  each alerting device's latest restart
     * @param  array<int, Device>  $targets
     * @return array<string, ActiveAlert>
     */
    private function groupRestarts(array $alerts, array $last, array $targets, Upstreams $up): array
    {
        if (count($alerts) < 2) {
            return $alerts;
        }
        $behind = [];
        foreach ($last as $id => $at) {
            $together = [];
            foreach ($up->ancestors($id) as $a) {
                if (isset($last[$a]) && abs($last[$a]->diffInMinutes($at)) <= self::TOGETHER_MIN) {
                    $together[$a] = true;
                }
            }
            $root = $together === [] ? null : $up->highestIn($id, $together);
            if ($root === null) {
                continue;
            }
            $key = "device:{$id}:restarts";
            $alerts[$key] = $alerts[$key]->with([
                'message' => $alerts[$key]->message.' It restarted with '.self::label($targets[$root]).'.',
                'evidence' => $alerts[$key]->evidence + ['upstream' => ['device_id' => $root, 'name' => $targets[$root]->name]],
                'rootKey' => "device:{$root}:restarts",
            ]);
            $behind[$root][] = self::label($targets[$id]);
        }
        foreach ($behind as $root => $names) {
            $key = "device:{$root}:restarts";
            sort($names);
            $alerts[$key] = $alerts[$key]->with([
                'message' => $alerts[$key]->message.' Restarted with it: '.implode(', ', $names).'.',
                'evidence' => $alerts[$key]->evidence + ['behind' => count($names)],
            ]);
        }

        return $alerts;
    }

    // ---- Uplink speed ---------------------------------------------------------------------

    /**
     * @param  array<int, Device>  $targets
     * @return array<string, ActiveAlert>
     */
    private function uplinkSpeeds(array $targets, Upstreams $up, CarbonInterface $now): array
    {
        $ups = [];
        foreach (array_keys($targets) as $id) {
            foreach ($up->of($id) as $u) {
                $ups[$id][$u] = true;
            }
        }
        if ($ups === []) {
            return [];
        }

        // The port each device hangs off its upstream by: its own end of the link, else the upstream's.
        $uplinks = [];
        $ids = array_keys($ups);
        $links = Link::query()
            ->where(fn (Builder $q) => $q->whereIntegerInRaw('a_device_id', $ids)->orWhereIntegerInRaw('b_device_id', $ids))
            ->get(['a_device_id', 'a_interface_id', 'b_device_id', 'b_interface_id']);
        foreach ($links as $l) {
            foreach ([['a', 'b'], ['b', 'a']] as [$me, $them]) {
                $id = (int) $l->{"{$me}_device_id"};
                $other = (int) $l->{"{$them}_device_id"};
                if (! isset($ups[$id][$other])) {
                    continue;
                }
                $if = $l->{"{$me}_interface_id"} ?? $l->{"{$them}_interface_id"};
                if ($if !== null) {
                    $uplinks[(int) $if] = ['device_id' => $id, 'upstream_id' => $other];
                }
            }
        }
        if ($uplinks === []) {
            return [];
        }

        $ports = NetworkInterface::query()
            ->whereIntegerInRaw('id', array_keys($uplinks))
            ->where('speed_mbps', '>', 0)
            ->where(fn (Builder $q) => $q->whereNull('oper_status')->orWhere('oper_status', '!=', 'down'))
            ->get(['id', 'device_id', 'name', 'speed_mbps'])->keyBy('id');
        $best = SpeedHistory::fastestSince($ports->keys()->all(), $now->copy()->subDays(self::SPEED_HISTORY_DAYS));
        $upstreamIds = array_unique(array_column($uplinks, 'upstream_id'));
        $upstreams = Device::query()->whereIntegerInRaw('id', $upstreamIds)->get(['id', 'name', 'mgmt_ip'])->keyBy('id');

        $out = [];
        foreach ($best as $ifId => $row) {
            $port = $ports[$ifId];
            $is = (int) $port->speed_mbps;
            if ($is >= $row['best']) {
                continue;
            }
            ['device_id' => $id, 'upstream_id' => $upId] = $uplinks[$ifId];
            $device = $targets[$id];
            $upstream = $upstreams[$upId] ?? null;
            $own = (int) $port->device_id === $id;
            $where = $own
                ? 'Uplink '.$port->name.' of '.self::label($device)
                : 'The uplink to '.self::label($device).' ('.$port->name.' on '.($upstream ? self::label($upstream) : "device {$upId}").')';
            $out["device:{$id}:uplink:{$ifId}"] = new ActiveAlert(
                $where.' is at '.self::mbps($is).', it was '.self::mbps($row['best']).' in the last '.self::SPEED_HISTORY_DAYS.' days.',
                [
                    'device_id' => $id,
                    'port' => $port->name,
                    'interface_id' => (int) $ifId,
                    'port_device_id' => (int) $port->device_id,
                    'speed_mbps' => $is,
                    'usual_speed_mbps' => $row['best'],
                    'changed_at' => $row['last_change'],
                    'history_days' => self::SPEED_HISTORY_DAYS,
                    'upstream' => ['device_id' => $upId, 'name' => $upstream?->name],
                ],
                'port_speed',
            );
        }

        return $out;
    }

    // ---- Segment slow ---------------------------------------------------------------------

    /**
     * @param  array<int, Device>  $targets
     * @param  array<string, float>  $p
     * @return array<string, ActiveAlert>
     */
    private function segments(array $targets, Upstreams $up, array $p, CarbonInterface $now): array
    {
        $sites = SiteGroups::build($up);
        $members = array_filter($sites->members(), fn (array $ids) => count($ids) > self::MIN_REFERENCE);
        $ids = array_merge([], ...array_values($members));
        if ($ids === []) {
            $this->rememberSlow([], $now);

            return [];
        }

        $from = $now->copy()->subMinutes(self::WINDOW_MIN);
        $windows = collect(DB::select(<<<'SQL'
            SELECT device_id, percentile_cont(0.1) WITHIN GROUP (ORDER BY rtt_ms) AS p10, count(*) AS n
            FROM ping_samples
            WHERE device_id = ANY (?::bigint[]) AND ts >= ? AND ts < ? AND rtt_ms IS NOT NULL AND loss_pct < 100
            GROUP BY device_id
        SQL, ['{'.implode(',', $ids).'}', self::ts($from), self::ts($now)]))->keyBy('device_id');
        $baselines = DB::table('device_baselines')->whereIntegerInRaw('device_id', $ids)
            ->get(['device_id', 'rtt_p10', 'rtt_p50', 'rtt_p90'])->keyBy('device_id');
        $devices = Device::query()->whereIntegerInRaw('id', $ids)->get(['id', 'name', 'mgmt_ip', 'device_type'])->keyBy('id');

        // Each device's rise: its fastest pings now minus its usual fastest.
        $reading = [];
        foreach ($ids as $id) {
            $w = $windows[$id] ?? null;
            $b = $baselines[$id] ?? null;
            if ($w === null || $b === null || (int) $w->n < self::MIN_SAMPLES || $b->rtt_p10 === null) {
                continue;
            }
            $reading[$id] = [
                'p10' => (float) $w->p10,
                'rise' => (float) $w->p10 - (float) $b->rtt_p10,
                'usual_p10' => (float) $b->rtt_p10,
                'usual_p50' => (float) $b->rtt_p50,
                'usual_p90' => (float) $b->rtt_p90,
            ];
        }

        // Who is behind whom, within a site.
        $children = [];
        foreach ($ids as $id) {
            foreach ($up->of($id) as $u) {
                if ($sites->of($u) === $sites->of($id)) {
                    $children[$u][] = $id;
                }
            }
        }
        $memo = [];
        $behind = function (int $id) use (&$behind, &$memo, $children): array {
            if (isset($memo[$id])) {
                return $memo[$id];
            }
            $memo[$id] = []; // cycle guard
            $out = [];
            foreach ($children[$id] ?? [] as $c) {
                $out[$c] = true;
                $out += $behind($c);
            }

            return $memo[$id] = $out;
        };
        $isRouter = fn (int $id) => ($devices[$id]->device_type ?? null) === DeviceType::Router;

        // Slow: risen more than the rest of the site by the margin.
        $slow = [];
        foreach ($ids as $id) {
            if (! isset($reading[$id]) || $isRouter($id)) {
                continue;
            }
            $site = $sites->of($id);
            // Its branch: everything behind its highest non-router ancestor at the site (or behind itself).
            $top = $id;
            foreach ($up->ancestors($id) as $a) {
                if ($sites->of($a) !== $site || $isRouter($a)) {
                    break;
                }
                $top = $a;
            }
            $branch = [$top => true] + $behind($top);
            $ref = [];
            foreach ($members[$site] as $m) {
                if (! isset($branch[$m]) && isset($reading[$m])) {
                    $ref[] = $reading[$m]['rise'];
                }
            }
            if (count($ref) < self::MIN_REFERENCE) {
                continue;
            }
            $refRise = self::median($ref);
            $excess = $reading[$id]['rise'] - $refRise;
            $threshold = max($p['segment_margin_ms'], $p['segment_margin_pct'] / 100 * $reading[$id]['usual_p50']);
            if ($excess > $threshold) {
                $slow[$id] = ['excess' => $excess, 'ref_rise' => $refRise, 'ref_n' => count($ref), 'threshold' => $threshold];
            }
        }

        // Confirm: half the devices behind it slow too, or a sibling end device slow too.
        $segments = []; // segment device id => slow member ids
        $confirmed = [];
        foreach (array_keys($slow) as $id) {
            $judged = array_keys(array_filter($behind($id), fn ($_, int $c) => isset($reading[$c]), ARRAY_FILTER_USE_BOTH));
            if ($judged !== []) {
                $slowBehind = array_values(array_filter($judged, fn (int $c) => isset($slow[$c])));
                if (count($slowBehind) * 2 >= count($judged)) {
                    $segments[$id] = array_merge($segments[$id] ?? [], [$id], $slowBehind);
                    $segments[$id] = array_values(array_unique($segments[$id]));
                    $confirmed[$id] = true;
                    foreach ($slowBehind as $c) {
                        $confirmed[$c] = true;
                    }
                }

                continue;
            }
            foreach ($up->of($id) as $parent) {
                if ($sites->of($parent) !== $sites->of($id)) {
                    continue;
                }
                $ends = array_values(array_filter($children[$parent] ?? [], fn (int $c) => isset($reading[$c])
                    && array_filter($behind($c), fn ($_, int $g) => isset($reading[$g]), ARRAY_FILTER_USE_BOTH) === []));
                $slowEnds = array_values(array_filter($ends, fn (int $c) => isset($slow[$c])));
                // Two at least, and a quarter of them: 2 slow of 23 servers in a row is noise.
                if (count($slowEnds) >= 2 && count($slowEnds) * 4 >= count($ends)) {
                    $segments[$parent] = array_values(array_unique(array_merge($segments[$parent] ?? [], $slowEnds)));
                    foreach ($slowEnds as $c) {
                        $confirmed[$c] = true;
                    }
                    break;
                }
            }
        }

        // A site whose WAN is full slows everything behind it: not a segment fault.
        $busy = $this->busySites($segments, $sites, $members, $devices, $from, $now);

        $notes = [];
        foreach ($slow as $id => $s) {
            $segment = null;
            foreach ($segments as $segId => $list) {
                if (in_array($id, $list, true)) {
                    $segment = $segId;
                    break;
                }
            }
            $wanBusy = $segment !== null && isset($busy[$sites->of($segment)]);
            if (isset($confirmed[$id]) && ! $wanBusy) {
                continue;
            }
            $notes[] = [
                'device_id' => $id,
                'name' => $devices[$id]->name,
                'mgmt_ip' => $devices[$id]->mgmt_ip,
                'site' => $sites->label((string) $sites->of($id)),
                'excess_ms' => round($s['excess'], 1),
                'p10_ms' => round($reading[$id]['p10'], 1),
                'usual_p10_ms' => round($reading[$id]['usual_p10'], 1),
                'reason' => $wanBusy ? 'wan_busy' : 'alone',
            ];
        }
        usort($notes, fn (array $a, array $b) => $b['excess_ms'] <=> $a['excess_ms']);
        $this->rememberSlow($notes, $now);

        $alerts = [];
        foreach ($segments as $segId => $list) {
            $site = (string) $sites->of($segId);
            if (isset($busy[$site]) || array_filter($list, fn (int $m) => isset($targets[$m])) === []) {
                continue;
            }
            $alerts["device:{$segId}:segment"] = $this->segmentAlert($segId, $list, $slow, $reading, $behind($segId), $devices, $sites);
        }

        // A segment inside a bigger slow segment is part of it.
        if (count($alerts) > 1) {
            $segIds = array_fill_keys(array_keys($segments), true);
            foreach (array_keys($alerts) as $key) {
                $id = (int) explode(':', $key)[1];
                $root = $up->highestIn($id, $segIds);
                if ($root !== null && isset($alerts["device:{$root}:segment"])) {
                    $alerts[$key] = $alerts[$key]->with(['rootKey' => "device:{$root}:segment"]);
                }
            }
        }

        return $alerts;
    }

    /**
     * @param  list<int>  $list  the slow devices in the segment
     * @param  array<int, array{excess: float, ref_rise: float, ref_n: int, threshold: float}>  $slow
     * @param  array<int, array{p10: float, rise: float, usual_p10: float, usual_p50: float, usual_p90: float}>  $reading
     * @param  array<int, true>  $behind  every device behind the segment device
     * @param  Collection<int, Device>  $devices
     */
    private function segmentAlert(int $segId, array $list, array $slow, array $reading, array $behind, Collection $devices, SiteGroups $sites): ActiveAlert
    {
        $site = (string) $sites->of($segId);
        $device = $devices[$segId];
        $judged = array_filter(array_keys($behind), fn (int $c) => isset($reading[$c]));
        $selfSlow = isset($slow[$segId]);
        $others = array_values(array_filter($list, fn (int $m) => $m !== $segId));
        usort($others, fn (int $a, int $b) => $slow[$b]['excess'] <=> $slow[$a]['excess']);
        $excesses = array_map(fn (int $m) => $slow[$m]['excess'], $list);
        $typical = self::median($excesses);

        $names = array_map(fn (int $m) => ($devices[$m]->name ?: "device {$m}").' +'.self::ms($slow[$m]['excess']), array_slice($others, 0, 8));
        $more = count($others) > 8 ? ' and '.(count($others) - 8).' more' : '';
        $text = $selfSlow
            ? self::label($device).' and '.count($others).' of '.count($judged).' devices behind it'
            : 'Devices behind '.self::label($device).' ('.count($others).' of '.count($judged).')';
        $text .= ' are slower than the rest of site '.$sites->label($site).', by '.self::ms($typical).' on the fastest pings.';
        if ($names !== []) {
            $text .= ' Slow: '.implode(', ', $names).$more.'.';
        }

        $evidence = [
            'device_id' => $segId,
            'site' => ['key' => $site, 'label' => $sites->label($site), 'source' => $sites->sourceOf($segId)],
            'excess_ms' => round($typical, 1),
            'slow_count' => count($others),
            'checked_count' => count($judged),
            'slow' => array_map(fn (int $m) => [
                'device_id' => $m,
                'name' => $devices[$m]->name,
                'excess_ms' => round($slow[$m]['excess'], 1),
            ], array_slice($others, 0, 20)),
        ];
        // The segment device's own latency, for the alert's graph.
        $r = $reading[$segId] ?? null;
        if ($r !== null) {
            $ref = $slow[$segId] ?? null;
            $evidence['latency'] = [
                'p10_ms' => round($r['p10'], 2),
                'usual_p10_ms' => round($r['usual_p10'], 2),
                'usual_p50_ms' => round($r['usual_p50'], 2),
                'usual_p90_ms' => round($r['usual_p90'], 2),
            ];
            if ($ref !== null) {
                $evidence['latency']['limit_ms'] = round($r['usual_p10'] + $ref['ref_rise'] + $ref['threshold'], 2);
                $evidence['reference'] = ['devices' => $ref['ref_n'], 'rise_ms' => round($ref['ref_rise'], 1)];
            }
        }

        return new ActiveAlert($text, $evidence, 'segment');
    }

    /**
     * Sites with a segment whose router's WAN port is near its speed or its usual peak.
     *
     * @param  array<int, list<int>>  $segments
     * @param  array<string, list<int>>  $members
     * @param  Collection<int, Device>  $devices
     * @return array<string, true>
     */
    private function busySites(array $segments, SiteGroups $sites, array $members, Collection $devices, CarbonInterface $from, CarbonInterface $to): array
    {
        $routers = [];
        foreach (array_keys($segments) as $segId) {
            $site = (string) $sites->of($segId);
            foreach ($members[$site] ?? [] as $m) {
                if (($devices[$m]->device_type ?? null) === DeviceType::Router) {
                    $routers[$m] = $site;
                }
            }
        }
        if ($routers === []) {
            return [];
        }
        $wanPorts = [];
        $ports = NetworkInterface::query()
            ->whereIntegerInRaw('device_id', array_keys($routers))
            ->whereRaw('description ~* ?', [ConnectionHealth::wanPattern()])
            ->get(['id', 'device_id', 'name', 'speed_mbps', 'oper_status']);
        foreach ($ports as $if) {
            $wanPorts[(int) $if->device_id][] = [
                'id' => (int) $if->id,
                'device_id' => (int) $if->device_id,
                'name' => (string) $if->name,
                'speed_mbps' => $if->speed_mbps !== null && (int) $if->speed_mbps > 0 ? (int) $if->speed_mbps : null,
                'oper_status' => $if->oper_status,
                'own' => true,
            ];
        }
        $busy = [];
        foreach (app(ConnectionHealth::class)->traffic($wanPorts, $from, $to) as $routerId => $t) {
            if ($t['saturated']) {
                $busy[$routers[$routerId]] = true;
            }
        }

        return $busy;
    }

    /** @param  list<array<string, mixed>>  $notes */
    private function rememberSlow(array $notes, CarbonInterface $now): void
    {
        Cache::put(self::SLOW_CACHE_KEY, ['at' => $now->toIso8601String(), 'devices' => $notes], now()->addMinutes(self::SLOW_CACHE_MINUTES));
    }

    // ---- Formatting -----------------------------------------------------------------------

    /** @param  list<float>  $values */
    private static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }

        return $n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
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

    private static function mbps(int $v): string
    {
        return $v >= 1000 && $v % 1000 === 0 ? ($v / 1000).' Gbps' : "{$v} Mbps";
    }

    private static function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 3600 => max(1, intdiv($seconds, 60)).' min',
            $seconds < 172800 => intdiv($seconds, 3600).' h '.intdiv($seconds % 3600, 60).' min',
            default => intdiv($seconds, 86400).' days',
        };
    }

    private static function ts(CarbonInterface $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }
}
