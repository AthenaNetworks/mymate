<?php

namespace App\Http\Controllers\Api;

use App\Enums\DeviceType;
use App\Http\Controllers\Controller;
use App\Http\Resources\OutageResource;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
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
 *  - `min_duration` seconds: hide resolved outages shorter than this (ongoing ones always show)
 *  - `range` (a preset in OutageWindow, read on the viewer's clock `tz`): outages that started
 *    in it, plus any still ongoing. `from` + `to` instead narrow it to one histogram bar: only
 *    outages that started in that window. With neither, there's no time limit (the nav badge).
 *
 * The histogram counts, per bar of the range, how many distinct devices went down, split by the
 * map branch they're on or by device type (see histogram()), types in network order. The lanes count, for the same groups,
 * how many devices were down in each quarter of a bar (see lanes()).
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

    /** Device type groups are listed in this order: upstream first, then down the network. */
    private const TYPE_ORDER = ['internet' => 0, 'router' => 1, 'switch' => 2, 'ap' => 3, 'server' => 4, 'unknown' => 5];

    private const TYPE_LABELS = [
        'router' => 'Router', 'switch' => 'Switch', 'ap' => 'Access point',
        'server' => 'Server', 'internet' => 'Internet', 'unknown' => 'Unknown',
    ];

    public function index(Request $request): AnonymousResourceCollection
    {
        $v = $request->validate([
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
        $v = $request->validate([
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
        $groupOf = $this->groupsOf($deviceIds, $groupBy, $v, $request);
        [$named, $groups] = $this->rankGroups($deviceIds, $groupOf);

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
            'buckets' => array_map(fn (int $i) => [
                'start' => $window->bucketStart($i)->toIso8601ZuluString(),
                'end' => $window->bucketStart($i + 1)->toIso8601ZuluString(),
                'total' => array_sum($counts[$i]),
                'counts' => (object) $counts[$i],
            ], range(0, $window->buckets - 1)),
        ]]);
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
     */
    public function lanes(Request $request): JsonResponse
    {
        $v = $request->validate($this->laneRules());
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
            $groupOf = $this->groupsOf($deviceIds, $groupBy, $v, $request);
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
                foreach ($this->groupsOf(array_values(array_unique([...$all, ...$deviceIds])), $groupBy, $v, $request) as $g) {
                    $key = isset($named[$g['key']]) ? $g['key'] : 'other';
                    $size[$key] = ($size[$key] ?? 0) + 1;
                }
            }
        }

        // Per lane, per slice: how many were down, a few of them (names sorted, for the tooltip),
        // and how many of them were parent down (always 0 on the Kind lanes, which split it out).
        $names = Device::query()->whereIn('id', $deviceIds)->get(['id', 'name', 'alias'])
            ->mapWithKeys(fn (Device $d) => [(int) $d->id => trim((string) $d->alias) !== '' ? trim((string) $d->alias) : (string) $d->name])
            ->all();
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

        $iso = fn (int $t): string => CarbonImmutable::createFromTimestamp($t, 'UTC')->toIso8601ZuluString();

        return response()->json(['data' => [
            'range' => $v['range'],
            'group_by' => $groupBy,
            'from' => $window->from->toIso8601ZuluString(),
            'to' => $window->to->toIso8601ZuluString(),
            'now' => $iso($now),
            'bucket_s' => $window->bucketSeconds,
            'edges' => array_map($iso, $edges),
            'lanes' => array_values(array_map(fn (array $g) => $g + [
                'size' => max($size[$g['key']] ?? 0, $g['devices']),
                'peak' => $peak[$g['key']] ?? 0,
                'cells' => $cells[$g['key']] ?? [],
            ], $groups)),
            'names' => (object) $sampled,
        ]]);
    }

    /**
     * The devices of one lane (GET /api/outages/lanes/devices, `lane` = a lane's key), for the
     * Lanes view's opened lane: the LANE_DEVICES with the most downtime in the range, each with
     * its downtime split by kind ([start, end, kind] in ISO, kind down / parent / maintenance), and
     * how many devices the lane has in all. Same filters and grouping as lanes().
     */
    public function laneDevices(Request $request): JsonResponse
    {
        $v = $request->validate([...$this->laneRules(), 'lane' => ['required', 'string', 'max:64']]);
        [, $groupBy, , , $spans, $kinds] = $this->laneDowntime($v);
        $lane = $v['lane'];

        if ($groupBy === 'kind') {
            $kind = str_starts_with($lane, 'kind:') ? substr($lane, 5) : '';
            $members = array_keys(array_filter($kinds, fn (array $split) => ($split[$kind] ?? []) !== []));
        } else {
            $deviceIds = array_keys($spans);
            $groupOf = $this->groupsOf($deviceIds, $groupBy, $v, $request);
            [$named] = $this->rankGroups($deviceIds, $groupOf);
            $members = array_values(array_filter($deviceIds, fn (int $id) => (isset($named[$groupOf[$id]['key']]) ? $groupOf[$id]['key'] : 'other') === $lane));
        }

        $downS = [];
        foreach ($members as $id) {
            $downS[$id] = $groupBy === 'kind' ? Intervals::length($kinds[$id][$kind]) : Intervals::length($spans[$id]);
        }
        $devices = Device::query()->whereIn('id', $members)->get(['id', 'name', 'alias', 'device_type'])->keyBy('id');
        uasort($downS, fn (int $a, int $b) => $b <=> $a);
        $top = array_slice(array_keys($downS), 0, self::LANE_DEVICES);
        usort($top, fn (int $a, int $b) => [-$downS[$a], mb_strtolower((string) ($devices[$a]->name ?? '')), $a] <=> [-$downS[$b], mb_strtolower((string) ($devices[$b]->name ?? '')), $b]);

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
            ];
        }

        return response()->json(['data' => ['lane' => $lane, 'total' => count($members), 'devices' => $rows]]);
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
    private function groupsOf(array $deviceIds, string $groupBy, array $v, Request $request): array
    {
        return $groupBy === 'type'
            ? $this->typeGroups($deviceIds)
            : $this->mapGroups($deviceIds, isset($v['map_id']) ? (int) $v['map_id'] : null, $request->boolean('submaps', true));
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
     * Every device the page's map and device-type filters let in (whether or not it had an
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

        $minDuration = (int) ($v['min_duration'] ?? 0);
        if ($minDuration > 0) {
            // Ongoing outages always show - they haven't had the chance to be short yet.
            $query->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('duration_s', '>=', $minDuration));
        }

        return $query;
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
