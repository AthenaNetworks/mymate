<?php

namespace App\Http\Controllers\Api;

use App\Enums\DeviceType;
use App\Http\Controllers\Controller;
use App\Http\Requests\ScopeRules;
use App\Http\Resources\OutageResource;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use App\Support\DeviceReboots;
use App\Support\DeviceScope;
use App\Support\Intervals;
use App\Support\MapTree;
use App\Support\OutageKinds;
use App\Support\OutageWindow;
use App\Support\Visibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Validation\Rule;

/**
 * Outage timeline. Newest-first, capped at LIMIT rows with the ongoing ones kept first, so a busy
 * range can't push a device that's still down off the list. Optional filters, all applied in the query before the
 * cap, so a quiet map's outages aren't crowded out by a busy one's:
 *
 *  - `device_id` (one device), `state=open|closed`
 *  - `map_id` (devices placed on that map, plus its sub-maps unless `submaps=0`)
 *  - `device_types[]` (router, switch, ap, server, internet, unknown - any of them)
 *  - `scope` (the alert include / except shape, as JSON: ScopeRules::fromQuery): the device filter
 *    the Availability pages share. It narrows on top of `map_id` / `device_types`, which stay for
 *    older callers. With no `map_id`, a scope that includes exactly one map groups the histogram
 *    and lanes by that map's sub-maps, as `map_id` does.
 *  - `min_duration` seconds: hide resolved outages shorter than this (ongoing ones always show)
 *  - `long_down=hide|only` with a `range`: leave out (or show only) outages that were down for the
 *    whole range and started more than `long_down_after` seconds ago (default a day), so devices
 *    that have been dead for weeks don't crowd out what's happening now. See longDownClause().
 *  - `range` (a preset in OutageWindow, read on the viewer's clock `tz`): outages that started
 *    in it, plus any still ongoing. `from` + `to` instead narrow it to one histogram bar: only
 *    outages that started in that window. With neither, there's no time limit (the nav badge).
 *
 * The histogram counts, per bar of the range, how many distinct devices went down, split by the
 * map branch they're on or by device type (see histogram()), types in network order. The lanes count, for the same groups,
 * how many devices were down in each quarter of a bar (see lanes()).
 *
 * Both also count reboots (DeviceReboots: recorded by uptime polling, so ping-only devices have
 * none) of every device the map and type filters let in, and how many of them were silent (no
 * outage explains them). Only recorded reboots are counted; a worked-out last boot is listed for
 * an opened lane's devices but never counted.
 *
 * A restricted operator only sees outages for devices they can see (the Device visibility
 * scope, via whereHas), like every other device read.
 */
class OutageController extends Controller
{
    private const LIMIT = 500;

    /**
     * Segments in a histogram: up to this many groups are named; past it, the biggest
     * MAX_GROUPS - 1 are named and the rest summed as "Other". Matches the page's 7-colour
     * categorical palette (a colour per group, never a cycled repeat).
     */
    private const MAX_GROUPS = 7;

    /** Lanes: each histogram bar is split into this many slices. */
    private const SLICES_PER_BAR = 4;

    /** Lanes: how many of an opened lane's devices are listed under it. */
    private const LANE_DEVICES = 8;

    /** Lanes: how many of a slice's devices are named in its tooltip. */
    private const LANE_SAMPLE = 4;

    /** The Kind lanes, in the order they're drawn. */
    private const KIND_LABELS = [
        OutageKinds::DOWN => 'Down',
        OutageKinds::PARENT => 'Parent down',
        OutageKinds::MAINTENANCE => 'Maintenance',
    ];

    /** The Kind lane for reboots no outage of the device explains (drawn only as reboots). */
    private const REBOOTED_LANE = 'kind:rebooted';

    /** Device type groups are listed in this order: upstream first, then down the network. */
    private const TYPE_ORDER = ['internet' => 0, 'router' => 1, 'switch' => 2, 'ap' => 3, 'server' => 4, 'unknown' => 5];

    /** long_down: an outage must have started at least this long ago to count as long-term down. */
    private const LONG_DOWN_AFTER = 86400;

    private const TYPE_LABELS = [
        'router' => 'Router', 'switch' => 'Switch', 'ap' => 'Access point',
        'server' => 'Server', 'internet' => 'Internet', 'unknown' => 'Unknown',
    ];

    /**
     * The scopes resolved so far in this request (applyScope()).
     *
     * @var array<string, array{ids: array<int>|null, except: array<int>|null}>
     */
    private array $scopeParts = [];

