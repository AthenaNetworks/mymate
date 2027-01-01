<?php

namespace App\Actions\Maps;

use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use App\Support\DeviceEventRange;
use App\Support\DeviceReboots;
use App\Support\DeviceScope;
use App\Support\Intervals;
use App\Support\MapTree;
use App\Support\OutageKinds;
use Carbon\CarbonImmutable;

/**
 * The availability report for a map (GET /api/maps/{map}/availability): every device on the map
 * (and, when asked, on the maps under it) over one range ending now, with its uptime and a strip
 * of fixed-size buckets saying how much of each slot it spent down.
 *
 * What counts:
 *  - Down is the device's outages, overlapping ones counted once. An open outage runs to now.
 *  - Parent down is the part of an outage when a device up its parent chain (parent_device_id,
 *    as set today) was also down. Outages don't record a cause for this, so it's worked out from
 *    the ancestors' own outages. It still counts as downtime; the strip draws it apart.
 *  - Maintenance windows (enabled ones covering the device, by their scope) are left out of the
 *    time measured, so downtime inside one doesn't count against the device.
 *  - Time is measured from the latest of the range's start, when the device was added, and the
 *    outage retention cutoff (outages that ended before it may have been pruned), as `measured_from`.
 *  - A device that isn't monitored has no uptime (null) and no strip: the page greys it out.
 *  - A paused device (DisplaysAsPaused, with a `paused_at`) is measured up to when it was paused:
 *    an outage still open then stops counting there, it isn't down now, and the time after is
 *    left out (the page hatches it). Paused before the range, or paused before `paused_at` was
 *    recorded, it's treated as not monitored.
 *
 * Reboots come from uptime polling (DeviceReboots, as on the Events tab), so a device that's only
 * pinged has none. Each carries a hint: `maintenance` (inside a maintenance window: planned),
 * `outage` (during an outage or just after it ended: likely power) or `silent` (no outage near it:
 * back within the ping interval). When the poller didn't catch the latest reboot, the boot worked
 * out from the last uptime reading is added as `estimated` (its time is approximate).
 *
 * The map's own figure comes two ways: the average of the monitored devices' uptime, and the share
 * of the time when every monitored device was up (much harsher).
 *
 * Devices are read through the Device visibility scope, so a restricted operator sees only theirs.
 * Ancestors are read fleet-wide (as alert suppression does): they decide the parent-down split
 * but nothing about them is returned.
 */
class GetMapAvailability
{
    /**
     * Buckets in a strip, per range: fixed, so a device that drops a thousand times costs the same.
     * 6h gets 5-minute buckets rather than 144: finer than most devices are polled, so an outage
     * would show as speckle.
     */
    public const BUCKETS = ['6h' => 72, '12h' => 144, '24h' => 144, '7d' => 168, '30d' => 180, '90d' => 180];

    /** The most outages listed per device (newest kept) for tooltips and the phone sheet. */
    public const OUTAGE_LIST_CAP = 50;

    /** The most reboots listed per device (newest kept). */
    public const REBOOT_CAP = 50;

    /** The device columns measure() reads. */
    public const COLUMNS = ['id', 'name', 'alias', 'device_type', 'mgmt_ip', 'status', 'monitored', 'paused_at', 'created_at', 'parent_device_id', 'uptime_seconds', 'uptime_at', 'os_version'];

