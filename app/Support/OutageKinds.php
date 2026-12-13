<?php

namespace App\Support;

use App\Models\Device;
use App\Models\MaintenanceWindow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Splits a device's downtime into the kinds the availability views draw apart:
 *
 *  - parent down: while a device up its parent chain (parent_device_id, as set today) was also
 *    down. Outages don't record a cause for this, so it's worked out from the ancestors' outages.
 *  - maintenance: inside an enabled maintenance window that covers the device (by its scope).
 *  - down: the rest.
 *
 * Maintenance wins over parent down, so each moment is one kind. Ancestors and their outages are
 * read fleet-wide (as alert suppression does): they decide the split, but nothing about them is
 * shown. Times are unix seconds, spans [start, end) as in Intervals.
 */
final class OutageKinds
{
    public const DOWN = 'down';

    public const PARENT = 'parent';

    public const MAINTENANCE = 'maintenance';

    /**
     * Each device's ancestors up the parent chain, nearest first (cycle-guarded).
     *
     * @param  array<int, int|null>  $parentOf  device id => parent id, for the devices wanted
     * @return array<int, list<int>>
     */
    public static function ancestors(array $parentOf): array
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
     * Ancestors for these devices, reading their parents too.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<int>>
     */
    public static function ancestorsOf(array $deviceIds): array
    {
        $parentOf = [];
        foreach (array_chunk($deviceIds, 1000) as $chunk) {
            $parentOf += Device::withoutGlobalScopes()->whereIn('id', $chunk)->pluck('parent_device_id', 'id')->all();
        }
        foreach ($deviceIds as $id) {
            $parentOf[$id] ??= null;
        }

        return self::ancestors($parentOf);
    }

    /**
     * Outage spans per device in [from, to), overlapping ones merged, an open one running to $now.
     * Every outage, whatever filters a page has: these decide parent down.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<array{0: int, 1: int}>>
     */
    public static function outageSpans(array $deviceIds, int $from, int $to, int $now): array
    {
        $out = [];
        foreach (array_chunk($deviceIds, 1000) as $chunk) {
            $rows = DB::table('outages')
                ->whereIn('device_id', $chunk)
                ->where('started_at', '<', CarbonImmutable::createFromTimestamp($to, 'UTC'))
                ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', CarbonImmutable::createFromTimestamp($from, 'UTC')))
                ->get(['device_id', 'started_at', 'ended_at']);
            foreach ($rows as $o) {
                $s = max(CarbonImmutable::parse($o->started_at, 'UTC')->getTimestamp(), $from);
                $e = min($o->ended_at !== null ? CarbonImmutable::parse($o->ended_at, 'UTC')->getTimestamp() : $now, $to);
                if ($e > $s) {
                    $out[(int) $o->device_id][] = [$s, $e];
                }
            }
        }

        return array_map(fn (array $spans) => Intervals::union($spans), $out);
    }

    /**
     * Enabled maintenance windows overlapping [from, to), per device they cover.
     *
     * @param  list<int>  $deviceIds
     * @return array<int, list<array{0: int, 1: int}>>
     */
    public static function maintenance(array $deviceIds, int $from, int $to): array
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
     * One device's downtime split by kind.
     *
     * @param  list<array{0: int, 1: int}>  $mine  its outage spans (merged)
     * @param  list<array{0: int, 1: int}>  $upstream  its ancestors' outage spans (merged)
     * @param  list<array{0: int, 1: int}>  $maint  its maintenance windows (merged)
     * @return array{down: list<array{0: int, 1: int}>, parent: list<array{0: int, 1: int}>, maintenance: list<array{0: int, 1: int}>}
     */
    public static function split(array $mine, array $upstream, array $maint): array
    {
        return [
            self::DOWN => Intervals::subtract(Intervals::subtract($mine, $upstream), $maint),
            self::PARENT => Intervals::subtract(Intervals::intersect($mine, $upstream), $maint),
            self::MAINTENANCE => Intervals::intersect($mine, $maint),
        ];
    }
}
