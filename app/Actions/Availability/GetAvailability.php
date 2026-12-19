<?php

namespace App\Actions\Availability;

use App\Actions\Maps\GetMapAvailability;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Support\DeviceReboots;
use App\Support\DeviceScope;
use Carbon\CarbonImmutable;

/**
 * The Availability page (GET /api/availability): every map's uptime over one range at a glance.
 *
 * Each device is measured as the map availability report measures it (GetMapAvailability::measure:
 * overlapping outages once, open ones to now, parent down worked out from the parent chain,
 * maintenance left out, measured from when it was added), then the devices are gathered per map.
 * Every visible map gets two figures:
 *  - `own`: the devices placed on the map itself (the page's "Separate" sub-maps view);
 *  - `rolled`: those plus every device on the maps below it, each counted once ("Rolled up").
 * A device on several maps counts in each of them, and once in the page's summary.
 *
 * Per map: device counts, the average of its monitored devices' uptime (as the map report), total
 * downtime, outages, how many are down now (a paused device isn't: `paused` counts those), and the lane: for each slice of the range (the map
 * report's bucket count) how many devices were down in it and how many of the rest were parent
 * down, with the first few of them by name. The page draws that as a share of the map's monitored
 * devices, so a whole-map outage stands full height whatever the map's size.
 *
 * Reboots: per map, how many its monitored devices rebooted and, for each slice with any, how
 * many, how many no outage explains (`silent`) and how many fell in maintenance, with the first
 * few of them by name. Only reboots the poller recorded (DeviceReboots: uptime polling, so
 * ping-only devices have none); the worked-out last boot the map report adds is left out here.
 *
 * An optional scope (the alert include / except shape) decides which devices count. It's applied
 * to the devices this viewer can see (the Device and Map visibility scopes), so it only narrows.
 */
class GetAvailability
{
    /** Device ids kept per slice for the hover card. */
    public const NAMES_PER_SLICE = 4;

    public function __construct(private readonly GetMapAvailability $maps) {}