    /**
     * @param  array<string, mixed>|null  $scope  an optional device filter (the alert scope shape,
     *                                            DeviceScope): only the devices it covers are reported
     * @return array<string, mixed>
     */
    public function __invoke(Map $map, string $range, bool $withSubmaps, ?CarbonImmutable $now = null, ?array $scope = null): array
    {
        $w = self::window($range, $now);

        $mapIds = MapTree::withDescendants($map->id, $withSubmaps);
        $branchOf = MapTree::branches($map->id, $mapIds);
        $mapNames = Map::query()->whereIn('id', $mapIds)->pluck('name', 'id');

        $positions = DeviceMapPosition::query()->whereIn('map_id', $mapIds)->get(['device_id', 'map_id']);
        $deviceIds = $positions->pluck('device_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($scope !== null) {
            $deviceIds = DeviceScope::filter($deviceIds, $scope);
        }
        $devices = Device::query()->whereIn('id', $deviceIds)->get(self::COLUMNS);

        // Each device's map: the root when it's placed there, else the first of its sub-maps by name.
        $mapOf = [];
        foreach ($positions as $p) {
            $id = (int) $p->device_id;
            $mid = (int) $p->map_id;
            $cur = $mapOf[$id] ?? null;
            if ($cur === null || ($cur !== $map->id && ($mid === $map->id || strcasecmp((string) $mapNames[$mid], (string) $mapNames[$cur]) < 0))) {
                $mapOf[$id] = $mid;
            }
        }

        $measured = $this->measure($devices, $w, true);
        $rows = [];
        foreach ($measured['rows'] as $row) {
            $row['map_id'] = $mapOf[$row['id']] ?? $map->id;
            $row['branch_map_id'] = $branchOf[$row['map_id']] ?? $map->id;
            $rows[] = $row;
        }

        return [
            'map' => ['id' => $map->id, 'name' => $map->name],
            'submaps' => $withSubmaps,
            ...self::heading($w),
            'maps' => collect($mapIds)->map(fn (int $id) => ['id' => $id, 'name' => $mapNames[$id] ?? null])->values()->all(),
            'summary' => self::summary($rows, $measured['all_down'], $w),
            'devices' => $rows,
        ];
    }

    /**
     * The same report for any set of devices (a site's, a device and what's below it): no maps in it.
     *
     * @param  list<int>  $deviceIds
     * @return array<string, mixed>
     */
    public function forDevices(array $deviceIds, string $range, ?CarbonImmutable $now = null): array
    {
        $w = self::window($range, $now);
        $devices = collect();
        foreach (array_chunk($deviceIds, 1000) as $chunk) {
            $devices = $devices->concat(Device::query()->whereIntegerInRaw('id', $chunk)->get(self::COLUMNS));
        }
        $measured = $this->measure($devices, $w, true);

        return [
            'map' => null,
            'submaps' => false,
            ...self::heading($w),
            'maps' => [],
            'summary' => self::summary($measured['rows'], $measured['all_down'], $w),
            'devices' => $measured['rows'],
        ];
    }

    /**
     * The window as a response says it.
     *
     * @param  array{range: string, from: int, to: int, kept_from: ?int, retention_days: int, buckets: int}  $w
     * @return array<string, mixed>
     */
    public static function heading(array $w): array
    {
        return [
            'range' => $w['range'],
            'from' => self::iso($w['from']),
            'to' => self::iso($w['to']),
            'kept_from' => $w['kept_from'] !== null && $w['kept_from'] > $w['from'] ? self::iso($w['kept_from']) : null,
            'retention_days' => $w['retention_days'],
            'bucket_count' => $w['buckets'],
        ];
    }

    /**
     * The range's window: its key (an unknown one falls back to the default), start and end, the
     * outage retention cutoff and the floor measuring starts from, and the strip's bucket count.
     *
     * @return array{range: string, from: int, to: int, kept_from: ?int, floor: int, retention_days: int, buckets: int}
     */
    public static function window(string $range, ?CarbonImmutable $now = null): array
    {
        $range = array_key_exists($range, DeviceEventRange::RANGES) ? $range : DeviceEventRange::DEFAULT;
        [$fromAt, $toAt] = DeviceEventRange::window($range, $now);
        $from = $fromAt->getTimestamp();
        $to = $toAt->getTimestamp();

        // Outages that ended before the retention cutoff may be gone, so that stretch isn't measured.
        // The setting comes with outage retention; until then it reads as 0 (keep forever).
        $retentionDays = max(0, (int) config('mymate.outages.retention_days', 0));
        $keptFrom = $retentionDays > 0 ? $toAt->subDays($retentionDays)->getTimestamp() : null;

        return [
            'range' => $range,
            'from' => $from,
            'to' => $to,
            'kept_from' => $keptFrom,
            'floor' => $keptFrom !== null ? max($from, $keptFrom) : $from,
            'retention_days' => $retentionDays,
            'buckets' => self::BUCKETS[$range],
        ];
    }

