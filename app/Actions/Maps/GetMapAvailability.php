<?php

namespace App\Actions\Maps;

use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\MaintenanceWindow;
use App\Models\Outage;
use App\Support\DeviceEventRange;
use App\Support\DeviceScope;
use App\Support\Intervals;
use App\Support\MapTree;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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
 *
 * Reboots come from uptime polling (device_reboots, as on the Events tab), so a device that's only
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
    /** Buckets in a strip, per range: fixed, so a device that drops a thousand times costs the same. */
    public const BUCKETS = ['12h' => 144, '24h' => 144, '7d' => 168, '30d' => 180, '90d' => 180];

    /** The most outages listed per device (newest kept) for tooltips and the phone sheet. */
    public const OUTAGE_LIST_CAP = 50;

    /** The most reboots listed per device (newest kept). */
    public const REBOOT_CAP = 50;

    /** A reboot this soon after an outage ended still belongs to it (uptime is read every few minutes). */
    private const AFTER_OUTAGE_S = 600;

    /** A boot worked out from uptime within this of a recorded reboot is the same boot. */
    private const SAME_BOOT_S = 300;

    /** @return array<string, mixed> */
    public function __invoke(Map $map, string $range, bool $withSubmaps, ?CarbonImmutable $now = null): array
    {
        $range = array_key_exists($range, DeviceEventRange::RANGES) ? $range : DeviceEventRange::DEFAULT;
        [$fromAt, $toAt] = DeviceEventRange::window($range, $now);
        $from = $fromAt->getTimestamp();
        $to = $toAt->getTimestamp();

        // Outages that ended before the retention cutoff may be gone, so that stretch isn't measured.
        // The setting comes with outage retention; until then it reads as 0 (keep forever).
        $retentionDays = max(0, (int) config('mymate.outages.retention_days', 0));
        $keptFrom = $retentionDays > 0 ? $toAt->subDays($retentionDays)->getTimestamp() : null;
        $floor = $keptFrom !== null ? max($from, $keptFrom) : $from;

        $mapIds = MapTree::withDescendants($map->id, $withSubmaps);
        $branchOf = MapTree::branches($map->id, $mapIds);
        $mapNames = Map::query()->whereIn('id', $mapIds)->pluck('name', 'id');

        $positions = DeviceMapPosition::query()->whereIn('map_id', $mapIds)->get(['device_id', 'map_id']);
        $devices = Device::query()
            ->whereIn('id', $positions->pluck('device_id')->unique()->values())
            ->get(['id', 'name', 'alias', 'device_type', 'mgmt_ip', 'status', 'monitored', 'created_at', 'parent_device_id', 'uptime_seconds', 'uptime_at', 'os_version']);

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

        $ancestors = $this->ancestors($devices->pluck('parent_device_id', 'id')->all());
        $outageIds = array_values(array_unique([...$devices->pluck('id')->all(), ...array_merge([], ...array_values($ancestors))]));
        [$spans, $lists] = $this->outages($outageIds, $fromAt, $toAt);
        $maintenance = $this->maintenance($devices->pluck('id')->all(), $from, $to);
        $reboots = $this->reboots($devices->where('monitored', true)->pluck('id')->all(), $fromAt, $toAt);

        $buckets = self::BUCKETS[$range];
        $rows = [];
        $allDown = [];
        foreach ($devices as $d) {
            $id = (int) $d->id;
            $added = $d->created_at !== null ? CarbonImmutable::instance($d->created_at)->getTimestamp() : $from;
            $measuredFrom = min($to, max($floor, $added));
            $window = [[$measuredFrom, $to]];
            $maint = Intervals::clip($maintenance[$id] ?? [], $from, $to);

            $mine = Intervals::union($spans[$id] ?? []);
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
                'map_id' => $mapOf[$id] ?? $map->id,
                'branch_map_id' => $branchOf[$mapOf[$id] ?? $map->id] ?? $map->id,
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

            if ($d->monitored) {
                $measured = Intervals::subtract($window, $maint);
                $down = Intervals::intersect($mine, $measured);
                $measuredS = Intervals::length($measured);
                $downS = Intervals::length($down);
                $list = $lists[$id] ?? [];
                foreach ($list as &$o) {
                    $o['parent'] = $this->mostlyInside($upstream, max($o['start_ts'], $from), $o['end_ts']);
                }
                unset($o);

                $row['uptime_pct'] = $measuredS > 0 ? round(100 * ($measuredS - $downS) / $measuredS, 2) : null;
                $row['down_s'] = $downS;
                $row['outage_count'] = count($list);
                $row['parent_count'] = count(array_filter($list, fn (array $o) => $o['parent']));
                $row['down_now'] = $list !== [] && end($list)['open'];
                $row['buckets'] = $this->buckets($from, $to, $buckets, Intervals::subtract($own, $maint), Intervals::subtract($parent, $maint), $maint);
                $row['outages'] = array_map(
                    fn (array $o) => array_diff_key($o, ['start_ts' => true, 'end_ts' => true]),
                    array_slice($list, -self::OUTAGE_LIST_CAP),
                );
                array_push($allDown, ...$down);

                $boots = $reboots[$id] ?? [];
                $estimate = $this->lastBoot($d, $boots, $from, $to);
                if ($estimate !== null) {
                    $boots[] = $estimate;
                }
                $outageSpans = array_map(fn (array $o) => [$o['start_ts'], $o['end_ts']], $list);
                $row['reboots'] = array_map(fn (array $b) => [
                    'at' => self::iso($b['ts']),
                    'previous_uptime_s' => $b['previous_uptime_s'],
                    'estimated' => $b['estimated'],
                    'os_version' => $b['estimated'] ? $d->os_version : null,
                    'hint' => $this->hint($b['ts'], $maint, $outageSpans),
                ], array_slice($boots, -self::REBOOT_CAP));
                $row['reboot_count'] = count($boots);
            }

            $rows[] = $row;
        }

        $monitored = array_values(array_filter($rows, fn (array $r) => $r['monitored'] && $r['uptime_pct'] !== null));
        $span = max(0, $to - $floor);
        $everyoneDown = Intervals::clip(Intervals::union($allDown), $floor, $to);

        return [
            'map' => ['id' => $map->id, 'name' => $map->name],
            'range' => $range,
            'submaps' => $withSubmaps,
            'from' => self::iso($from),
            'to' => self::iso($to),
            'kept_from' => $keptFrom !== null && $keptFrom > $from ? self::iso($keptFrom) : null,
            'retention_days' => $retentionDays,
            'bucket_count' => $buckets,
            'maps' => collect($mapIds)->map(fn (int $id) => ['id' => $id, 'name' => $mapNames[$id] ?? null])->values()->all(),
            'summary' => [
                'devices' => count($rows),
                'monitored' => count(array_filter($rows, fn (array $r) => $r['monitored'])),
                'with_downtime' => count(array_filter($rows, fn (array $r) => $r['down_s'] > 0)),
                'outages' => array_sum(array_column($rows, 'outage_count')),
                'parent_outages' => array_sum(array_column($rows, 'parent_count')),
                'reboots' => array_sum(array_column($rows, 'reboot_count')),
                'down_now' => count(array_filter($rows, fn (array $r) => $r['down_now'])),
                'avg_uptime_pct' => $monitored !== [] ? round(array_sum(array_column($monitored, 'uptime_pct')) / count($monitored), 2) : null,
                'all_up_pct' => $monitored !== [] && $span > 0 ? round(100 * ($span - Intervals::length($everyoneDown)) / $span, 2) : null,
            ],
            'devices' => $rows,
        ];
    }

    /**
     * Each device's ancestors up the parent chain (cycle-guarded), read fleet-wide.
     *
     * @param  array<int, int|null>  $parentOf  device id => parent id, for the map's devices
     * @return array<int, list<int>>
     */
    private function ancestors(array $parentOf): array
    {
        $all = $parentOf;
        $missing = array_values(array_filter(array_unique(array_values($parentOf)), fn ($p) => $p !== null && ! array_key_exists($p, $all)));
        while ($missing !== []) {
            $found = Device::withoutGlobalScopes()->whereIn('id', $missing)->pluck('parent_device_id', 'id')->all();
            foreach ($missing as $id) {
                $all[$id] = $found[$id] ?? null;
            }
            $missing = array_values(array_filter(array_unique(array_values($found)), fn ($p) => $p !== null && ! array_key_exists($p, $all)));
        }

        $out = [];
        foreach (array_keys($parentOf) as $id) {
            $chain = [];
            $seen = [$id => true];
            $p = $all[$id] ?? null;
            while ($p !== null && ! isset($seen[$p])) {
                $seen[$p] = true;
                $chain[] = (int) $p;
                $p = $all[$p] ?? null;
            }
            $out[(int) $id] = $chain;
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
     * Reboots the poller caught in the window, oldest first, per device.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<array{ts: int, previous_uptime_s: int|null, estimated: bool}>>
     */
    private function reboots(array $deviceIds, CarbonImmutable $fromAt, CarbonImmutable $toAt): array
    {
        $out = [];
        foreach (array_chunk($deviceIds, 1000) as $chunk) {
            $rows = DB::table('device_reboots')
                ->whereIn('device_id', $chunk)
                ->whereBetween('booted_at', [$fromAt, $toAt])
                ->orderBy('booted_at')
                ->get(['device_id', 'booted_at', 'previous_uptime_s']);
            foreach ($rows as $r) {
                $out[(int) $r->device_id][] = [
                    'ts' => CarbonImmutable::parse($r->booted_at, 'UTC')->getTimestamp(),
                    'previous_uptime_s' => $r->previous_uptime_s !== null ? (int) $r->previous_uptime_s : null,
                    'estimated' => false,
                ];
            }
        }

        return $out;
    }

    /**
     * The current boot worked out from the last uptime reading, when it's in the window and isn't
     * one of the recorded reboots (the same boot, give or take the poll interval) - as the Events
     * tab does.
     *
     * @param  list<array{ts: int, previous_uptime_s: int|null, estimated: bool}>  $recorded
     * @return array{ts: int, previous_uptime_s: null, estimated: true}|null
     */
    private function lastBoot(Device $d, array $recorded, int $from, int $to): ?array
    {
        if ($d->uptime_seconds === null || $d->uptime_at === null) {
            return null;
        }
        $booted = CarbonImmutable::instance($d->uptime_at)->getTimestamp() - (int) $d->uptime_seconds;
        if ($booted < $from || $booted > $to) {
            return null;
        }
        foreach ($recorded as $r) {
            if (abs($r['ts'] - $booted) <= self::SAME_BOOT_S) {
                return null;
            }
        }

        return ['ts' => $booted, 'previous_uptime_s' => null, 'estimated' => true];
    }

    /**
     * What a reboot most likely was: planned (in maintenance), part of an outage (during one or just
     * after it ended: likely power), or silent (no outage near it: back within the ping interval).
     *
     * @param  list<array{0: int, 1: int}>  $maint
     * @param  list<array{0: int, 1: int}>  $outages
     */
    private function hint(int $t, array $maint, array $outages): string
    {
        foreach ($maint as [$s, $e]) {
            if ($t >= $s && $t < $e) {
                return 'maintenance';
            }
        }
        foreach ($outages as [$s, $e]) {
            if ($t >= $s && $t <= $e + self::AFTER_OUTAGE_S) {
                return 'outage';
            }
        }

        return 'silent';
    }

    /**
     * Enabled maintenance windows overlapping the range, per device they cover.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<array{0: int, 1: int}>>
     */
    private function maintenance(array $deviceIds, int $from, int $to): array
    {
        $windows = MaintenanceWindow::query()
            ->where('enabled', true)
            ->where('starts_at', '<', CarbonImmutable::createFromTimestamp($to))
            ->where('ends_at', '>', CarbonImmutable::createFromTimestamp($from))
            ->get();

        $out = [];
        foreach ($windows as $w) {
            $covers = DeviceScope::resolve($w->scope);
            $span = [CarbonImmutable::instance($w->starts_at)->getTimestamp(), CarbonImmutable::instance($w->ends_at)->getTimestamp()];
            foreach ($covers === null ? $deviceIds : array_intersect($deviceIds, $covers) as $id) {
                $out[(int) $id][] = $span;
            }
        }

        return array_map(fn (array $spans) => Intervals::union($spans), $out);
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
