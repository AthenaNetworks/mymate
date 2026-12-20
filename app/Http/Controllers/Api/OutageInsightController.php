<?php

namespace App\Http\Controllers\Api;

use App\Actions\Maps\GetMapAvailability;
use App\Enums\DeviceType;
use App\Http\Controllers\Concerns\FiltersOutages;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Outage;
use App\Support\DeviceReboots;
use App\Support\Intervals;
use App\Support\OutageKinds;
use App\Support\OutageWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The Outages page's other views of the same outages (the filters of OutageController, shared
 * through FiltersOutages, always with a `range`: outages that started in it, plus any still
 * ongoing, as the list counts them):
 *
 *  - summary(): the tiles - outages, devices, down now (and the longest), time to recover,
 *    downtime, most outages and reboots.
 *  - devices(): By device - one row per device with outages, with its figures and its strip for
 *    the range (GetMapAvailability::measure(), as the map report draws them). With `device_id`,
 *    one device: the page's device panel.
 *  - incidents(): Incidents - a device going down and everything under it (its parent chain) that
 *    went down while it was down, as one row; a flapping device's lone outages folded into one.
 *
 * A device counts as flapping with `flap` or more outages in the view (the page's setting,
 * default FLAP). Parent down here is per outage: it started while something up the device's parent
 * chain was down (OutageKinds reads ancestors fleet-wide; only their timing is used).
 */
class OutageInsightController extends Controller
{
    use FiltersOutages;

    private const FLAP = 5;

    /** Incidents: a device's outage joins its ancestor's if it started up to this long before it. */
    public const INCIDENT_GRACE_S = 60;

    /** Incidents: the most outages read for grouping (the oldest beyond it are left out). */
    private const INCIDENT_ROWS = 20000;

    /** Incidents: the most members listed under one. */
    private const INCIDENT_MEMBERS = 100;

    private const DEVICE_SORTS = ['outages', 'downtime', 'longest', 'last', 'uptime', 'name'];

    public function summary(Request $request): JsonResponse
    {
        $v = $this->validated($request, $this->rules());
        [$window, $now, $from, $to] = $this->times($v);
        $flap = (int) ($v['flap'] ?? self::FLAP);

        $rows = $this->inRange($v, $window)->toBase()->get(['id', 'device_id', 'started_at', 'ended_at', 'duration_s']);
        $outages = $this->spansOf($rows, $now);

        $perDevice = [];
        $spans = [];
        $recover = [];
        $downNow = [];
        $pausedDown = [];
        foreach ($outages as $o) {
            $perDevice[$o['device_id']] = ($perDevice[$o['device_id']] ?? 0) + 1;
            $s = max($o['start'], $from);
            $e = min($o['end'], $to);
            if ($e > $s) {
                $spans[$o['device_id']][] = [$s, $e];
            }
            if ($o['open']) {
                $downNow[$o['device_id']] = min($downNow[$o['device_id']] ?? PHP_INT_MAX, $o['start']);
            } elseif ($o['paused']) {
                $pausedDown[$o['device_id']] = true;
            } else {
                $recover[] = $o['end'] - $o['start'];
            }
        }
        $downtime = 0;
        foreach ($spans as $list) {
            $downtime += Intervals::length(Intervals::union($list));
        }
        sort($recover);

        arsort($perDevice);
        $mostId = array_key_first($perDevice);
        asort($downNow);
        $longestId = array_key_first($downNow);
        $names = $this->namesOf(array_values(array_filter([$mostId, $longestId], fn ($id) => $id !== null)));

        $reboots = DeviceReboots::hinted($this->candidateDevices($v), $from, $to, $now);
        $boots = array_merge([], ...array_values($reboots));

        return response()->json(['data' => [
            'range' => $v['range'],
            'outages' => count($outages),
            'devices' => count($perDevice),
            'parent_down' => count(array_filter($this->parentDown($outages, $now))),
            'down_now' => count($downNow),
            'paused_down' => count($pausedDown),
            'longest_down' => $longestId === null ? null : [
                'device_id' => $longestId,
                'name' => $names[$longestId] ?? "#{$longestId}",
                'started_at' => self::iso($downNow[$longestId]),
                'down_s' => $now - $downNow[$longestId],
            ],
            'recover_median_s' => self::percentile($recover, 0.5),
            'recover_p90_s' => self::percentile($recover, 0.9),
            'downtime_s' => $downtime,
            'most' => $mostId === null ? null : [
                'device_id' => $mostId,
                'name' => $names[$mostId] ?? "#{$mostId}",
                'outages' => $perDevice[$mostId],
                'flapping' => $perDevice[$mostId] >= $flap,
            ],
            'flapping' => count(array_filter($perDevice, fn (int $n) => $n >= $flap)),
            'reboots' => count($boots),
            'reboots_silent' => count(array_filter($boots, fn (array $b) => $b['hint'] === DeviceReboots::SILENT)),
        ]]);
    }

