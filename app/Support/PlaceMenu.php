<?php

namespace App\Support;

use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Site;
use Illuminate\Support\Collection;

/**
 * The places a page can be pointed at, each with how many of the given devices are there and how
 * many of those are down now. Places with none are left out.
 */
final class PlaceMenu
{
    /** What the device rows need. */
    public const COLUMNS = ['id', 'site_id', 'status', 'monitored'];

    /** @param  Collection<int, object>  $devices  plain rows with COLUMNS, keyed by id */
    public function __construct(private readonly Collection $devices) {}

    /**
     * @param  iterable<object>  $rows
     * @return array{count: int, down: int}
     */
    public function count(iterable $rows): array
    {
        $rows = collect($rows);

        return ['count' => $rows->count(), 'down' => $rows->filter(fn (object $d) => self::isDown($d))->count()];
    }

    /** Down now: a paused device's last status doesn't count. */
    public static function isDown(object $d): bool
    {
        return (string) ($d->status->value ?? $d->status) === 'down' && Device::countsAsLive((bool) $d->monitored);
    }

    /**
     * Maps in the sidebar's order, each counting the devices on it and on the maps under it.
     *
     * @param  bool  $ownFirst  count a map's own devices alone where it has any
     * @return list<array{id: int, name: string, parent_map_id: ?int, count: int, down: int}>
     */
    public function maps(bool $ownFirst = false): array
    {
        $maps = Map::query()->orderBy('position')->orderBy('name')->get(['id', 'name', 'parent_map_id']);
        $own = [];
        foreach (DeviceMapPosition::query()->distinct()->toBase()->get(['map_id', 'device_id']) as $p) {
            if (isset($this->devices[$p->device_id])) {
                $own[(int) $p->map_id][(int) $p->device_id] = $this->devices[$p->device_id];
            }
        }
        $under = $maps->groupBy('parent_map_id');
        $all = function (int $id, array $seen = []) use (&$all, $under, $own): array {
            $rows = $own[$id] ?? [];
            foreach (isset($seen[$id]) ? [] : $under[$id] ?? [] as $child) {
                $rows += $all((int) $child->id, $seen + [$id => true]);
            }

            return $rows;
        };

        $out = [];
        foreach ($maps as $m) {
            $rows = $ownFirst && isset($own[$m->id]) ? $own[$m->id] : $all((int) $m->id);
            if ($rows !== []) {
                $out[] = ['id' => (int) $m->id, 'name' => $m->name, 'parent_map_id' => $m->parent_map_id] + $this->count($rows);
            }
        }

        return $out;
    }

    /**
     * Sites by name, or null for a restricted operator: a site's name and counts cover devices
     * beyond their maps.
     *
     * @return list<array{id: int, name: string, kind: string, kind_label: string, count: int, down: int}>|null
     */
    public function sites(): ?array
    {
        if (Visibility::restrictedUser() !== null) {
            return null;
        }
        $labels = SiteKindLabels::all();
        $at = $this->devices->whereNotNull('site_id')->groupBy('site_id');

        return Site::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'kind'])
            ->filter(fn (Site $s) => isset($at[$s->id]))
            ->map(function (Site $s) use ($labels, $at) {
                $kind = SiteKindLabels::key($s->kind);

                return ['id' => (int) $s->id, 'name' => $s->name, 'kind' => $kind, 'kind_label' => $labels[$kind] ?? $kind] + $this->count($at[$s->id]);
            })->values()->all();
    }
}
