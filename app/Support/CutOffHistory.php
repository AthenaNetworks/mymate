<?php

namespace App\Support;

use App\Models\Outage;
use Illuminate\Support\Carbon;

/**
 * For devices that are down now: how much of their outage they spent cut off (every way up down
 * too), and how much they were down with a way up working. Worked out from the recorded outages
 * and the topology as it is now, so nothing has to be stored while an outage goes on.
 *
 * Times are unix seconds; an interval is [start, end].
 */
final class CutOffHistory
{
    /** @var array<int, list<array{int, int}>> id => when it was down, sorted and merged */
    private array $outages = [];

    /** @var array<int, int> id => when the outage it's in began */
    private array $since = [];

    /** @var array<int, list<array{int, int}>> id => when it was cut off */
    private array $cut = [];

    /**
     * @param  \Closure(int): list<int>  $upstreams  a device's direct upstreams
     * @param  array<int, mixed>  $down  ids of the devices that are down now, as keys. An outage still
     *                                   open for any other device is stale, and is left out.
     * @param  list<int>  $ids  the devices to answer for
     */
    public function __construct(private \Closure $upstreams, array $down, array $ids, private int $now)
    {
        foreach (Outage::query()->toBase()->whereIntegerInRaw('device_id', $ids)->whereNull('ended_at')->get(['device_id', 'started_at']) as $o) {
            $id = (int) $o->device_id;
            if (isset($down[$id])) {
                $start = self::unix($o->started_at);
                $this->since[$id] = min($this->since[$id] ?? $start, $start);
            }
        }
        if ($this->since === []) {
            return;
        }

        $above = [];
        foreach (array_keys($this->since) as $id) {
            foreach ($this->ancestors($id) as $a) {
                $above[$a] = true;
            }
        }
        $rows = Outage::query()->toBase()
            ->whereIntegerInRaw('device_id', array_keys($above))
            ->where(fn ($q) => $q->whereNull('ended_at')->orWhere('ended_at', '>', Carbon::createFromTimestamp(min($this->since), config('app.timezone'))))
            ->orderBy('started_at')
            ->get(['device_id', 'started_at', 'ended_at']);
        foreach ($rows as $o) {
            $id = (int) $o->device_id;
            if ($o->ended_at === null && ! isset($down[$id])) {
                continue;
            }
            $this->outages[$id][] = [self::unix($o->started_at), $o->ended_at === null ? $now : self::unix($o->ended_at)];
        }
        $this->outages = array_map(self::merge(...), $this->outages);
    }

    /**
     * Null for a device that was never cut off during this outage, or has no recorded outage.
     * Otherwise `since` is when it went down, `reachable` the seconds it was down with a way up
     * working, `back_at` when it last got a way up, and `back` the device whose return gave it one.
     *
     * @return array{since: int, reachable: int, back_at: int, back: int|null}|null
     */
    public function of(int $id): ?array
    {
        $since = $this->since[$id] ?? null;
        if ($since === null) {
            return null;
        }
        $total = 0;
        $backAt = null;
        foreach ($this->cutOff($id) as [$start, $end]) {
            $start = max($start, $since);
            if ($end > $start) {
                $total += $end - $start;
                $backAt = $end;
            }
        }
        if ($backAt === null) {
            return null;
        }
        $back = null;
        foreach ($this->ancestors($id) as $a) {
            if (in_array($backAt, array_column($this->outages[$a] ?? [], 1), true)) {
                $back = $a;
                break;
            }
        }

        return ['since' => $since, 'reachable' => $this->now - $since - $total, 'back_at' => $backAt, 'back' => $back];
    }

    /**
     * When every way up was cut: for each upstream, it was down or cut off itself. The same rule as
     * Upstreams::cutOff(), over time. A loop reads as not cut.
     *
     * @return list<array{int, int}>
     */
    private function cutOff(int $id): array
    {
        if (isset($this->cut[$id])) {
            return $this->cut[$id];
        }
        $this->cut[$id] = []; // cycle guard
        $all = null;
        foreach (($this->upstreams)($id) as $u) {
            $blocked = self::merge([...($this->outages[$u] ?? []), ...$this->cutOff($u)]);
            $all = $all === null ? $blocked : self::intersect($all, $blocked);
            if ($all === []) {
                break;
            }
        }

        return $this->cut[$id] = $all ?? [];
    }

    /** @return list<int> every device above this one, nearest first */
    private function ancestors(int $id): array
    {
        $seen = [$id => true];
        $out = [];
        $queue = ($this->upstreams)($id);
        for ($i = 0; $i < count($queue); $i++) {
            if (isset($seen[$queue[$i]])) {
                continue;
            }
            $seen[$queue[$i]] = true;
            $out[] = $queue[$i];
            array_push($queue, ...($this->upstreams)($queue[$i]));
        }

        return $out;
    }

    /**
     * @param  list<array{int, int}>  $intervals
     * @return list<array{int, int}>
     */
    private static function merge(array $intervals): array
    {
        sort($intervals);
        $out = [];
        foreach ($intervals as [$start, $end]) {
            $last = count($out) - 1;
            if ($last >= 0 && $start <= $out[$last][1]) {
                $out[$last][1] = max($out[$last][1], $end);
            } else {
                $out[] = [$start, $end];
            }
        }

        return $out;
    }

    /**
     * @param  list<array{int, int}>  $a  sorted, not overlapping
     * @param  list<array{int, int}>  $b  the same
     * @return list<array{int, int}>
     */
    private static function intersect(array $a, array $b): array
    {
        $out = [];
        for ($i = $j = 0; $i < count($a) && $j < count($b);) {
            $start = max($a[$i][0], $b[$j][0]);
            $end = min($a[$i][1], $b[$j][1]);
            if ($end > $start) {
                $out[] = [$start, $end];
            }
            $a[$i][1] < $b[$j][1] ? $i++ : $j++;
        }

        return $out;
    }

    private static function unix(string $timestamp): int
    {
        return Carbon::parse($timestamp)->getTimestamp();
    }
}
