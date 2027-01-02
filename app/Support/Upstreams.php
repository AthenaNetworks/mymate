<?php

namespace App\Support;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Link;

/**
 * Which devices sit upstream of which: the explicit parent (`devices.parent_device_id`) where one
 * is set, otherwise derived from links. Links have no direction, so they're oriented by a
 * breadth-first search from the internet devices (then from routers, for parts of the graph with no
 * internet device): a device's upstreams are its neighbours one hop nearer a root. A multi-WAN
 * router therefore has several, one per internet device linked to it.
 *
 * Built once per use from two small tables (about 950 devices and 430 links on a large fleet).
 */
final class Upstreams
{
    /** @var array<int, list<int>> id => upstream ids */
    private array $up = [];

    /** @var array<int, int> id => hops from a root (roots are 0) */
    private array $depth = [];

    /**
     * From parents alone, for a policy that doesn't follow map links.
     *
     * @param  array<int, int|null>  $parents  id => parent id
     */
    public static function fromParents(array $parents): self
    {
        $self = new self;
        foreach ($parents as $id => $parent) {
            if ($parent !== null && (int) $parent !== (int) $id) {
                $self->up[(int) $id] = [(int) $parent];
            }
        }

        return $self;
    }

    public static function build(): self
    {
        $self = new self;
        // Plain rows: hydrating ~1,000 models cost more than the rest of the build.
        $devices = Device::query()->toBase()->get(['id', 'parent_device_id', 'device_type']);

        $neighbours = [];
        foreach (Link::query()->toBase()->get(['a_device_id', 'b_device_id']) as $l) {
            $a = (int) $l->a_device_id;
            $b = (int) $l->b_device_id;
            if ($a !== $b) {
                $neighbours[$a][$b] = true;
                $neighbours[$b][$a] = true;
            }
        }

        // Orient the links: BFS from the internet devices first, then from routers, then anything left.
        $depth = [];
        $seeds = [
            $devices->where('device_type', DeviceType::Internet->value)->pluck('id')->all(),
            $devices->where('device_type', DeviceType::Router->value)->pluck('id')->all(),
            $devices->pluck('id')->all(),
        ];
        foreach ($seeds as $seed) {
            $queue = [];
            foreach ($seed as $id) {
                $id = (int) $id;
                if (! isset($depth[$id]) && isset($neighbours[$id])) {
                    $depth[$id] = 0;
                    $queue[] = $id;
                }
            }
            for ($i = 0; $i < count($queue); $i++) {
                $cur = $queue[$i];
                foreach (array_keys($neighbours[$cur]) as $n) {
                    if (! isset($depth[$n])) {
                        $depth[$n] = $depth[$cur] + 1;
                        $queue[] = $n;
                    }
                }
            }
        }

        foreach ($devices as $d) {
            $id = (int) $d->id;
            if ($d->parent_device_id !== null && (int) $d->parent_device_id !== $id) {
                $self->up[$id] = [(int) $d->parent_device_id];

                continue;
            }
            if (! isset($depth[$id]) || $depth[$id] === 0) {
                continue;
            }
            $ups = [];
            foreach (array_keys($neighbours[$id] ?? []) as $n) {
                if (($depth[$n] ?? null) === $depth[$id] - 1) {
                    $ups[] = $n;
                }
            }
            sort($ups);
            $self->up[$id] = $ups;
        }

        // Depth along the chosen upstreams (explicit parents can differ from the link depth).
        foreach ($devices as $d) {
            $self->depthOf((int) $d->id);
        }

        return $self;
    }

    /** @return list<int> the device's direct upstreams */
    public function of(int $id): array
    {
        return $this->up[$id] ?? [];
    }

    /** Hops from the top of its tree: 0 for a device with no upstream. */
    public function depthOf(int $id): int
    {
        if (isset($this->depth[$id])) {
            return $this->depth[$id];
        }
        $this->depth[$id] = 0; // cycle guard: a loop back here reads as a root
        $best = null;
        foreach ($this->of($id) as $u) {
            $d = $this->depthOf($u) + 1;
            $best = $best === null ? $d : min($best, $d);
        }

        return $this->depth[$id] = $best ?? 0;
    }

    /**
     * Every device above this one, nearest first, each once. Cycle-guarded.
     *
     * @return list<int>
     */
    public function ancestors(int $id): array
    {
        $out = [];
        $seen = [$id => true];
        $queue = $this->of($id);
        for ($i = 0; $i < count($queue); $i++) {
            $cur = $queue[$i];
            if (isset($seen[$cur])) {
                continue;
            }
            $seen[$cur] = true;
            $out[] = $cur;
            foreach ($this->of($cur) as $u) {
                $queue[] = $u;
            }
        }

        return $out;
    }

    /**
     * Of a device's ancestors, the one nearest the top of the tree that is in $unhealthy (the
     * likeliest cause), ties to the lowest id. Null when no ancestor is.
     *
     * @param  array<int, mixed>  $unhealthy  device ids as keys
     */
    public function highestIn(int $id, array $unhealthy): ?int
    {
        $best = null;
        foreach ($this->ancestors($id) as $a) {
            if (! isset($unhealthy[$a])) {
                continue;
            }
            if ($best === null
                || $this->depthOf($a) < $this->depthOf($best)
                || ($this->depthOf($a) === $this->depthOf($best) && $a < $best)) {
                $best = $a;
            }
        }

        return $best;
    }

    /**
     * A test of whether every way up from a device is cut, i.e. each of its upstreams is down or
     * cut off itself. A device with no upstream is never cut off. Memoised across devices, and a
     * loop reads as not cut (so it can only ever let an alert through, never hide one).
     *
     * @param  array<int, mixed>  $down  ids of the devices that are down, as keys
     * @return \Closure(int): bool
     */
    public function cutOff(array $down): \Closure
    {
        $memo = [];
        $cut = function (int $id) use (&$cut, &$memo, $down): bool {
            if (isset($memo[$id])) {
                return $memo[$id];
            }
            $memo[$id] = false; // cycle guard
            $ups = $this->of($id);
            if ($ups === []) {
                return false;
            }
            foreach ($ups as $u) {
                if (! array_key_exists($u, $down) && ! $cut($u)) {
                    return false; // a way up is still open
                }
            }

            return $memo[$id] = true;
        };

        return $cut;
    }

    /**
     * The devices a device holds back while it's down: those below it with no other way up, given
     * what else is down. The device itself counts as down, so the answer is the same just after
     * it recovers.
     *
     * @param  array<int, mixed>  $down  ids of the devices that are down, as keys
     * @return list<int>
     */
    public function heldBackBy(int $id, array $down): array
    {
        $below = [];
        foreach ($this->up as $child => $ups) {
            foreach ($ups as $u) {
                $below[$u][] = $child;
            }
        }
        $cut = $this->cutOff([$id => true] + $down);
        $seen = [$id => true];
        $queue = $below[$id] ?? [];
        $out = [];
        for ($i = 0; $i < count($queue); $i++) {
            $cur = $queue[$i];
            if (isset($seen[$cur])) {
                continue;
            }
            $seen[$cur] = true;
            if (! $cut($cur)) {
                continue; // still reachable another way, and so is what's below it through it
            }
            $out[] = $cur;
            array_push($queue, ...($below[$cur] ?? []));
        }

        return $out;
    }
}
