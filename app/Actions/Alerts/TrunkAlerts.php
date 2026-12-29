<?php

namespace App\Actions\Alerts;

use App\Enums\DeviceStatus;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\Device;
use App\Models\NetworkInterface;
use App\Services\Trunks\TrunkEnd;
use App\Services\Trunks\TrunkEnds;
use App\Services\Trunks\TrunkState;
use App\Support\InterfaceFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Trunks running on fewer ports than expected (alert condition trunk_ports).
 *
 * A trunk has two ends and My Mate often polls both, but a pulled cable is one problem, so it's
 * reported once, naming both ends. The end that already told someone keeps the alert; otherwise it's
 * the one with the lower device id. An end that can't speak for itself (paused, down, in maintenance
 * or outside the policy) is passed over, and the other end reports it.
 *
 * Keys: `device:{id}:iface:{trunk}:trunk` while some ports are up, and `...:trunk:down` once none is.
 * Losing the last port is news even after "lost a port" was sent, so it's an alert of its own, with the
 * earlier one grouped under it rather than reported as recovered.
 */
class TrunkAlerts
{
    private const COLUMNS = ['id', 'device_id', 'if_index', 'name', 'description', 'oper_status', 'speed_mbps',
        'is_aggregate', 'members_complete', 'aggregate_interface_id', 'trunk_seen_up_at', 'expected_members'];

    /**
     * @param  \Closure(Builder, string): void  $scoped  limits a query's device column to the policy's devices
     * @param  array<int, bool>  $claimed  devices a narrower policy reports instead
     * @param  \Closure(int): bool  $silent  whether a device's alerts are on hold (maintenance)
     * @param  UnitCover|null  $cover  the ports a unit alert speaks for
     * @return array<string, ActiveAlert>
     */
    public function __invoke(AlertPolicy $policy, \Closure $scoped, array $claimed, \Closure $silent, ?UnitCover $cover = null): array
    {
        $open = AlertEvent::withShadow()->where('alert_policy_id', $policy->id)
            ->whereIn('status', ['pending', 'firing', 'resolving'])->where('dedupe_key', 'like', 'device:%:trunk%')
            ->pluck('status', 'dedupe_key')->all();
        $told = [];
        foreach ($open as $key => $status) {
            if ($status !== 'pending' && preg_match('/:iface:(\d+):trunk/', $key, $m) === 1) {
                $told[(int) $m[1]] = true;
            }
        }

        $out = [];
        foreach ($this->reported($scoped, InterfaceFilter::fromParams($policy->params ?? []), $claimed, $silent, $told) as $r) {
            [$at, $seen, $ends, $devices] = [$r['at']->trunk, $r['seen'], $r['ends'], $r['devices']];
            $key = "device:{$at->device_id}:iface:{$at->id}:trunk";
            $critical = $seen->level === 'critical';
            $alert = new ActiveAlert(self::message($seen, $ends, $devices), [
                'level' => $seen->level, 'trunk' => $seen->trunk->name, 'up' => $seen->up, 'total' => $seen->total, 'expected' => $seen->expected,
            ]);
            $found = [$critical ? "{$key}:down" : $key => $alert];
            if ($critical && isset($open[$key])) {
                $found[$key] = $alert->with(['rootKey' => "{$key}:down"]);
            }

            $down = $seen->members->where('oper_status', 'down');
            $by = fn (string $ask): \Closure => fn (NetworkInterface $m): bool => $cover->{$ask}($m->id)
                || (($ends[$m->id] ?? null)?->portId !== null && $cover->{$ask}($ends[$m->id]->portId));
            if ($cover !== null && $down->isNotEmpty() && $down->every($by('takes'))) {
                // Nothing new to say, but what was already sent isn't over either.
                $found = array_filter($found, fn (string $k) => ($open[$k] ?? 'pending') !== 'pending', ARRAY_FILTER_USE_KEY);
                $found = array_map(fn (ActiveAlert $a) => isset($found[$a->rootKey ?? '']) ? $a : $a->with(['rootKey' => null]), $found);
            } elseif ($cover !== null && $down->contains($by('watches'))) {
                $found = array_map(fn (ActiveAlert $a) => $a->with(['holdMinutes' => 1]), $found);
            }
            $out += $found;
        }

        return $out;
    }