    /**
     * Measure these devices over the window: one row each (without map_id / branch_map_id, which
     * depend on the map asked for), plus each monitored device's downtime as spans for callers that
     * draw their own picture (the Availability page's lanes): `own` (down by itself) and `parent`
     * (down while something up its parent chain was too), both with maintenance taken out.
     *
     * Without $detail the rows skip the strip, the outage and reboot lists (and the reboot query),
     * which a fleet-wide overview doesn't need.
     *
     * @param  \Illuminate\Support\Collection<int, Device>  $devices  read with COLUMNS
     * @param  array{range: string, from: int, to: int, kept_from: ?int, floor: int, retention_days: int, buckets: int}  $w
     * @return array{rows: list<array<string, mixed>>, spans: array<int, array{own: list<array{0: int, 1: int}>, parent: list<array{0: int, 1: int}>}>, all_down: list<array{0: int, 1: int}>}
     */
    public function measure($devices, array $w, bool $detail): array
    {
        $from = $w['from'];
        $to = $w['to'];
        $fromAt = CarbonImmutable::createFromTimestamp($from, 'UTC');
        $toAt = CarbonImmutable::createFromTimestamp($to, 'UTC');

        $ancestors = OutageKinds::ancestors($devices->pluck('parent_device_id', 'id')->all());
        $outageIds = array_values(array_unique([...$devices->pluck('id')->all(), ...array_merge([], ...array_values($ancestors))]));
        [$spans, $lists] = $this->outages($outageIds, $fromAt, $toAt);
        $maintenance = OutageKinds::maintenance($devices->pluck('id')->all(), $from, $to);
        $pausedAt = [];
        foreach ($devices as $d) {
            if ($d->displaysAsPaused() && $d->paused_at !== null) {
                $pausedAt[(int) $d->id] = CarbonImmutable::instance($d->paused_at)->getTimestamp();
            }
        }
        $reboots = $detail ? DeviceReboots::recorded($devices->filter(fn (Device $d) => $d->monitored || isset($pausedAt[(int) $d->id]))->pluck('id')->all(), $from, $to) : [];

        $rows = [];
        $downSpans = [];
        $allDown = [];
        foreach ($devices as $d) {
            $id = (int) $d->id;
            $added = $d->created_at !== null ? CarbonImmutable::instance($d->created_at)->getTimestamp() : $from;
            $measuredFrom = min($to, max($w['floor'], $added));
            $paused = $d->displaysAsPaused();
            // Up to when it was paused (all of the range for a device still monitored).
            $end = isset($pausedAt[$id]) ? max($measuredFrom, min($to, $pausedAt[$id])) : $to;
            $tracked = $d->monitored || (isset($pausedAt[$id]) && $end > $measuredFrom);
            $window = [[$measuredFrom, $end]];
            $maint = Intervals::clip($maintenance[$id] ?? [], $from, $to);

            $mine = Intervals::clip(Intervals::union($spans[$id] ?? []), $from, $end);
            $up = [];
            foreach ($ancestors[$id] ?? [] as $a) {
                array_push($up, ...($spans[$a] ?? []));
            }
            $upstream = Intervals::union($up);
            $parent = Intervals::intersect($mine, $upstream);
            $own = Intervals::subtract($mine, $upstream);

            $row = [
                'id' => $id,
                'name' => $d->name,
                'alias' => $d->alias,
                'device_type' => $d->device_type?->value ?? $d->device_type,
                'mgmt_ip' => $d->mgmt_ip,
                'status' => $d->status?->value ?? $d->status,
                'monitored' => (bool) $d->monitored,
                'paused' => $paused,
                'paused_at' => $d->paused_at !== null ? self::iso(CarbonImmutable::instance($d->paused_at)->getTimestamp()) : null,
                'map_id' => null,
                'branch_map_id' => null,
                'measured_from' => self::iso($measuredFrom),
                'uptime_pct' => null,
                'down_s' => 0,
                'outage_count' => 0,
                'parent_count' => 0,
                'down_now' => false,
                'reboot_count' => 0,
                'buckets' => [],
                'outages' => [],
                'reboots' => [],
            ];

            if ($tracked) {
                $measured = Intervals::subtract($window, $maint);
                $down = Intervals::intersect($mine, $measured);
                $measuredS = Intervals::length($measured);
                $downS = Intervals::length($down);
                $list = $lists[$id] ?? [];
                if ($end < $to) {
                    $list = $this->untilPaused($list, $end);
                }
                foreach ($list as &$o) {
                    $o['parent'] = $this->mostlyInside($upstream, max($o['start_ts'], $from), $o['end_ts']);
                }
                unset($o);

                $row['uptime_pct'] = $measuredS > 0 ? round(100 * ($measuredS - $downS) / $measuredS, 2) : null;
                $row['down_s'] = $downS;
                $row['outage_count'] = count($list);
                $row['parent_count'] = count(array_filter($list, fn (array $o) => $o['parent']));
                $row['down_now'] = ! $paused && $list !== [] && end($list)['open'];
                $ownOut = Intervals::subtract($own, $maint);
                $parentOut = Intervals::subtract($parent, $maint);
                $downSpans[$id] = ['own' => $ownOut, 'parent' => $parentOut];
                array_push($allDown, ...$down);

                if ($detail) {
                    $row['buckets'] = $this->buckets($from, $to, $w['buckets'], $ownOut, $parentOut, $maint);
                    $row['outages'] = array_map(
                        fn (array $o) => array_diff_key($o, ['start_ts' => true, 'end_ts' => true]),
                        array_slice($list, -self::OUTAGE_LIST_CAP),
                    );

                    $boots = $reboots[$id] ?? [];
                    $estimate = DeviceReboots::lastBoot($d, $boots, $from, $to);
                    if ($estimate !== null) {
                        $boots[] = $estimate;
                    }
                    $outageSpans = array_map(fn (array $o) => [$o['start_ts'], $o['end_ts']], $list);
                    $row['reboots'] = array_map(fn (array $b) => [
                        'at' => self::iso($b['ts']),
                        'previous_uptime_s' => $b['previous_uptime_s'],
                        'estimated' => $b['estimated'],
                        'os_version' => $b['estimated'] ? $d->os_version : null,
                        'hint' => DeviceReboots::hint($b['ts'], $maint, $outageSpans),
                    ], array_slice($boots, -self::REBOOT_CAP));
                    $row['reboot_count'] = count($boots);
                }
            }

            $rows[] = $row;
        }

        return ['rows' => $rows, 'spans' => $downSpans, 'all_down' => $allDown];
    }

