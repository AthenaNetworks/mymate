<?php

namespace App\Support;

use App\Http\Controllers\Api\TopologyController;
use Illuminate\Support\Facades\Cache;

/**
 * Where devices sit in relation to each other, for Smokeshow's topology order. A device's place is
 * the one the scheduled topology check settled on (what's recorded, or what the network shows
 * where nothing is), else its recorded parent or link. It reads what the check left in the cache
 * and never runs one, so it's cheap for any number of devices.
 */
final class SmokeTree
{
    /** @param  array<int, array<string, mixed>>  $checked  device => its result from the last check */
    private function __construct(private readonly Upstreams $upstreams, private readonly array $checked) {}

    public static function build(): self
    {
        $checked = Cache::get(TopologyController::CACHE_KEY);

        return new self(Upstreams::build(), is_array($checked) ? $checked : []);
    }

    public function parentOf(int $id): ?int
    {
        $parent = $this->checked[$id]['parent'] ?? $this->upstreams->of($id)[0] ?? null;

        return $parent === null || $parent === $id ? null : (int) $parent;
    }

    /** The parent's port it's on, where the network shows one. */
    public function portOf(int $id): ?string
    {
        return $this->checked[$id]['port'] ?? null;
    }

    /**
     * Each device's nearest device above it among the given ones, so leaving some out (a map with
     * only part of a site) keeps the rest in order. Null at the top; never a loop.
     *
     * @param  list<int>  $ids
     * @return array<int, ?int>
     */
    public function within(array $ids): array
    {
        $here = array_flip($ids);
        $out = [];
        foreach ($ids as $id) {
            $seen = [$id => true];
            $up = $this->parentOf($id);
            while ($up !== null && ! isset($here[$up]) && ! isset($seen[$up])) {
                $seen[$up] = true;
                $up = $this->parentOf($up);
            }
            $out[$id] = $up !== null && isset($here[$up]) && $up !== $id ? $up : null;
        }

        // Parents can be recorded in a circle: cut it at one of them, or none would be drawn.
        $done = [];
        foreach ($ids as $id) {
            $path = [];
            for ($at = $id; $at !== null && ! isset($done[$at]); $at = $out[$at]) {
                if (isset($path[$at])) {
                    $out[$at] = null;
                    break;
                }
                $path[$at] = true;
            }
            $done += $path;
        }

        return $out;
    }

    /**
     * A device and everything behind it.
     *
     * @param  list<int>  $ids  the devices to look among
     * @return list<int>
     */
    public function below(int $root, array $ids): array
    {
        $children = [];
        foreach ($ids as $id) {
            if (($up = $this->parentOf($id)) !== null) {
                $children[$up][] = $id;
            }
        }
        $seen = [$root => true];
        $queue = [$root];
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($children[$queue[$i]] ?? [] as $c) {
                if (! isset($seen[$c])) {
                    $seen[$c] = true;
                    $queue[] = $c;
                }
            }
        }

        return $queue;
    }
}
