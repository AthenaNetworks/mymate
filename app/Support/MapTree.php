<?php

namespace App\Support;

use App\Models\Map;

/**
 * The map hierarchy (maps.parent_map_id), read through the Map visibility scope, so a restricted
 * operator only ever walks maps they can see.
 */
final class MapTree
{
    /**
     * The map plus, when asked, every map below it. A map this viewer can't see gives an empty
     * list, never another map's ids.
     *
     * @return list<int>
     */
    public static function withDescendants(int $mapId, bool $withChildren): array
    {
        $parents = self::parents();
        if (! $parents->has($mapId)) {
            return [];
        }
        if (! $withChildren) {
            return [$mapId];
        }

        $children = [];
        foreach ($parents as $id => $parent) {
            if ($parent !== null) {
                $children[(int) $parent][] = (int) $id;
            }
        }

        $out = [];
        $queue = [$mapId];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($out[$id])) {
                continue; // a parent cycle can't loop forever
            }
            $out[$id] = true;
            array_push($queue, ...($children[$id] ?? []));
        }

        return array_keys($out);
    }

    /**
     * For each map under $rootId (from withDescendants), the map directly under the root that it
     * sits beneath - its "branch". The root is its own branch.
     *
     * @param  list<int>  $mapIds
     * @return array<int, int> map id => branch map id
     */
    public static function branches(int $rootId, array $mapIds): array
    {
        $parents = self::parents();
        $out = [];
        foreach ($mapIds as $id) {
            $seen = [];
            $cur = $id;
            while ($cur !== $rootId && ! isset($seen[$cur])) {
                $seen[$cur] = true;
                $parent = $parents[$cur] ?? null;
                if ($parent === null || (int) $parent === $rootId) {
                    break;
                }
                $cur = (int) $parent;
            }
            $out[$id] = $cur;
        }

        return $out;
    }

    /** @return \Illuminate\Support\Collection<int, int|null> id => parent id (visible maps only) */
    private static function parents()
    {
        return Map::query()->pluck('parent_map_id', 'id');
    }
}