    /**
     * The figures over a set of measured rows: counts, the average uptime of the monitored devices,
     * and the share of the time when every one of them was up (from their downtime spans).
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{0: int, 1: int}>  $allDown
     * @param  array{floor: int, to: int}  $w
     * @return array<string, int|float|null>
     */
    public static function summary(array $rows, array $allDown, array $w): array
    {
        // Measured devices: monitored ones, and paused ones over the part of the range before the pause.
        $monitored = array_values(array_filter($rows, fn (array $r) => $r['uptime_pct'] !== null));
        $span = max(0, $w['to'] - $w['floor']);
        $everyoneDown = Intervals::clip(Intervals::union($allDown), $w['floor'], $w['to']);

        return [
            'devices' => count($rows),
            'monitored' => count(array_filter($rows, fn (array $r) => $r['monitored'])),
            'with_downtime' => count(array_filter($rows, fn (array $r) => $r['down_s'] > 0)),
            'outages' => array_sum(array_column($rows, 'outage_count')),
            'parent_outages' => array_sum(array_column($rows, 'parent_count')),
            'reboots' => array_sum(array_column($rows, 'reboot_count')),
            'down_now' => count(array_filter($rows, fn (array $r) => $r['down_now'])),
            'paused' => count(array_filter($rows, fn (array $r) => $r['paused'] ?? false)),
            'avg_uptime_pct' => $monitored !== [] ? round(array_sum(array_column($monitored, 'uptime_pct')) / count($monitored), 2) : null,
            'all_up_pct' => $monitored !== [] && $span > 0 ? round(100 * ($span - Intervals::length($everyoneDown)) / $span, 2) : null,
        ];
    }

    /**
     * A paused device's outages cut at the pause: one that started after it is dropped, and one
     * still running then (open, or ended later) stops counting there and says `until_paused`.
     *
     * @param  list<array<string, mixed>>  $list
     * @return list<array<string, mixed>>
     */
    private function untilPaused(array $list, int $pausedAt): array
    {
        $out = [];
        foreach ($list as $o) {
            if ($o['start_ts'] >= $pausedAt) {
                continue;
            }
            if ($o['end_ts'] > $pausedAt || $o['open']) {
                $o['end_ts'] = $pausedAt;
                $o['duration_s'] = max(0, $pausedAt - $o['start_ts']);
                $o['until_paused'] = true;
            }
            $out[] = $o;
        }

        return $out;
    }

