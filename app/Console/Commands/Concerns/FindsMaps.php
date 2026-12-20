<?php

namespace App\Console\Commands\Concerns;

use App\Models\Map;

/**
 * --map (repeatable, id or name) and --include-submaps for commands that pick devices by the maps
 * they're placed on (mymate:outages:prune-resolved, mymate:devices:reset-history). Uses the
 * command's listOption() (PrunesResolved).
 */
trait FindsMaps
{
    /** @return list<int>|null|false */
    private function resolveMaps(array &$filters): array|null|false
    {
        $needles = $this->listOption('map');
        $withSubmaps = (bool) $this->option('include-submaps');
        if ($needles === []) {
            if ($withSubmaps) {
                $this->error('--include-submaps only works with --map.');

                return false;
            }

            return null;
        }

        $ids = [];
        $labels = [];
        foreach ($needles as $needle) {
            $map = $this->findMap($needle);
            if ($map === null) {
                return false;
            }
            $ids[] = $map->id;
            $labels[] = "{$map->name} (#{$map->id})";
        }
        if ($withSubmaps) {
            $ids = $this->withDescendants($ids);
        }
        $filters[] = 'map: '.implode(', ', $labels).($withSubmaps ? ' and sub-maps' : '');

        return array_values(array_unique($ids));
    }

    /** A map by id, else exact name (any case), else a unique partial name. */
    private function findMap(string $needle): ?Map
    {
        $maps = Map::query();
        $map = ctype_digit($needle) ? (clone $maps)->find((int) $needle) : null;
        if ($map !== null) {
            return $map;
        }
        $matches = (clone $maps)->whereRaw('lower(name) = ?', [mb_strtolower($needle)])->get();
        if ($matches->isEmpty()) {
            $matches = (clone $maps)->where('name', 'ilike', '%'.addcslashes($needle, '%_\\').'%')->orderBy('name')->limit(20)->get();
        }
        if ($matches->count() === 1) {
            return $matches->first();
        }
        if ($matches->isEmpty()) {
            $this->error("No map matches \"{$needle}\".");
        } else {
            $this->error("\"{$needle}\" matches several maps - use the id:");
            $this->table(['Id', 'Name'], $matches->map(fn (Map $m) => [$m->id, $m->name])->all());
        }

        return null;
    }

    /**
     * @param  list<int>  $ids
     * @return list<int> the maps and every map below them
     */
    private function withDescendants(array $ids): array
    {
        $children = [];
        foreach (Map::query()->whereNotNull('parent_map_id')->get(['id', 'parent_map_id']) as $m) {
            $children[$m->parent_map_id][] = $m->id;
        }
        $out = [];
        $queue = $ids;
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($out[$id])) {
                continue; // guards against a cycle in bad data
            }
            $out[$id] = true;
            array_push($queue, ...($children[$id] ?? []));
        }

        return array_keys($out);
    }
}