    /**
     * By device. Sorted by `sort` (outages, downtime, longest, last, uptime, name) and `dir`, paged
     * with `per_page` / `offset`. Each row is a map-report device row (strip, uptime, downtime,
     * outages, reboots: over the whole range, whatever the filters) plus the figures of the
     * outages in this view that overlap the range (one that began before it counts, at its full
     * length): `view_outages`, `longest_s`, `last_started_at`, `flapping`; its maps, and its parent
     * device when the viewer can see it.
     */
    public function devices(Request $request): JsonResponse
    {
        $v = $this->validated($request, [
            ...$this->rules(),
            'device_id' => ['sometimes', 'integer'],
            'sort' => ['sometimes', 'string', Rule::in(self::DEVICE_SORTS)],
            'dir' => ['sometimes', 'string', Rule::in(['asc', 'desc'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'offset' => ['sometimes', 'integer', 'min:0'],
        ]);
        [$window, $now, $from, $to] = $this->times($v);
        $flap = (int) ($v['flap'] ?? self::FLAP);

        // Every outage that overlaps the range, as the downtime and uptime beside them are measured:
        // one that started before the range and ran into it counts, with its full length.
        $query = $this->overlapping($v, $window);
        if (isset($v['device_id'])) {
            $query->where('device_id', (int) $v['device_id']);
        }
        $figures = [];
        foreach ($this->spansOf($query->toBase()->get(['id', 'device_id', 'started_at', 'ended_at']), $now) as $o) {
            if ($o['end'] <= $from) {
                continue; // open on a device paused before the range: it stopped before the range began
            }
            $id = $o['device_id'];
            $f = $figures[$id] ?? ['n' => 0, 'longest' => 0, 'last' => 0];
            $figures[$id] = ['n' => $f['n'] + 1, 'longest' => max($f['longest'], $o['end'] - $o['start']), 'last' => max($f['last'], $o['start'])];
        }

        $w = $this->measureWindow($v['range'], $from, $to);
        $measure = new GetMapAvailability;
        $devices = Device::query()->whereIn('id', array_keys($figures))->get(GetMapAvailability::COLUMNS)->keyBy('id');
        $sort = $v['sort'] ?? 'outages';
        $dir = ($v['dir'] ?? ($sort === 'name' || $sort === 'uptime' ? 'asc' : 'desc')) === 'asc' ? 1 : -1;

        // Downtime and uptime come from measuring (without the strip) every device, the rest from
        // the figures; then only the page is measured in full.
        $quick = [];
        if ($sort === 'downtime' || $sort === 'uptime') {
            foreach ($measure->measure($devices->values(), $w, false)['rows'] as $r) {
                $quick[$r['id']] = $r;
            }
        }
        $key = function (int $id) use ($sort, $figures, $devices, $quick) {
            return match ($sort) {
                'downtime' => $quick[$id]['down_s'] ?? 0,
                'uptime' => $quick[$id]['uptime_pct'] ?? 101,
                'longest' => $figures[$id]['longest'],
                'last' => $figures[$id]['last'],
                'name' => mb_strtolower(self::shown($devices[$id] ?? null, $id)),
                default => $figures[$id]['n'],
            };
        };
        $ids = array_values(array_filter(array_keys($figures), fn (int $id) => $devices->has($id)));
        usort($ids, fn (int $a, int $b) => $dir * ($key($a) <=> $key($b))
            ?: $figures[$b]['n'] <=> $figures[$a]['n']
            ?: strcasecmp(self::shown($devices[$a], $a), self::shown($devices[$b], $b)));

        $page = array_slice($ids, (int) ($v['offset'] ?? 0), (int) ($v['per_page'] ?? 100));
        $rows = $measure->measure($devices->only($page)->values(), $w, true)['rows'];
        $byId = [];
        foreach ($rows as $r) {
            $byId[$r['id']] = $r;
        }
        $maps = $this->mapsOf($page);
        $parents = $this->parentsOf($devices->only($page)->pluck('parent_device_id', 'id')->all());

        $out = [];
        foreach ($page as $id) {
            $out[] = $byId[$id] + [
                'view_outages' => $figures[$id]['n'],
                'longest_s' => $figures[$id]['longest'],
                'last_started_at' => self::iso($figures[$id]['last']),
                'flapping' => $figures[$id]['n'] >= $flap,
                'maps' => $maps[$id] ?? [],
                'parent' => $parents[$id] ?? null,
            ];
        }

        return response()->json(['data' => [
            'range' => $v['range'],
            'from' => self::iso($from),
            'to' => self::iso($to),
            'bucket_count' => $w['buckets'],
            'total' => count($ids),
            'devices' => $out,
        ]]);
    }

    /**
     * Incidents, ongoing first then newest, paged with `per_page` / `offset`.
     *
     * An outage belongs to its device's nearest ancestor's outage that was down when it started
     * (or started up to INCIDENT_GRACE_S after it: the parent may be noticed later); an outage
     * with none heads an incident (`cascade` with members, else `single`). Then a device with
     * `flap` or more single incidents has them folded into one (`flapping`). Only outages in the
     * view take part: a parent the filter leaves out heads nothing.
     */
    public function incidents(Request $request): JsonResponse
    {
        $v = $this->validated($request, [
            ...$this->rules(),
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'offset' => ['sometimes', 'integer', 'min:0'],
        ]);
        [$window, $now] = $this->times($v);
        $flap = (int) ($v['flap'] ?? self::FLAP);

        $rows = $this->inRange($v, $window)
            ->orderByDesc('started_at')->orderByDesc('id')
            ->limit(self::INCIDENT_ROWS)
            ->toBase()->get(['id', 'device_id', 'started_at', 'ended_at', 'duration_s']);
        $outages = $this->spansOf($rows, $now);
        $parentOf = $this->parentDown($outages, $now);

        // Follow each outage up to the one heading it (a parent loop: the earliest heads).
        $rootOf = [];
        foreach (array_keys($outages) as $oid) {
            $seen = [];
            $cur = $oid;
            while (($parentOf[$cur] ?? null) !== null && ! isset($seen[$cur])) {
                $seen[$cur] = true;
                $cur = $parentOf[$cur];
            }
            if (isset($seen[$cur])) {
                $loop = array_keys($seen);
                usort($loop, fn ($a, $b) => $outages[$a]['start'] <=> $outages[$b]['start'] ?: $a <=> $b);
                $cur = $loop[0];
            }
            $rootOf[$oid] = $cur;
        }
        $groups = [];
        foreach ($rootOf as $oid => $root) {
            $groups[$root][] = $oid;
        }

        // Lone outages of a flapping device fold into one.
        $lone = [];
        foreach ($groups as $root => $members) {
            if (count($members) === 1) {
                $lone[$outages[$root]['device_id']][] = $root;
            }
        }
        $incidents = [];
        foreach ($groups as $root => $members) {
            $device = $outages[$root]['device_id'];
            if (count($members) === 1 && count($lone[$device]) >= $flap) {
                continue;
            }
            $incidents[] = ['kind' => count($members) > 1 ? 'cascade' : 'single', 'key' => "o{$root}", 'device_id' => $device, 'root' => $root, 'members' => $members];
        }
        foreach ($lone as $device => $roots) {
            if (count($roots) >= $flap) {
                $incidents[] = ['kind' => 'flapping', 'key' => "f{$device}", 'device_id' => $device, 'root' => null, 'members' => $roots];
            }
        }

        foreach ($incidents as &$inc) {
            $start = PHP_INT_MAX;
            $end = 0;
            $open = false;
            foreach ($inc['members'] as $oid) {
                $start = min($start, $outages[$oid]['start']);
                $end = max($end, $outages[$oid]['end']);
                $open = $open || $outages[$oid]['open'];
            }
            $inc += ['start' => $start, 'end' => $end, 'open' => $open];
        }
        unset($inc);
        usort($incidents, fn (array $a, array $b) => $b['open'] <=> $a['open'] ?: $b['start'] <=> $a['start'] ?: strcmp($a['key'], $b['key']));

        $total = count($incidents);
        $page = array_slice($incidents, (int) ($v['offset'] ?? 0), (int) ($v['per_page'] ?? 50));
        $deviceIds = [];
        foreach ($page as $inc) {
            foreach ($inc['members'] as $oid) {
                $deviceIds[$outages[$oid]['device_id']] = true;
            }
        }
        $deviceIds = array_keys($deviceIds);
        $devices = Device::query()->whereIn('id', $deviceIds)->get(['id', 'name', 'alias', 'device_type', 'mgmt_ip'])->keyBy('id');
        $maps = $this->mapsOf(array_values(array_unique(array_column($page, 'device_id'))));

        $out = [];
        foreach ($page as $inc) {
            $d = $devices[$inc['device_id']] ?? null;
            $others = array_values(array_filter($inc['members'], fn (int $oid) => $oid !== $inc['root']));
            usort($others, fn ($a, $b) => $outages[$a]['start'] <=> $outages[$b]['start'] ?: $a <=> $b);
            $memberDevices = array_unique(array_map(fn (int $oid) => $outages[$oid]['device_id'], $inc['members']));
            $out[] = [
                'key' => $inc['key'],
                'kind' => $inc['kind'],
                'device' => [
                    'id' => $inc['device_id'],
                    'name' => $d?->name,
                    'alias' => $d?->alias,
                    'device_type' => $d?->device_type instanceof DeviceType ? $d->device_type->value : (string) ($d?->device_type ?? 'unknown'),
                    'mgmt_ip' => $d?->mgmt_ip,
                ],
                'maps' => $maps[$inc['device_id']] ?? [],
                'outage_id' => $inc['root'],
                'started_at' => self::iso($inc['start']),
                'ended_at' => $inc['open'] ? null : self::iso($inc['end']),
                'ongoing' => $inc['open'],
                'duration_s' => ($inc['open'] ? $now : $inc['end']) - $inc['start'],
                'outages' => count($inc['members']),
                'devices' => count($memberDevices),
                'members' => array_map(function (int $oid) use ($outages, $devices) {
                    $o = $outages[$oid];
                    $md = $devices[$o['device_id']] ?? null;

                    return [
                        'outage_id' => $oid,
                        'device_id' => $o['device_id'],
                        'name' => $md?->name,
                        'alias' => $md?->alias,
                        'started_at' => self::iso($o['start']),
                        'ended_at' => $o['open'] ? null : self::iso($o['end']),
                        'duration_s' => $o['end'] - $o['start'],
                    ];
                }, array_slice($others, 0, self::INCIDENT_MEMBERS)),
                'more_members' => max(0, count($others) - self::INCIDENT_MEMBERS),
            ];
        }

        return response()->json(['data' => [
            'range' => $v['range'],
            'total' => $total,
            'outages' => count($outages),
            'incidents' => $out,
        ]]);
    }

    /** @return array<string, list<mixed>> */
    private function rules(): array
    {
        return [
            ...$this->filterRules(),
            'range' => ['required', 'string', Rule::in(array_keys(OutageWindow::RANGES))],
            'flap' => ['sometimes', 'integer', 'min:2', 'max:1000'],
        ];
    }

    /**
     * The window, now, and the stretch measured: the window's start to now (or its end, when past).
     *
     * @param  array<string, mixed>  $v
     * @return array{0: OutageWindow, 1: int, 2: int, 3: int}
     */
    private function times(array $v): array
    {
        $window = OutageWindow::for($v['range'], $v['tz'] ?? 'UTC');
        $now = CarbonImmutable::now()->getTimestamp();

        return [$window, $now, $window->from->getTimestamp(), min($window->to->getTimestamp(), $now)];
    }

    /**
     * The view's outages: those that started in the range, plus any still ongoing (as the list).
     *
     * @param  array<string, mixed>  $v
     * @return Builder<Outage>
     */
    private function inRange(array $v, OutageWindow $window): Builder
    {
        return $this->filtered($v)->where(fn (Builder $q) => $q->where('started_at', '>=', $window->from)->orWhereNull('ended_at'));
    }

    /**
     * The view's outages that overlap the range: started before its end, and ended after its start or not at all.
     *
     * @param  array<string, mixed>  $v
     * @return Builder<Outage>
     */
    private function overlapping(array $v, OutageWindow $window): Builder
    {
        return $this->filtered($v)
            ->where('started_at', '<', $window->to)
            ->where(fn (Builder $q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', $window->from));
    }

    /**
     * Outage rows as id => device, start, end (now while open) and open, in unix seconds. An outage
     * still open on a paused device ends at the pause and isn't open (`paused` says so).
     *
     * @param  iterable<\stdClass>  $rows
     * @return array<int, array{device_id: int, start: int, end: int, open: bool, paused: bool}>
     */
    private function spansOf(iterable $rows, int $now): array
    {
        $rows = collect($rows);
        $paused = $this->pausedOf($rows->whereNull('ended_at')->pluck('device_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $out = [];
        foreach ($rows as $row) {
            $start = CarbonImmutable::parse($row->started_at, 'UTC')->getTimestamp();
            $open = $row->ended_at === null;
            $end = $open ? max($start, $now) : CarbonImmutable::parse($row->ended_at, 'UTC')->getTimestamp();
            $wasPaused = $open && array_key_exists((int) $row->device_id, $paused);
            if ($wasPaused) {
                // Paused while down: it stops at the pause (now, when that wasn't recorded) and isn't ongoing.
                $end = max($start, min($now, $paused[(int) $row->device_id] ?? $now));
                $open = false;
            }
            $out[(int) $row->id] = [
                'device_id' => (int) $row->device_id,
                'start' => $start,
                'end' => $end,
                'open' => $open,
                'paused' => $wasPaused,
            ];
        }

        return $out;
    }

    /**
     * The paused devices among these (Device::displaysAsPaused): id => when they were paused, in
     * unix seconds (null when that wasn't recorded).
     *
     * @param  list<int>  $deviceIds
     * @return array<int, int|null>
     */
    private function pausedOf(array $deviceIds): array
    {
        if ($deviceIds === [] || Device::countsAsLive(false)) {
            return [];
        }
        $out = [];
        foreach (array_chunk($deviceIds, 1000) as $chunk) {
            foreach (Device::query()->toBase()->whereIn('id', $chunk)->where('monitored', false)->get(['id', 'paused_at']) as $d) {
                $out[(int) $d->id] = $d->paused_at !== null ? CarbonImmutable::parse($d->paused_at, 'UTC')->getTimestamp() : null;
            }
        }

        return $out;
    }

    /**
     * For each outage, the outage up its device's parent chain (nearest ancestor first) that was
     * down when it started, or started up to INCIDENT_GRACE_S after it; null when none. Only the
     * outages given take part.
     *
     * @param  array<int, array{device_id: int, start: int, end: int, open: bool}>  $outages
     * @return array<int, int|null>
     */
    private function parentDown(array $outages, int $now): array
    {
        $byDevice = [];
        foreach ($outages as $oid => $o) {
            $byDevice[$o['device_id']][] = $oid;
        }
        if ($byDevice === []) {
            return [];
        }
        $ancestors = OutageKinds::ancestorsOf(array_keys($byDevice));

        $out = [];
        foreach ($outages as $oid => $o) {
            $out[$oid] = null;
            foreach ($ancestors[$o['device_id']] ?? [] as $a) {
                foreach ($byDevice[$a] ?? [] as $pid) {
                    $p = $outages[$pid];
                    if ($p['start'] <= $o['start'] + self::INCIDENT_GRACE_S && $p['end'] >= $o['start']) {
                        $out[$oid] = $pid;
                        break 2;
                    }
                }
            }
        }

        return $out;
    }

    /**
     * The map report's measuring window for the range: its start to now, the retention floor, and
     * strip buckets for its length.
     *
     * @return array{range: string, from: int, to: int, kept_from: ?int, floor: int, retention_days: int, buckets: int}
     */
    private function measureWindow(string $range, int $from, int $to): array
    {
        $retentionDays = max(0, (int) config('mymate.outages.retention_days', 0));
        $keptFrom = $retentionDays > 0 ? $to - $retentionDays * 86400 : null;
        $span = OutageWindow::RANGES[$range][0];
        $buckets = match (true) {
            $span <= 3600 => 60,
            $span <= 14400 => $span / 150,
            $span <= 21600 => 72,
            $span <= 86400 => 144,
            $span <= 604800 => 168,
            default => 180,
        };

        return [
            'range' => $range,
            'from' => $from,
            'to' => max($from + 1, $to),
            'kept_from' => $keptFrom,
            'floor' => $keptFrom !== null ? max($from, $keptFrom) : $from,
            'retention_days' => $retentionDays,
            'buckets' => (int) $buckets,
        ];
    }

    /**
     * Each device's maps the viewer can open, by name.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<array{id: int, name: string}>>
     */
    private function mapsOf(array $deviceIds): array
    {
        $out = [];
        $positions = DeviceMapPosition::query()->whereIn('device_id', $deviceIds)->with('map:id,name')->get(['device_id', 'map_id']);
        foreach ($positions as $p) {
            if ($p->map !== null) {
                $out[(int) $p->device_id][(int) $p->map->id] = ['id' => (int) $p->map->id, 'name' => (string) $p->map->name];
            }
        }

        return array_map(function (array $maps) {
            $list = array_values($maps);
            usort($list, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

            return $list;
        }, $out);
    }

    /**
     * Each device's parent, when there is one and the viewer can see it.
     *
     * @param  array<int, int|null>  $parentOf
     * @return array<int, array{id: int, name: string}>
     */
    private function parentsOf(array $parentOf): array
    {
        $ids = array_values(array_unique(array_filter($parentOf)));
        $parents = Device::query()->whereIn('id', $ids)->get(['id', 'name', 'alias'])->keyBy('id');
        $out = [];
        foreach ($parentOf as $id => $pid) {
            if ($pid !== null && $parents->has($pid)) {
                $out[(int) $id] = ['id' => (int) $pid, 'name' => self::shown($parents[$pid], (int) $pid)];
            }
        }

        return $out;
    }

    /**
     * Device names as the app shows them (alias, else hostname), for those the viewer can see.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    private function namesOf(array $ids): array
    {
        return Device::query()->whereIn('id', $ids)->get(['id', 'name', 'alias'])
            ->mapWithKeys(fn (Device $d) => [(int) $d->id => self::shown($d, (int) $d->id)])->all();
    }

    private static function shown(?Device $d, int $id): string
    {
        if ($d === null) {
            return "#{$id}";
        }

        return trim((string) $d->alias) !== '' ? trim((string) $d->alias) : (string) $d->name;
    }

    /** @param  list<int>  $sorted */
    private static function percentile(array $sorted, float $p): ?int
    {
        if ($sorted === []) {
            return null;
        }
        $i = ($p * (count($sorted) - 1));
        $lo = (int) floor($i);
        $hi = (int) ceil($i);

        return (int) round($sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($i - $lo));
    }

    private static function iso(int $ts): string
    {
        return CarbonImmutable::createFromTimestamp($ts, 'UTC')->toIso8601ZuluString();
    }
}