    /**
     * @param  array<string, mixed>|null  $scope
     * @return array<string, mixed>
     */
    public function __invoke(string $range, ?array $scope, ?CarbonImmutable $now = null): array
    {
        $w = GetMapAvailability::window($range, $now);

        $maps = Map::query()->orderBy('position')->orderBy('name')->get(['id', 'name', 'parent_map_id', 'position']);
        $visible = Device::query()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $ids = DeviceScope::filter($visible, $scope);

        $devices = collect();
        foreach (array_chunk($ids, 1000) as $chunk) {
            $devices = $devices->concat(Device::query()->whereIntegerInRaw('id', $chunk)->get(GetMapAvailability::COLUMNS));
        }
        $measured = $this->maps->measure($devices, $w, false);
        $rows = [];
        foreach ($measured['rows'] as $row) {
            $rows[$row['id']] = $row;
        }

        // Which slices each device was down in, and parent down in (but not down by itself).
        $size = ($w['to'] - $w['from']) / $w['buckets'];
        $slices = [];
        foreach ($measured['spans'] as $id => $spans) {
            $own = $this->slicesOf($spans['own'], $w['from'], $size, $w['buckets']);
            $parent = array_diff_key($this->slicesOf($spans['parent'], $w['from'], $size, $w['buckets']), $own);
            if ($own !== [] || $parent !== []) {
                $slices[$id] = ['own' => $own, 'parent' => $parent];
            }
        }

        // Each device's recorded reboots by slice: [reboots, of them silent, of them in maintenance].
        $bootSlices = [];
        $bootTotals = [0, 0];
        $monitored = array_keys(array_filter($rows, fn (array $r) => $r['monitored']));
        foreach (DeviceReboots::hinted($monitored, $w['from'], $w['to'], $w['to']) as $id => $list) {
            foreach ($list as $b) {
                $i = min($w['buckets'] - 1, max(0, (int) floor(($b['ts'] - $w['from']) / $size)));
                $silent = $b['hint'] === DeviceReboots::SILENT ? 1 : 0;
                $c = $bootSlices[$id][$i] ?? [0, 0, 0];
                $bootSlices[$id][$i] = [$c[0] + 1, $c[1] + $silent, $c[2] + ($b['hint'] === DeviceReboots::MAINTENANCE ? 1 : 0)];
                $bootTotals = [$bootTotals[0] + 1, $bootTotals[1] + $silent];
            }
        }

        // The devices on each visible map, and the maps below each one.
        $mapIds = $maps->pluck('id')->map(fn ($id) => (int) $id)->all();
        $onMap = array_fill_keys($mapIds, []);
        foreach (array_chunk(array_keys($rows), 1000) as $chunk) {
            foreach (DeviceMapPosition::query()->whereIntegerInRaw('device_id', $chunk)->get(['device_id', 'map_id']) as $p) {
                if (array_key_exists((int) $p->map_id, $onMap)) {
                    $onMap[(int) $p->map_id][(int) $p->device_id] = true;
                }
            }
        }
        $parentOf = [];
        $children = [];
        foreach ($maps as $m) {
            // A parent this viewer can't see makes the map a top-level one for them.
            $parent = $m->parent_map_id !== null && array_key_exists((int) $m->parent_map_id, $onMap) ? (int) $m->parent_map_id : null;
            $parentOf[(int) $m->id] = $parent;
            if ($parent !== null) {
                $children[$parent][] = (int) $m->id;
            }
        }

        $names = [];
        $out = [];
        foreach ($maps as $m) {
            $id = (int) $m->id;
            $own = array_keys($onMap[$id]);
            $rolledSet = [];
            foreach ($this->withDescendants($id, $children) as $mid) {
                $rolledSet += $onMap[$mid];
            }
            $out[] = [
                'id' => $id,
                'name' => $m->name,
                'parent_id' => $parentOf[$id],
                'position' => (int) $m->position,
                'has_children' => isset($children[$id]),
                'own' => $this->figures($own, $rows, $slices, $bootSlices, $names),
                'rolled' => isset($children[$id]) ? $this->figures(array_keys($rolledSet), $rows, $slices, $bootSlices, $names) : null,
            ];
        }

        $nameOf = [];
        foreach (array_keys($names) as $id) {
            $nameOf[$id] = $rows[$id]['alias'] ?: $rows[$id]['name'];
        }

        return [
            'range' => $w['range'],
            'from' => self::iso($w['from']),
            'to' => self::iso($w['to']),
            'kept_from' => $w['kept_from'] !== null && $w['kept_from'] > $w['from'] ? self::iso($w['kept_from']) : null,
            'retention_days' => $w['retention_days'],
            'bucket_count' => $w['buckets'],
            'filtered' => $scope !== null,
            'visible_devices' => count($visible),
            // The map report's summary counts reboots from its detailed rows, which this page skips.
            'summary' => array_replace(GetMapAvailability::summary(array_values($rows), $measured['all_down'], $w), ['reboots' => $bootTotals[0]])
                + ['reboots_silent' => $bootTotals[1], 'on_no_map' => count(array_diff_key($rows, array_replace([], ...array_values($onMap))))],
            'maps' => $out,
            'names' => (object) $nameOf,
        ];
    }