    /**
     * What a policy with this scope and filter would report now, for the policy editor.
     *
     * @param  \Closure(Builder, string): void  $scoped
     * @return array{watched: int, faults: list<array<string, mixed>>} how many trunks in use it watches, and what's wrong with them
     */
    public function preview(\Closure $scoped, InterfaceFilter $filter): array
    {
        $trunks = self::states();
        $watched = array_intersect_key($trunks->where('inUse', true)->all(), self::covered($trunks, $scoped, $filter));

        return ['watched' => count($watched), 'faults' => array_map(function (array $r) {
            $s = $r['seen'];

            return [
                'interface_id' => $s->trunk->id, 'name' => $s->trunk->name, 'description' => $s->trunk->description,
                'device_id' => $s->trunk->device_id, 'device_name' => $r['devices'][$s->trunk->device_id]?->name,
                'up' => $s->up, 'total' => $s->total, 'expected' => $s->expected, 'level' => $s->level,
            ];
        }, $this->reported($scoped, $filter, [], fn () => false, []))];
    }

    /**
     * One entry per faulty trunk, from the end that reports it: `at` is that end, and `seen` the end
     * that sees the problem, which is nearly always the same one.
     *
     * @param  array<int, bool>  $claimed
     * @param  array<int, true>  $told  trunks whose alert has already been sent
     * @return list<array{at: TrunkState, seen: TrunkState, ends: array<int, TrunkEnd>, devices: Collection<int, Device>}>
     */
    private function reported(\Closure $scoped, InterfaceFilter $filter, array $claimed, \Closure $silent, array $told): array
    {
        $trunks = self::states();
        $problems = $trunks->filter(fn (TrunkState $t) => $t->level !== null);
        if ($problems->isEmpty()) {
            return [];
        }

        // Both ends of every problem, and what's already open: a healthy end can hold the open alert.
        $ends = app(TrunkEnds::class)->of($problems->union($trunks->only(array_keys($told))));
        $far = array_map(TrunkEnds::trunkId(...), $ends);
        $nearby = [];
        foreach ($far as $id => $farId) {
            if ($farId !== null) {
                $nearby[$farId][] = $id;
            }
        }
        // The trunks at the other end of one. What it hears itself comes first: a firewall pair's one
        // trunk is the far end of two, and only the active unit's is its own.
        $others = fn (int $id): array => ($far[$id] ?? null) !== null ? [$far[$id]] : ($nearby[$id] ?? []);

        $covered = self::covered($trunks, $scoped, $filter);
        $may = fn (TrunkState $t): bool => isset($covered[$t->trunk->id]) && ! isset($claimed[$t->trunk->device_id]);

        $candidates = $trunks->filter(fn (TrunkState $t, int $id) => $may($t)
            && (isset($told[$id]) || ($t->level !== null && ! $silent($t->trunk->device_id))))
            ->sortBy(fn (TrunkState $t, int $id) => [isset($told[$id]) ? 0 : 1, $t->trunk->device_id, $id]);

        $devices = Device::withoutGlobalScopes()
            ->whereIntegerInRaw('id', $trunks->only($candidates->keys())->pluck('trunk.device_id')
                ->merge(collect($ends)->flatten(1)->pluck('deviceId'))->filter()->unique())
            ->get(['id', 'name', 'mgmt_ip', 'status'])->keyBy('id');

        $gone = array_diff(array_keys($told), $trunks->keys()->all());
        $heldByDown = $gone === [] ? [] : NetworkInterface::query()->whereIntegerInRaw('id', $gone)
            ->whereIn('device_id', Device::withoutGlobalScopes()->where('status', DeviceStatus::Down)->select('id'))->pluck('id')->all();

        $out = [];
        $done = [];
        foreach ($candidates as $id => $state) {
            if (isset($done[$id])) {
                continue;
            }
            $across = array_map(fn (int $o) => $trunks->get($o), $others($id));
            // A setting on either end is about the cables, so it counts for both.
            $settled = fn (TrunkState $t, array $opposite): bool => $t->level === 'warning' && $t->trunk->expected_members === null
                && collect($opposite)->contains(fn (?TrunkState $o) => $o?->trunk->expected_members !== null && $o->level === null);
            $seen = $state->level !== null
                ? ($settled($state, $across) ? null : $state)
                : collect($across)->first(fn (?TrunkState $o) => $o?->level !== null && ! $settled($o, [$state]));
            // A narrower policy has the other end, and sees it from there.
            if ($seen === null || collect($across)->contains(fn (?TrunkState $o) => $o?->level !== null && isset($claimed[$o->trunk->device_id]))) {
                continue;
            }
            foreach ($others($id) as $o) {
                $done[$o] = true;
            }
            // The other end already told someone, and has gone down since. Its alert stays open.
            if (! isset($told[$id]) && array_intersect($others($id), $heldByDown) !== []) {
                continue;
            }
            $out[] = ['at' => $state, 'seen' => $seen, 'ends' => $ends[$seen->trunk->id] ?? [], 'devices' => $devices];
        }

        return $out;
    }