    public function index(Request $request): AnonymousResourceCollection
    {
        $v = $this->validated($request, [
            ...$this->filterRules(),
            'device_id' => ['sometimes', 'integer'],
            'from' => ['sometimes', 'date', 'required_with:to'],
            'to' => ['sometimes', 'date', 'required_with:from', 'after:from'],
            // with from/to: outages that were down at any point in the window, not just those that
            // started in it (a stretch picked on the lanes)
            'overlap' => ['sometimes', 'boolean'],
        ]);

        $query = $this->filtered($v)
            // The device's maps ride along so the page can jump to one it's on; the Map scope
            // drops any a restricted operator can't open.
            ->with(['device.mapPositions.map:id,name,parent_map_id'])
            // Ongoing outages claim the cap first: with a busy range, ones that started before it
            // (still down, so still listed) would otherwise sort past the 500th row and drop off.
            ->orderByRaw('(ended_at is null) desc')
            ->orderByDesc('started_at')
            ->orderByDesc('id');

        $deviceId = (int) ($v['device_id'] ?? 0);
        if ($deviceId > 0) {
            $query->where('device_id', $deviceId);
        }

        if (isset($v['from'], $v['to'])) {
            $from = CarbonImmutable::parse($v['from'])->utc();
            $to = CarbonImmutable::parse($v['to'])->utc();
            if ($request->boolean('overlap')) {
                $query->where('started_at', '<', $to)->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $from));
            } else {
                $query->where('started_at', '>=', $from)->where('started_at', '<', $to);
            }
        } elseif (isset($v['range'])) {
            $window = OutageWindow::for($v['range'], $v['tz'] ?? 'UTC');
            $query->where(fn (Builder $q) => $q->where('started_at', '>=', $window->from)->orWhereNull('ended_at'));
        }

        // Shown newest first whatever the cap kept.
        $rows = $query->limit(self::LIMIT)->get()
            ->sortBy(fn (Outage $o) => [-$o->started_at->getTimestamp(), -$o->id])
            ->values();

        return OutageResource::collection($rows);
    }

    /**
     * Distinct devices that went down in each bar of the range, stacked by group:
     *  - `group_by=map`: the map branch the device is on. With no map filter, its top-level map;
     *    with one, the sub-map of it the device is under (or the chosen map itself). A device on
     *    several branches counts once, under the branch whose name sorts first, so a bar's
     *    segments add up to its total.
     *  - `group_by=type`: the device type.
     * Up to MAX_GROUPS groups (ranked by devices over the whole range) are named; past that the
     * biggest MAX_GROUPS - 1 are named and the rest summed as "Other".
     */
    public function histogram(Request $request): JsonResponse
    {
        $v = $this->validated($request, [
            ...$this->filterRules(),
            'range' => ['required', 'string', Rule::in(array_keys(OutageWindow::RANGES))],
            'group_by' => ['sometimes', 'string', Rule::in(['map', 'type'])],
        ]);
        $window = OutageWindow::for($v['range'], $v['tz'] ?? 'UTC');
        $groupBy = $v['group_by'] ?? 'map';

        try {
            $rows = $this->bucketRows($v, $window);
        } catch (QueryException $e) {
            // A zone PHP knows but this Postgres doesn't (their tz databases can differ): draw
            // the chart on UTC rather than fail. Anything else, or a failure on UTC, is real.
            if ($window->timezone === 'UTC') {
                throw $e;
            }
            $window = OutageWindow::for($v['range'], 'UTC');
            $rows = $this->bucketRows($v, $window);
        }

        $deviceIds = $rows->pluck('device_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $groupOf = $this->groupsOf($deviceIds, $groupBy, $v);
        [$named, $groups] = $this->rankGroups($deviceIds, $groupOf);

        // Reboots per bar: [all, silent].
        $edges = array_map(fn (int $i) => $window->bucketStart($i)->getTimestamp(), range(0, $window->buckets));
        $now = CarbonImmutable::now()->getTimestamp();
        $boots = array_fill(0, $window->buckets, [0, 0]);
        $bootTotals = [0, 0];
        foreach ($this->rebootsFor($v, $edges[0], $edges[$window->buckets], $now) as $list) {
            foreach ($list as $b) {
                $i = self::sliceAt($edges, $b['ts']);
                $silent = $b['hint'] === DeviceReboots::SILENT ? 1 : 0;
                $boots[$i][0]++;
                $boots[$i][1] += $silent;
                $bootTotals[0]++;
                $bootTotals[1] += $silent;
            }
        }

        $counts = array_fill(0, $window->buckets, []);
        foreach ($rows as $row) {
            $i = (int) $row->bucket;
            if ($i < 0 || $i >= $window->buckets) {
                continue;
            }
            $id = (int) $row->device_id;
            $key = isset($named[$groupOf[$id]['key']]) ? $groupOf[$id]['key'] : 'other';
            $counts[$i][$key] = ($counts[$i][$key] ?? 0) + 1;
        }

        return response()->json(['data' => [
            'range' => $v['range'],
            'group_by' => $groupBy,
            'from' => $window->from->toIso8601ZuluString(),
            'to' => $window->to->toIso8601ZuluString(),
            'bucket_s' => $window->bucketSeconds,
            'groups' => array_values($groups),
            'reboots' => ['total' => $bootTotals[0], 'silent' => $bootTotals[1]],
            'buckets' => array_map(fn (int $i) => [
                'start' => $window->bucketStart($i)->toIso8601ZuluString(),
                'end' => $window->bucketStart($i + 1)->toIso8601ZuluString(),
                'total' => array_sum($counts[$i]),
                'counts' => (object) $counts[$i],
                'reboots' => $boots[$i][0],
                'reboots_silent' => $boots[$i][1],
            ], range(0, $window->buckets - 1)),
        ]]);
    }

    /**
     * How many devices `long_down=hide` leaves out (GET /api/outages/long-down): those down for
     * the whole range that went down more than `long_down_after` ago, within the page's other
     * filters. For the "N devices down the whole range" chip above the list.
     */
    public function longDown(Request $request): JsonResponse
    {
        $v = $this->validated($request, [
            ...$this->filterRules(),
            'range' => ['required', 'string', Rule::in(array_keys(OutageWindow::RANGES))],
        ]);

        return response()->json(['data' => ['devices' => count($this->longDownDevices($v))]]);
    }

    /**
     * The lanes view: for each group of the histogram (map branch or device type, ranked and
     * capped the same way), how many of its devices were down in each slice of the range. A slice
     * is a quarter of a histogram bar, so 24 hours is 96 slices of 15 minutes. A device counts in a
     * slice when any of its outages overlaps it, and an outage still open runs to now.
     *
     * `group_by=kind` (lanes only) splits the downtime instead: Down, Parent down (a device up its
     * parent chain was down too) and Maintenance (inside a window covering it), each moment one
     * kind (OutageKinds). A device can be in two kind lanes in one slice when its kind changed.
     *
     * Each lane also says how many devices the group has (`size`, within the page's map and type
     * filters; every such device for the kind lanes), its busiest slice (`peak`), and per slice a
     * few of the devices down, by name, and how many were parent down, for the tooltip. Groups
     * here rank by devices down at any point in the range, where the histogram ranks by devices
     * that went down in it.
     *
     * Reboots: each lane has `reboots`, sparse [slice, reboots, of them silent, a few device ids], for its group's
     * devices, including ones that rebooted but never went down (they don't count in `devices`).
     * A reboot whose group has no lane is only in the `reboots` totals. On the Kind lanes a reboot
     * goes on the lane of the kind the device was in then (or just before), and one with no
     * downtime near it on an extra lane, `kind:rebooted` ("Rebooted, not seen down").
     */
    public function lanes(Request $request): JsonResponse
    {
        $v = $this->validated($request, $this->laneRules());
        [$window, $groupBy, $now, $edges, $spans, $kinds] = $this->laneDowntime($v);
        $slices = count($edges) - 1;
        $deviceIds = array_keys($spans);

        // slice => lane key => device id => true
        $marks = array_fill(0, $slices, []);
        $mark = function (string $key, int $id, array $intervals) use (&$marks, $edges): void {
            foreach ($intervals as [$s, $e]) {
                for ($i = self::sliceAt($edges, $s), $last = self::sliceAt($edges, $e - 1); $i <= $last; $i++) {
                    $marks[$i][$key][$id] = true;
                }
            }
        };

        if ($groupBy === 'kind') {
            foreach ($kinds as $id => $split) {
                foreach ($split as $kind => $intervals) {
                    $mark("kind:{$kind}", $id, $intervals);
                }
            }
            $groups = [];
            foreach (self::KIND_LABELS as $kind => $label) {
                $ids = [];
                foreach ($marks as $byLane) {
                    $ids += $byLane["kind:{$kind}"] ?? [];
                }
                if ($ids !== []) {
                    $groups["kind:{$kind}"] = ['key' => "kind:{$kind}", 'label' => $label, 'map_id' => null, 'type' => null, 'kind' => $kind, 'devices' => count($ids)];
                }
            }
            $everyone = count(array_unique([...$this->candidateDevices($v), ...$deviceIds]));
            $size = array_map(fn () => $everyone, $groups);
        } else {
            $groupOf = $this->groupsOf($deviceIds, $groupBy, $v);
            [$named, $groups] = $this->rankGroups($deviceIds, $groupOf);
            $groups = array_map(fn (array $g) => $g + ['kind' => null], $groups);
            $keyOf = fn (int $id): string => isset($named[$groupOf[$id]['key']]) ? $groupOf[$id]['key'] : 'other';
            foreach ($spans as $id => $intervals) {
                $mark($keyOf($id), $id, $intervals);
                $mark('parent', $id, $kinds[$id][OutageKinds::PARENT] ?? []);
            }

            // How many devices each group has, within the page's map and type filters.
            $size = [];
            if ($groups !== []) {
                $all = $this->candidateDevices($v);
                foreach ($this->groupsOf(array_values(array_unique([...$all, ...$deviceIds])), $groupBy, $v) as $g) {
                    $key = isset($named[$g['key']]) ? $g['key'] : 'other';
                    $size[$key] = ($size[$key] ?? 0) + 1;
                }
            }
        }

        // Per lane, per slice: how many were down, a few of them (names sorted, for the tooltip),
        // and how many of them were parent down (always 0 on the Kind lanes, which split it out).
        $names = $this->namesOf($deviceIds);
        $cells = [];
        $peak = [];
        foreach ($marks as $i => $byLane) {
            $parents = $byLane['parent'] ?? [];
            unset($byLane['parent']);
            foreach ($byLane as $key => $ids) {
                $laneIds = array_keys($ids);
                usort($laneIds, fn (int $a, int $b) => [mb_strtolower($names[$a] ?? ''), $a] <=> [mb_strtolower($names[$b] ?? ''), $b]);
                $cells[$key][] = [$i, count($laneIds), array_slice($laneIds, 0, self::LANE_SAMPLE), count(array_intersect_key($ids, $parents))];
                $peak[$key] = max($peak[$key] ?? 0, count($laneIds));
            }
        }
        $sampled = [];
        foreach ($cells as $laneCells) {
            foreach ($laneCells as [, , $ids]) {
                foreach ($ids as $id) {
                    $sampled[$id] = $names[$id] ?? "#{$id}";
                }
            }
        }

        // Reboots per lane, per slice: [slice, reboots, of them silent].
        $boots = $this->rebootsFor($v, $edges[0], $edges[$slices], $now);
        $bootLaneOf = $groupBy === 'kind' ? null : $this->groupsOf(array_keys($boots), $groupBy, $v);
        $bootMarks = [];
        $bootTotals = [0, 0];
        $rebootedOnly = [];
        foreach ($boots as $id => $list) {
            foreach ($list as $b) {
                $silent = $b['hint'] === DeviceReboots::SILENT ? 1 : 0;
                $bootTotals[0]++;
                $bootTotals[1] += $silent;
                if ($bootLaneOf === null) {
                    $key = $this->bootKindLane($kinds[$id] ?? [], $b['ts']);
                    if ($key === self::REBOOTED_LANE) {
                        $rebootedOnly[$id] = true;
                    }
                } else {
                    $key = isset($named[$bootLaneOf[$id]['key']]) ? $bootLaneOf[$id]['key'] : 'other';
                }
                $i = self::sliceAt($edges, $b['ts']);
                $bootMarks[$key][$i][0] = ($bootMarks[$key][$i][0] ?? 0) + 1;
                $bootMarks[$key][$i][1] = ($bootMarks[$key][$i][1] ?? 0) + $silent;
                $bootMarks[$key][$i][2][$id] = true;
            }
        }
        if ($rebootedOnly !== []) {
            $groups[self::REBOOTED_LANE] = ['key' => self::REBOOTED_LANE, 'label' => 'Rebooted, not seen down', 'map_id' => null, 'type' => null, 'kind' => 'rebooted', 'devices' => count($rebootedOnly)];
            $size[self::REBOOTED_LANE] = $everyone;
        }
        $bootIds = array_keys(array_diff_key($boots, $names));
        if ($bootIds !== []) {
            $names += $this->namesOf($bootIds);
        }
        $bootCells = [];
        foreach ($bootMarks as $key => $bySlice) {
            if (! isset($groups[$key])) {
                continue; // a group with no lane: only in the totals
            }
            ksort($bySlice);
            foreach ($bySlice as $i => [$n, $silent, $ids]) {
                $ids = array_keys($ids);
                usort($ids, fn (int $a, int $b) => [mb_strtolower($names[$a] ?? ''), $a] <=> [mb_strtolower($names[$b] ?? ''), $b]);
                $sample = array_slice($ids, 0, self::LANE_SAMPLE);
                $bootCells[$key][] = [$i, $n, $silent, $sample];
                foreach ($sample as $id) {
                    $sampled[$id] = $names[$id] ?? "#{$id}";
                }
            }
        }

        $iso = fn (int $t): string => CarbonImmutable::createFromTimestamp($t, 'UTC')->toIso8601ZuluString();

        return response()->json(['data' => [
            'range' => $v['range'],
            'group_by' => $groupBy,
            'from' => $window->from->toIso8601ZuluString(),
            'to' => $window->to->toIso8601ZuluString(),
            'now' => $iso($now),
            'reboots' => ['total' => $bootTotals[0], 'silent' => $bootTotals[1]],
            'bucket_s' => $window->bucketSeconds,
            'edges' => array_map($iso, $edges),
            'lanes' => array_values(array_map(fn (array $g) => $g + [
                'size' => max($size[$g['key']] ?? 0, $g['devices']),
                'peak' => $peak[$g['key']] ?? 0,
                'cells' => $cells[$g['key']] ?? [],
                'reboots' => $bootCells[$g['key']] ?? [],
            ], $groups)),
            'names' => (object) $sampled,
        ]]);
    }

    /**
     * The devices of one lane (GET /api/outages/lanes/devices, `lane` = a lane's key), for the
     * Lanes view's opened lane: the LANE_DEVICES with the most downtime in the range, each with
     * its downtime split by kind ([start, end, kind] in ISO, kind down / parent / maintenance), and
     * how many devices the lane has in all. Same filters and grouping as lanes().
     *
     * Each device also lists its reboots in the range, [at, hint, estimated]: the recorded ones
     * and, when the poller missed it, the boot worked out from its last uptime reading. The Kind
     * view's `kind:rebooted` lane lists the devices with reboots no downtime explains, most first.
     */
    public function laneDevices(Request $request): JsonResponse
    {
        $v = $this->validated($request, [...$this->laneRules(), 'lane' => ['required', 'string', 'max:64']]);
        [, $groupBy, $now, $edges, $spans, $kinds] = $this->laneDowntime($v);
        $lane = $v['lane'];
        $from = $edges[0];
        $to = $edges[count($edges) - 1];
        $bootCount = [];

        if ($groupBy === 'kind' && $lane === self::REBOOTED_LANE) {
            $kind = 'rebooted';
            foreach ($this->rebootsFor($v, $from, $to, $now) as $id => $list) {
                foreach ($list as $b) {
                    if ($this->bootKindLane($kinds[$id] ?? [], $b['ts']) === self::REBOOTED_LANE) {
                        $bootCount[$id] = ($bootCount[$id] ?? 0) + 1;
                    }
                }
            }
            $members = array_keys($bootCount);
        } elseif ($groupBy === 'kind') {
            $kind = str_starts_with($lane, 'kind:') ? substr($lane, 5) : '';
            $members = array_keys(array_filter($kinds, fn (array $split) => ($split[$kind] ?? []) !== []));
        } else {
            $deviceIds = array_keys($spans);
            $groupOf = $this->groupsOf($deviceIds, $groupBy, $v);
            [$named] = $this->rankGroups($deviceIds, $groupOf);
            $members = array_values(array_filter($deviceIds, fn (int $id) => (isset($named[$groupOf[$id]['key']]) ? $groupOf[$id]['key'] : 'other') === $lane));
        }

        $downS = [];
        foreach ($members as $id) {
            $downS[$id] = match (true) {
                $groupBy !== 'kind' => Intervals::length($spans[$id]),
                $kind === 'rebooted' => Intervals::length($spans[$id] ?? []),
                default => Intervals::length($kinds[$id][$kind]),
            };
        }
        $devices = Device::query()->whereIn('id', $members)->get(['id', 'name', 'alias', 'device_type', 'uptime_seconds', 'uptime_at'])->keyBy('id');
        // Most downtime first (on the rebooted lane, most reboots), then by name.
        $rank = fn (int $id): array => [-($bootCount[$id] ?? 0), -$downS[$id], mb_strtolower((string) ($devices[$id]->name ?? '')), $id];
        $top = $members;
        usort($top, fn (int $a, int $b) => $rank($a) <=> $rank($b));
        $top = array_slice($top, 0, self::LANE_DEVICES);
        $reboots = $this->deviceReboots(array_intersect_key($devices->all(), array_flip($top)), $from, $to, $now);

        $iso = fn (int $t): string => CarbonImmutable::createFromTimestamp($t, 'UTC')->toIso8601ZuluString();
        $rows = [];
        foreach ($top as $id) {
            $d = $devices[$id] ?? null;
            if ($d === null) {
                continue;
            }
            $segments = [];
            foreach ($kinds[$id] ?? [] as $kind => $intervals) {
                foreach ($intervals as [$s, $e]) {
                    $segments[] = [$iso($s), $iso($e), $kind];
                }
            }
            usort($segments, fn (array $a, array $b) => strcmp($a[0], $b[0]));
            $rows[] = [
                'id' => $id,
                'name' => $d->name,
                'alias' => $d->alias,
                'device_type' => $d->device_type?->value ?? $d->device_type,
                'down_s' => $downS[$id],
                'segments' => $segments,
                'reboots' => $reboots[$id] ?? [],
            ];
        }

        return response()->json(['data' => ['lane' => $lane, 'total' => count($members), 'devices' => $rows]]);
    }

    /**
     * device id => what the page calls it (the alias, else the name).
     *
     * @param  list<int>  $deviceIds
     * @return array<int, string>
     */
    private function namesOf(array $deviceIds): array
    {
        $out = [];
        foreach (array_chunk($deviceIds, 1000) as $chunk) {
            foreach (Device::query()->whereIn('id', $chunk)->get(['id', 'name', 'alias']) as $d) {
                $out[(int) $d->id] = trim((string) $d->alias) !== '' ? trim((string) $d->alias) : (string) $d->name;
            }
        }

        return $out;
    }

    /**
     * Recorded reboots, with hints, of every device the page's map and type filters let in.
     *
     * @param  array<string, mixed>  $v
     * @return array<int, list<array{ts: int, hint: string}>>
     */
    private function rebootsFor(array $v, int $from, int $to, int $now): array
    {
        return DeviceReboots::hinted($this->candidateDevices($v), $from, $to, $now);
    }

    /**
     * An opened lane's reboots per device: recorded ones plus the worked-out last boot, oldest
     * first, each [at (ISO), hint, estimated].
     *
     * @param  array<int, Device>  $devices
     * @return array<int, list<array{0: string, 1: string, 2: bool}>>
     */
    private function deviceReboots(array $devices, int $from, int $to, int $now): array
    {
        $ids = array_map('intval', array_keys($devices));
        if ($ids === []) {
            return [];
        }
        $recorded = DeviceReboots::recorded($ids, $from, $to);
        $outages = OutageKinds::outageSpans($ids, $from - DeviceReboots::AFTER_OUTAGE_S, $to, $now);
        $maintenance = OutageKinds::maintenance($ids, $from, $to);

        $out = [];
        foreach ($devices as $id => $d) {
            $boots = $recorded[$id] ?? [];
            $estimate = DeviceReboots::lastBoot($d, $boots, $from, $to);
            if ($estimate !== null) {
                $boots[] = $estimate;
                usort($boots, fn (array $a, array $b) => $a['ts'] <=> $b['ts']);
            }
            foreach ($boots as $b) {
                $out[$id][] = [
                    CarbonImmutable::createFromTimestamp($b['ts'], 'UTC')->toIso8601ZuluString(),
                    DeviceReboots::hint($b['ts'], $maintenance[$id] ?? [], $outages[$id] ?? []),
                    $b['estimated'],
                ];
            }
        }

        return $out;
    }

    /**
     * The Kind lane a reboot at $t goes on: the kind the device was in then, or up to
     * AFTER_OUTAGE_S after (maintenance first, then parent down, then down), else the rebooted lane.
     *
     * @param  array<string, list<array{0: int, 1: int}>>  $split
     */
    private function bootKindLane(array $split, int $t): string
    {
        foreach ([OutageKinds::MAINTENANCE, OutageKinds::PARENT, OutageKinds::DOWN] as $kind) {
            foreach ($split[$kind] ?? [] as [$s, $e]) {
                if ($t >= $s && $t <= $e + DeviceReboots::AFTER_OUTAGE_S) {
                    return "kind:{$kind}";
                }
            }
        }

        return self::REBOOTED_LANE;
    }

    /** @return array<string, list<mixed>> */
    private function laneRules(): array
    {
        return [
            ...$this->filterRules(),
            'range' => ['required', 'string', Rule::in(array_keys(OutageWindow::RANGES))],
            'group_by' => ['sometimes', 'string', Rule::in(['map', 'type', 'kind'])],
        ];
    }

    /**
     * What the lanes are drawn from: the window, its slice edges (each bar split into
     * SLICES_PER_BAR equal parts, unix seconds), each device's downtime in it (merged; open
     * outages run to now) and the same downtime split by kind (see OutageKinds).
     *
     * @param  array<string, mixed>  $v
     * @return array{0: OutageWindow, 1: string, 2: int, 3: list<int>, 4: array<int, list<array{0: int, 1: int}>>, 5: array<int, array<string, list<array{0: int, 1: int}>>>}
     */
    private function laneDowntime(array $v): array
    {
        $window = OutageWindow::for($v['range'], $v['tz'] ?? 'UTC');
        $groupBy = $v['group_by'] ?? 'map';
        $now = CarbonImmutable::now()->getTimestamp();

        // Slice edges, in unix seconds: each bar split into SLICES_PER_BAR equal parts.
        $edges = [];
        for ($b = 0; $b < $window->buckets; $b++) {
            $start = $window->bucketStart($b)->getTimestamp();
            $end = $window->bucketStart($b + 1)->getTimestamp();
            for ($k = 0; $k < self::SLICES_PER_BAR; $k++) {
                $edges[] = $start + intdiv(($end - $start) * $k, self::SLICES_PER_BAR);
            }
        }
        $edges[] = $window->to->getTimestamp();
        $slices = count($edges) - 1;

        $rows = $this->filtered($v)
            ->where('started_at', '<', $window->to)
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $window->from))
            ->select(['device_id', 'started_at', 'ended_at'])
            ->toBase()
            ->get();

        // Each device's downtime in the range, merged; open outages run to now.
        $windowStart = $edges[0];
        $windowEnd = min($edges[$slices], $now);
        $spans = [];
        foreach ($rows as $row) {
            $s = max(CarbonImmutable::parse($row->started_at, 'UTC')->getTimestamp(), $windowStart);
            $e = min($row->ended_at !== null ? CarbonImmutable::parse($row->ended_at, 'UTC')->getTimestamp() : $now, $windowEnd);
            if ($e > $s) {
                $spans[(int) $row->device_id][] = [$s, $e];
            }
        }
        $spans = array_map(fn (array $list) => Intervals::union($list), $spans);
        $deviceIds = array_keys($spans);

        // The same downtime split by kind (down, parent down, maintenance; see OutageKinds): the
        // Kind lanes are these, and the other lanes' tooltips count the parent down.
        $kinds = [];
        if ($deviceIds !== []) {
            $ancestors = OutageKinds::ancestorsOf($deviceIds);
            $upstreamIds = array_values(array_unique(array_merge([], ...array_values($ancestors))));
            $upstreamSpans = OutageKinds::outageSpans($upstreamIds, $windowStart, $windowEnd, $now);
            $maintenance = OutageKinds::maintenance($deviceIds, $windowStart, $windowEnd);
            foreach ($spans as $id => $mine) {
                $up = [];
                foreach ($ancestors[$id] ?? [] as $a) {
                    array_push($up, ...($upstreamSpans[$a] ?? []));
                }
                $kinds[$id] = OutageKinds::split($mine, Intervals::union($up), Intervals::clip($maintenance[$id] ?? [], $windowStart, $windowEnd));
            }
        }

        return [$window, $groupBy, $now, $edges, $spans, $kinds];
    }

    /** The slice holding instant $t: the last edge at or before it (edges are sorted). */
    private static function sliceAt(array $edges, int $t): int
    {
        $lo = 0;
        $hi = count($edges) - 2;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($edges[$mid] <= $t) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        return $lo;
    }

    /**
     * device id => its group, by device type or map branch.
     *
     * @param  list<int>  $deviceIds
     * @param  array<string, mixed>  $v
     * @return array<int, array{key: string, label: string, map_id: ?int, type: ?string}>
     */
    private function groupsOf(array $deviceIds, string $groupBy, array $v): array
    {
        if ($groupBy === 'type') {
            return $this->typeGroups($deviceIds);
        }
        [$selected, $withSubmaps] = $this->selectedMap($v);

        return $this->mapGroups($deviceIds, $selected, $withSubmaps);
    }

    /**
     * The map the page is narrowed to, for grouping by map branch: `map_id` (with `submaps`, on
     * by default), else the one map a scope includes (with its `submaps`), else none.
     *
     * @param  array<string, mixed>  $v
     * @return array{0: ?int, 1: bool}
     */
    private function selectedMap(array $v): array
    {
        if (isset($v['map_id'])) {
            return [(int) $v['map_id'], (bool) ($v['submaps'] ?? true)];
        }
        $include = $v['scope']['include'] ?? null;
        if (is_array($include) && count($include['map_ids'] ?? []) === 1) {
            return [(int) $include['map_ids'][0], (bool) ($include['submaps'] ?? false)];
        }

        return [null, true];
    }

    /**
     * Validate the request and add its device filter (`scope`, as JSON in the query) as `scope`.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $rules): array
    {
        $v = $request->validate($rules);
        $v['scope'] = ScopeRules::fromQuery($request);

        return $v;
    }

    /**
     * Narrow a query to the devices a scope covers, on $column (a device id). The scope is resolved
     * once per request; an "everything except" scope filters by the short list it leaves out.
     *
     * @param  Builder<\Illuminate\Database\Eloquent\Model>  $query
     * @param  array<string, mixed>|null  $scope
     */
    private function applyScope(Builder $query, ?array $scope, string $column): void
    {
        if ($scope === null) {
            return;
        }
        $key = (string) json_encode($scope);
        ['ids' => $ids, 'except' => $except] = $this->scopeParts[$key] ??= DeviceScope::resolveParts($scope);
        if ($except !== null) {
            if ($except !== []) {
                $query->whereIntegerNotInRaw($column, $except);
            }
        } elseif ($ids !== null) {
            $query->whereIntegerInRaw($column, $ids);
        }
    }

    /**
     * Rank the groups by how many devices they have: up to MAX_GROUPS are named; past that the
     * biggest MAX_GROUPS - 1 are named and the rest go in "Other" (always last). Named groups are
     * listed biggest first, except device types, which keep TYPE_ORDER.
     *
     * @param  list<int>  $deviceIds
     * @param  array<int, array{key: string, label: string, map_id: ?int, type: ?string}>  $groupOf
     * @return array{0: array<string, int>, 1: array<string, array<string, mixed>>} [named keys (flipped), groups by key]
     */
    private function rankGroups(array $deviceIds, array $groupOf): array
    {
        $devicesPerGroup = [];
        foreach ($deviceIds as $id) {
            $key = $groupOf[$id]['key'];
            $devicesPerGroup[$key] = ($devicesPerGroup[$key] ?? 0) + 1;
        }
        arsort($devicesPerGroup);
        $named = array_flip(array_slice(array_keys($devicesPerGroup), 0, count($devicesPerGroup) > self::MAX_GROUPS ? self::MAX_GROUPS - 1 : self::MAX_GROUPS));

        $groups = [];
        foreach ($deviceIds as $id) {
            $g = isset($named[$groupOf[$id]['key']]) ? $groupOf[$id] : ['key' => 'other', 'label' => 'Other', 'map_id' => null, 'type' => null];
            $groups[$g['key']] ??= $g + ['devices' => 0];
            $groups[$g['key']]['devices']++;
        }
        // Device types always come in network order (upstream first); maps biggest first.
        $typeRank = fn (array $g): int => $g['type'] !== null ? (self::TYPE_ORDER[$g['type']] ?? count(self::TYPE_ORDER)) : 0;
        uasort($groups, fn ($a, $b) => [$a['key'] === 'other', $typeRank($a), -$a['devices'], $a['label']] <=> [$b['key'] === 'other', $typeRank($b), -$b['devices'], $b['label']]);

        return [$named, $groups];
    }

    /**
     * Every device the page's map, device-type and scope filters let in (whether or not it had an
     * outage), through the Device visibility scope.
     *
     * @param  array<string, mixed>  $v
     * @return list<int>
     */
    private function candidateDevices(array $v): array
    {
        $query = Device::query();
        if (isset($v['map_id'])) {
            $mapIds = $this->mapAndDescendants((int) $v['map_id'], (bool) ($v['submaps'] ?? true));
            $query->whereHas('mapPositions', fn (Builder $p) => $p->whereIn('map_id', $mapIds));
        }
        if (! empty($v['device_types'])) {
            $query->whereIn('device_type', array_values(array_unique($v['device_types'])));
        }
        $this->applyScope($query, $v['scope'] ?? null, 'id');
        // Long-term down devices hidden: out of the lanes' sizes too. Shown alone: only them.
        $longDown = $v['long_down'] ?? null;
        if ($longDown !== null && isset($v['range'])) {
            $ids = $this->longDownDevices(['long_down' => 'only'] + $v);
            $longDown === 'only' ? $query->whereIn('id', $ids) : $query->whereNotIn('id', $ids);
        }

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * One row per (bar, device) for the histogram. Bars are numbered from the window start in
     * wall-clock seconds, so they follow the viewer's day boundaries (see OutageWindow).
     *
     * @param  array<string, mixed>  $v
     * @return BaseCollection<int, \stdClass>
     */
    private function bucketRows(array $v, OutageWindow $window): BaseCollection
    {
        return $this->filtered($v)
            ->where('started_at', '>=', $window->from)
            ->where('started_at', '<', $window->to)
            ->selectRaw(
                "floor((extract(epoch from ((started_at at time zone 'UTC') at time zone ?)) - ?) / ?)::int as bucket, device_id",
                [$window->timezone, $window->fromWall, $window->bucketSeconds],
            )
            ->distinct()
            ->toBase()
            ->get();
    }

    /** @return array<string, list<mixed>> */
    private function filterRules(): array
    {
        return [
            'state' => ['sometimes', 'nullable', 'string'],
            'map_id' => ['sometimes', 'integer'],
            'submaps' => ['sometimes', 'boolean'],
            'device_types' => ['sometimes', 'array'],
            'device_types.*' => ['string', Rule::enum(DeviceType::class)],
            'min_duration' => ['sometimes', 'integer', 'min:0', 'max:86400'],
            'range' => ['sometimes', 'string', Rule::in(array_keys(OutageWindow::RANGES))],
            'tz' => ['sometimes', 'string', 'max:64'],
            'long_down' => ['sometimes', 'nullable', 'string', Rule::in(['hide', 'only'])],
            'long_down_after' => ['sometimes', 'integer', 'min:0', 'max:7776000'],
        ];
    }

    /**
     * The outage query with every filter the list and the histogram share.
     *
     * @param  array<string, mixed>  $v
     * @return Builder<Outage>
     */
    private function filtered(array $v): Builder
    {
        $query = Outage::query();

        if (Visibility::restrictedUser()) {
            $query->whereHas('device');
        }

        $state = $v['state'] ?? null;
        if ($state === 'open') {
            $query->whereNull('ended_at');
        } elseif ($state === 'closed') {
            $query->whereNotNull('ended_at');
        }

        if (isset($v['map_id'])) {
            $mapIds = $this->mapAndDescendants((int) $v['map_id'], (bool) ($v['submaps'] ?? true));
            $query->whereHas('device.mapPositions', fn (Builder $p) => $p->whereIn('map_id', $mapIds));
        }

        if (! empty($v['device_types'])) {
            $query->whereHas('device', fn (Builder $d) => $d->whereIn('device_type', array_values(array_unique($v['device_types']))));
        }

        $this->applyScope($query, $v['scope'] ?? null, 'device_id');

        $minDuration = (int) ($v['min_duration'] ?? 0);
        if ($minDuration > 0) {
            // Ongoing outages always show - they haven't had the chance to be short yet.
            $query->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('duration_s', '>=', $minDuration));
        }

        $longDown = $v['long_down'] ?? null;
        if ($longDown !== null && isset($v['range'])) {
            $condition = $this->longDownClause($v);
            $longDown === 'only' ? $query->where($condition) : $query->whereNot($condition);
        }

        return $query;
    }

    /**
     * Long-term down, as a where-clause on outages: down for the whole range (started at or before
     * its start, and still down, or ended at or after its end - now, for a range that ends now) and
     * started at least `long_down_after` seconds ago. The age keeps a short range from hiding a
     * fresh outage: on "last hour", a router down for 90 minutes is news, not noise.
     *
     * @param  array<string, mixed>  $v  with a `range`
     */
    private function longDownClause(array $v): \Closure
    {
        $window = OutageWindow::for($v['range'], $v['tz'] ?? 'UTC');
        $now = CarbonImmutable::now();
        $after = (int) ($v['long_down_after'] ?? self::LONG_DOWN_AFTER);
        $startedBy = $window->from->min($now->subSeconds($after));
        $downUntil = $window->to->min($now);

        return fn (Builder $q) => $q->where('started_at', '<=', $startedBy)
            ->where(fn (Builder $e) => $e->whereNull('ended_at')->orWhere('ended_at', '>=', $downUntil));
    }

    /**
     * The devices long-term down (see longDownClause()) within the page's other filters.
     *
     * @param  array<string, mixed>  $v  with a `range`
     * @return list<int>
     */
    private function longDownDevices(array $v): array
    {
        $only = $this->filtered(['long_down' => 'only'] + $v);

        return $only->distinct()->pluck('device_id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * device id => its group by device type.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, array{key: string, label: string, map_id: null, type: string}>
     */
    private function typeGroups(array $deviceIds): array
    {
        $out = [];
        foreach (Device::query()->whereIn('id', $deviceIds)->get(['id', 'device_type']) as $device) {
            $type = $device->device_type instanceof DeviceType ? $device->device_type->value : (string) ($device->device_type ?? 'unknown');
            $out[(int) $device->id] = ['key' => "type:{$type}", 'label' => self::TYPE_LABELS[$type] ?? ucfirst($type), 'map_id' => null, 'type' => $type];
        }
        foreach ($deviceIds as $id) {
            $out[$id] ??= ['key' => 'type:unknown', 'label' => 'Unknown', 'map_id' => null, 'type' => 'unknown'];
        }

        return $out;
    }

    /**
     * device id => its group by map branch (see histogram()). Only maps this user can see count.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, array{key: string, label: string, map_id: ?int, type: null}>
     */
    private function mapGroups(array $deviceIds, ?int $selected, bool $withSubmaps): array
    {
        /** @var Collection<int, Map> $maps */
        $maps = Map::query()->get(['id', 'name', 'parent_map_id'])->keyBy('id');

        // The branch a map belongs to, memoised: the top-level map it's under, or with a map
        // chosen, the child of that map it's under (the chosen map for itself; null if outside).
        $branch = [];
        $branchOf = function (int $mapId) use (&$branch, $maps, $selected, $withSubmaps): ?int {
            if (array_key_exists($mapId, $branch)) {
                return $branch[$mapId];
            }
            $result = null;
            if ($selected === null) {
                $id = $mapId;
                for ($hops = 0; $hops < 64; $hops++) { // a parent cycle can't loop forever
                    $parent = $maps[$id]->parent_map_id ?? null;
                    if ($parent === null || ! $maps->has($parent)) {
                        break;
                    }
                    $id = (int) $parent;
                }
                $result = $id;
            } elseif ($mapId === $selected) {
                $result = $selected;
            } elseif ($withSubmaps) {
                $id = $mapId;
                for ($hops = 0; $hops < 64; $hops++) {
                    $parent = $maps[$id]->parent_map_id ?? null;
                    if ($parent === null || ! $maps->has($parent)) {
                        break;
                    }
                    if ((int) $parent === $selected) {
                        $result = $id;
                        break;
                    }
                    $id = (int) $parent;
                }
            }

            return $branch[$mapId] = $result;
        };

        $branchesByDevice = [];
        foreach (DeviceMapPosition::query()->whereIn('device_id', $deviceIds)->get(['device_id', 'map_id']) as $p) {
            $mapId = (int) $p->map_id;
            if (! $maps->has($mapId)) {
                continue; // a map this operator can't see
            }
            $b = $branchOf($mapId);
            if ($b !== null) {
                $branchesByDevice[(int) $p->device_id][$b] = true;
            }
        }

        $out = [];
        foreach ($deviceIds as $id) {
            $branches = array_keys($branchesByDevice[$id] ?? []);
            if ($branches === []) {
                $out[$id] = ['key' => 'none', 'label' => 'Not on a map', 'map_id' => null, 'type' => null];

                continue;
            }
            usort($branches, fn (int $a, int $b) => [mb_strtolower($maps[$a]->name), $a] <=> [mb_strtolower($maps[$b]->name), $b]);
            $b = $branches[0];
            $label = $maps[$b]->name.($b === $selected && $withSubmaps ? ' (this map)' : '');
            $out[$id] = ['key' => "map:{$b}", 'label' => $label, 'map_id' => $b, 'type' => null];
        }

        return $out;
    }

    /**
     * The map plus, when asked, every map below it. Read through the Map visibility scope, so a
     * restricted operator naming a map they can't see gets nothing back (an empty list), never
     * another map's outages.
     *
     * @return list<int>
     */
    private function mapAndDescendants(int $mapId, bool $withChildren): array
    {
        return MapTree::withDescendants($mapId, $withChildren);
    }
}