    /**
     * One map's figures over these devices.
     *
     * @param  list<int>  $ids
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array{own: array<int, true>, parent: array<int, true>}>  $slices
     * @param  array<int, array<int, array{0: int, 1: int, 2: int}>>  $bootSlices
     * @param  array<int, true>  $names  ids named in any slice (filled in)
     * @return array<string, mixed>
     */
    private function figures(array $ids, array $rows, array $slices, array $bootSlices, array &$names): array
    {
        sort($ids);
        $monitored = 0;
        $withDowntime = 0;
        $downS = 0;
        $outages = 0;
        $parentOutages = 0;
        $downNow = 0;
        $paused = 0;
        $uptimes = [];
        $down = [];
        $parent = [];
        $who = [];
        $boots = [];
        $bootWho = [];
        foreach ($ids as $id) {
            foreach ($bootSlices[$id] ?? [] as $i => [$n, $silent, $maint]) {
                $b = $boots[$i] ?? [0, 0, 0];
                $boots[$i] = [$b[0] + $n, $b[1] + $silent, $b[2] + $maint];
                if (count($bootWho[$i] ?? []) < self::NAMES_PER_SLICE) {
                    $bootWho[$i][] = $id;
                }
            }
            $r = $rows[$id];
            if ($r['monitored']) {
                $monitored++;
            }
            if ($r['uptime_pct'] !== null) {
                $uptimes[] = $r['uptime_pct'];
            }
            $withDowntime += $r['down_s'] > 0 ? 1 : 0;
            $downS += $r['down_s'];
            $outages += $r['outage_count'];
            $parentOutages += $r['parent_count'];
            $downNow += $r['down_now'] ? 1 : 0;
            $paused += ($r['paused'] ?? false) ? 1 : 0;
            foreach (array_keys($slices[$id]['own'] ?? []) as $i) {
                $down[$i] = ($down[$i] ?? 0) + 1;
                if (count($who[$i] ?? []) < self::NAMES_PER_SLICE) {
                    $who[$i][] = $id;
                }
            }
            foreach (array_keys($slices[$id]['parent'] ?? []) as $i) {
                $parent[$i] = ($parent[$i] ?? 0) + 1;
                if (count($who[$i] ?? []) < self::NAMES_PER_SLICE) {
                    $who[$i][] = $id;
                }
            }
        }

        $cells = [];
        $touched = array_keys($down + $parent);
        sort($touched);
        foreach ($touched as $i) {
            $cells[] = [$i, $down[$i] ?? 0, $parent[$i] ?? 0, $who[$i] ?? []];
            foreach ($who[$i] ?? [] as $id) {
                $names[$id] = true;
            }
        }

        ksort($boots);
        $rebootCells = [];
        foreach ($boots as $i => [$n, $silent, $maint]) {
            $rebootCells[] = [$i, $n, $silent, $maint, $bootWho[$i]];
            foreach ($bootWho[$i] as $id) {
                $names[$id] = true;
            }
        }

        return [
            'devices' => count($ids),
            'monitored' => $monitored,
            'with_downtime' => $withDowntime,
            'uptime_pct' => $uptimes !== [] ? round(array_sum($uptimes) / count($uptimes), 2) : null,
            'down_s' => $downS,
            'outages' => $outages,
            'parent_outages' => $parentOutages,
            'down_now' => $downNow,
            'paused' => $paused,
            'cells' => $cells,
            'reboots' => array_sum(array_column($rebootCells, 1)),
            'reboots_silent' => array_sum(array_column($rebootCells, 2)),
            'reboot_cells' => $rebootCells,
        ];
    }

    /**
     * The slices [index => true] a set of spans touches.
     *
     * @param  list<array{0: int, 1: int}>  $spans
     * @return array<int, true>
     */
    private function slicesOf(array $spans, int $from, float $size, int $count): array
    {
        $out = [];
        foreach ($spans as [$s, $e]) {
            if ($e <= $s) {
                continue;
            }
            $first = max(0, (int) floor(($s - $from) / $size));
            $last = min($count - 1, (int) floor(($e - 1 - $from) / $size));
            for ($i = $first; $i <= $last; $i++) {
                $out[$i] = true;
            }
        }

        return $out;
    }

    /**
     * A map and every map below it (cycle-guarded).
     *
     * @param  array<int, list<int>>  $children
     * @return list<int>
     */
    private function withDescendants(int $id, array $children): array
    {
        $seen = [];
        $queue = [$id];
        while ($queue !== []) {
            $cur = array_shift($queue);
            if (isset($seen[$cur])) {
                continue;
            }
            $seen[$cur] = true;
            array_push($queue, ...($children[$cur] ?? []));
        }

        return array_keys($seen);
    }

    private static function iso(int $ts): string
    {
        return CarbonImmutable::createFromTimestamp($ts, 'UTC')->toIso8601ZuluString();
    }
}