    /**
     * Outages in the window for these devices: spans clipped to it (for the maths), and the list
     * of outages, oldest first (for the page).
     *
     * @param  list<int>  $deviceIds
     * @return array{0: array<int, list<array{0: int, 1: int}>>, 1: array<int, list<array<string, mixed>>>}
     */
    private function outages(array $deviceIds, CarbonImmutable $fromAt, CarbonImmutable $toAt): array
    {
        $from = $fromAt->getTimestamp();
        $to = $toAt->getTimestamp();
        $spans = [];
        $lists = [];
        foreach (array_chunk($deviceIds, 1000) as $chunk) {
            $rows = Outage::query()->toBase()
                ->whereIn('device_id', $chunk)
                ->where('started_at', '<=', $toAt)
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>=', $fromAt))
                ->orderBy('started_at')
                ->get(['id', 'device_id', 'started_at', 'ended_at', 'cause']);
            foreach ($rows as $o) {
                $id = (int) $o->device_id;
                $start = CarbonImmutable::parse($o->started_at, 'UTC')->getTimestamp();
                $end = $o->ended_at !== null ? CarbonImmutable::parse($o->ended_at, 'UTC')->getTimestamp() : null;
                $spans[$id][] = [max($start, $from), min($end ?? $to, $to)];
                $lists[$id][] = [
                    'id' => (int) $o->id,
                    'started_at' => self::iso($start),
                    'ended_at' => $end !== null ? self::iso($end) : null,
                    'open' => $end === null,
                    'duration_s' => max(0, ($end ?? $to) - $start),
                    'cause' => $o->cause,
                    'start_ts' => $start,
                    'end_ts' => min($end ?? $to, $to),
                ];
            }
        }

        return [$spans, $lists];
    }

    /**
     * The strip: for each bucket with anything but plain up time, [index, share down, share
     * parent down, share in maintenance], each 0-1. Buckets that were all up are left out.
     *
     * @param  list<array{0: int, 1: int}>  $own
     * @param  list<array{0: int, 1: int}>  $parent
     * @param  list<array{0: int, 1: int}>  $maint
     * @return list<array{0: int, 1: float, 2: float, 3: float}>
     */
    private function buckets(int $from, int $to, int $count, array $own, array $parent, array $maint): array
    {
        if ($own === [] && $parent === [] && $maint === []) {
            return [];
        }
        $size = ($to - $from) / $count;
        $share = function (array $spans, int $i) use ($from, $size): float {
            $start = (int) floor($from + $i * $size);
            $end = (int) floor($from + ($i + 1) * $size);

            return $end > $start ? Intervals::length(Intervals::clip($spans, $start, $end)) / ($end - $start) : 0.0;
        };

        $touched = [];
        foreach ([$own, $parent, $maint] as $spans) {
            foreach ($spans as [$s, $e]) {
                $first = max(0, (int) floor(($s - $from) / $size));
                $last = min($count - 1, (int) floor(($e - 1 - $from) / $size));
                for ($i = $first; $i <= $last; $i++) {
                    $touched[$i] = true;
                }
            }
        }
        ksort($touched);

        $out = [];
        foreach (array_keys($touched) as $i) {
            $out[] = [$i, round($share($own, $i), 3), round($share($parent, $i), 3), round($share($maint, $i), 3)];
        }

        return $out;
    }

    /**
     * Whether at least half of [start, end) falls inside $spans: an outage counts as parent down
     * when its parent was down for most of it, so a child noticed a few seconds before its parent
     * (the sweep reaches them in turn) still counts.
     *
     * @param  list<array{0: int, 1: int}>  $spans
     */
    private function mostlyInside(array $spans, int $start, int $end): bool
    {
        if ($end <= $start || $spans === []) {
            return false;
        }

        return 2 * Intervals::length(Intervals::clip($spans, $start, $end)) >= $end - $start;
    }

    private static function iso(int $ts): string
    {
        return CarbonImmutable::createFromTimestamp($ts, 'UTC')->toIso8601ZuluString();
    }
}