    /**
     * The trunks a policy's devices and port filter pick. One is picked by its own name, comment or
     * map link, or by one of its member ports': some switches can't put a comment on the trunk itself.
     *
     * @param  Collection<int, TrunkState>  $trunks
     * @param  \Closure(Builder, string): void  $scoped
     * @return array<int, int> keyed by trunk interface id
     */
    private static function covered(Collection $trunks, \Closure $scoped, InterfaceFilter $filter): array
    {
        $query = $filter->narrow(NetworkInterface::query()->where(fn (Builder $q) => $q
            ->whereIntegerInRaw('interfaces.id', $trunks->keys())->orWhereIntegerInRaw('interfaces.aggregate_interface_id', $trunks->keys())));
        $scoped($query, 'interfaces.device_id');

        return $query->get(['interfaces.id', 'interfaces.aggregate_interface_id'])
            ->flatMap(fn (NetworkInterface $i) => [$i->id, $i->aggregate_interface_id])->filter()->flip()->all();
    }

    /**
     * Every trunk on a device that is up and being watched, with its member ports.
     *
     * @return Collection<int, TrunkState> by the trunk's interface id
     */
    private static function states(): Collection
    {
        $trunks = NetworkInterface::query()->where('is_aggregate', true)
            ->whereIn('device_id', Device::withoutGlobalScopes()->where('status', DeviceStatus::Up)
                ->when(! Device::countsAsLive(false), fn ($q) => $q->where('monitored', true))->select('id'))
            ->orderBy('id')->get(self::COLUMNS);
        $members = NetworkInterface::whereIntegerInRaw('aggregate_interface_id', $trunks->pluck('id'))
            ->orderBy('if_index')->get(self::COLUMNS)->groupBy('aggregate_interface_id');

        return $trunks->keyBy('id')->map(fn (NetworkInterface $t) => new TrunkState($t, $members->get($t->id, new Collection)));
    }

    /**
     * "Trk21 on core (10.0.0.1): 1 of 2 ports up, 10G of 20G. Down: 2/B1 to tor-1 sfp-sfpplus2."
     *
     * @param  array<int, TrunkEnd>  $ends
     * @param  Collection<int, Device>  $devices
     */
    private static function message(TrunkState $s, array $ends, Collection $devices): string
    {
        $device = $devices->get($s->trunk->device_id);
        $where = "{$s->trunk->name} on ".($device?->name ?? "device {$s->trunk->device_id}").($device?->mgmt_ip ? " ({$device->mgmt_ip})" : '');
        $text = $s->level === 'critical'
            ? "Critical: trunk {$where} is down, ".($s->total > 0 && $s->up > 0 ? "though {$s->count()}" : $s->count())
            : "Trunk {$where} lost a port: {$s->count()}".($s->speed() !== null ? ", {$s->speed()}" : '');
        $down = $s->members->where('oper_status', 'down')->map(function (NetworkInterface $m) use ($ends, $devices) {
            $end = $ends[$m->id] ?? new TrunkEnd;
            $to = trim(implode(' ', array_filter([
                $devices->get($end->deviceId)?->name ?? $end->heardAs,
                $end->deviceId !== null && $end->heardAs !== null ? "({$end->heardAs})" : null,
                $end->trunkName, $end->portName,
            ])));

            return $m->name.($to !== '' ? " to {$to}" : '');
        });

        $farDown = collect($ends)->pluck('deviceId')->filter()->unique()
            ->map(fn (int $id) => $devices->get($id))->filter(fn (?Device $d) => $d !== null && self::isDown($d))->pluck('name');

        return $text.'.'.($down->isNotEmpty() ? ' Down: '.$down->implode(', ').'.' : '')
            .($farDown->isNotEmpty() ? ' '.$farDown->implode(' and ').' at the other end '.($farDown->count() === 1 ? 'is' : 'are').' down.' : '');
    }

    public static function isDown(Device $device): bool
    {
        return $device->status === DeviceStatus::Down;
    }
}
