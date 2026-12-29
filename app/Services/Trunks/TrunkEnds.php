<?php

namespace App\Services\Trunks;

use App\Actions\Links\RecordNeighbors;
use App\Models\DeviceUnit;
use App\Models\Link;
use App\Models\NetworkInterface;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Work out what each member port of some trunks is plugged into. A port goes quiet the moment its
 * cable is pulled, so this reads the neighbour history (neighbor_sightings), which keeps what was
 * there. In order:
 *
 *  1. what our port heard (LLDP / CDP). A MikroTik announces itself once per VLAN on the same port,
 *     so the row naming a real port, best of all one in a trunk, wins.
 *  2. what the other device heard from us, when ours couldn't be matched to a My Mate device. A
 *     firewall pair's standby unit has a name and address of its own, but its cables were heard from
 *     the pair's side while it was active.
 *  3. the trunk's own link on a map.
 */
class TrunkEnds
{
    /** Rows this close to a port's newest one are from the same reading. */
    private const SAME_READING_MINUTES = 10;

    /** @var array<int, Collection<int, NetworkInterface>> */
    private array $ports = [];

    /** @var array<int, list<string>> */
    private array $units = [];

    /**
     * @param  iterable<TrunkState>  $trunks
     * @return array<int, array<int, TrunkEnd>> trunk interface id => member interface id => its far end
     */
    public function of(iterable $trunks): array
    {
        $trunks = collect($trunks)->keyBy(fn (TrunkState $t) => $t->trunk->id);
        $members = $trunks->flatMap(fn (TrunkState $t) => $t->members)->keyBy('id');
        if ($trunks->isEmpty()) {
            return [];
        }

        $heard = $this->heardBy($members);
        $heardFrom = $this->heardFrom($members);
        $links = $this->links($trunks->keys()->all());
        $this->load([
            ...$heard->flatten(1)->pluck('remote_device_id')->filter()->all(),
            ...$heardFrom->flatten(1)->pluck('device_id')->all(),
            ...array_column($links, 'device_id'),
        ]);

        $out = [];
        foreach ($trunks as $id => $state) {
            $out[$id] = [];
            foreach ($state->members as $member) {
                $out[$id][$member->id] = $this->end($heard->get($member->id), $heardFrom->get($member->id), $links[$id] ?? null);
            }
        }

        return $out;
    }

    /**
     * The one trunk My Mate has at the other end, null when it isn't known or the members don't agree
     * (an MLAG pair is two).
     *
     * @param  array<int, TrunkEnd>  $ends
     */
    public static function trunkId(array $ends): ?int
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (TrunkEnd $e) => $e->trunkId, $ends))));

        return count($ids) === 1 ? $ids[0] : null;
    }

    /**
     * @param  Collection<int, object>|null  $heard
     * @param  Collection<int, object>|null  $heardFrom
     * @param  array{device_id: int, interface_id: ?int}|null  $link
     */
    private function end(?Collection $heard, ?Collection $heardFrom, ?array $link): TrunkEnd
    {
        $best = $heard?->map(fn (object $row) => $this->read($row))->sortByDesc('score')->first();
        $names = $best['names'] ?? [];
        $unit = $best !== null ? $this->unitName($best['device_id'], $best['name']) : null;
        $port = $best['port'] ?? null;
        $deviceId = $best['device_id'] ?? null;
        $heardAs = null;

        if ($deviceId === null) {
            // The other side's word for it: the same cable if it names the port we heard.
            $row = $heardFrom?->first(fn (object $r) => $names === [] || in_array(strtolower((string) $r->port_name), array_map(strtolower(...), $names), true));
            if ($row !== null) {
                $deviceId = (int) $row->device_id;
                $port = $this->portsOf($deviceId)->firstWhere('id', $row->interface_id);
            } elseif ($link !== null) {
                $deviceId = $link['device_id'];
                $port = $this->match($deviceId, $names);
            }
            $heardAs = $deviceId !== null ? ($best['name'] ?? null) : null;
        }

        $trunk = $port?->aggregate_interface_id !== null ? $this->portsOf($port->device_id)->firstWhere('id', $port->aggregate_interface_id) : null;
        if ($trunk === null && $link !== null && $link['device_id'] === $deviceId && $link['interface_id'] !== null) {
            $trunk = $this->portsOf($deviceId)->first(fn (NetworkInterface $p) => $p->id === $link['interface_id'] && $p->is_aggregate);
        }

        return new TrunkEnd(
            deviceId: $deviceId,
            heardAs: $heardAs ?? $unit ?? ($deviceId === null ? ($best['name'] ?? null) : null),
            portId: $port?->id,
            portName: $port?->name ?? self::label($names),
            trunkId: $trunk?->id,
            trunkName: $trunk?->name ?? self::trunkInPath($names),
            seenAt: isset($best['seen']) ? Carbon::parse($best['seen']) : null,
        );
    }

    /** The name on the cable when it's one unit's of the device, rather than the device's own. */
    private function unitName(?int $deviceId, ?string $name): ?string
    {
        if ($deviceId === null || $name === null) {
            return null;
        }
        $this->units[$deviceId] ??= DeviceUnit::where('device_id', $deviceId)->pluck('name')->map(strtolower(...))->all();

        return in_array(strtolower($name), $this->units[$deviceId], true) ? $name : null;
    }

    /** @return array{score: int, names: list<string>, name: ?string, device_id: ?int, port: ?NetworkInterface, seen: string} */
    private function read(object $row): array
    {
        $names = array_values(array_filter(array_map(strval(...), (array) json_decode((string) $row->remote_ports, true))));
        $deviceId = $row->remote_device_id !== null ? (int) $row->remote_device_id : null;
        $port = $deviceId !== null ? $this->match($deviceId, $names) : null;

        return [
            'score' => ($port?->aggregate_interface_id !== null ? 16 : 0)
                + (self::trunkInPath($names) !== null ? 8 : 0)
                + ($port !== null && ! $port->is_aggregate ? 4 : 0)
                + ($deviceId !== null ? 2 : 0)
                + ($row->remote_name !== null ? 1 : 0)
                - (preg_match('/^vlan/i', $names[0] ?? '') === 1 ? 12 : 0),
            'names' => $names,
            'name' => $row->remote_name,
            'device_id' => $deviceId,
            'port' => $port,
            'seen' => $row->last_seen_at,
        ];
    }

    /**
     * What our ports heard, from each port's latest reading.
     *
     * @param  Collection<int, NetworkInterface>  $members
     * @return Collection<int, Collection<int, object>> by member interface id
     */
    private function heardBy(Collection $members): Collection
    {
        $rows = DB::table('neighbor_sightings')->whereIntegerInRaw('interface_id', $members->keys())
            ->orderByDesc('last_seen_at')->orderByDesc('id')
            ->get(['device_id', 'interface_id', 'remote_name', 'remote_ports', 'remote_device_id', 'last_seen_at']);

        // The same name on the same device is the same neighbour, even where only one of its rows
        // carried the address that matched it.
        $known = [];
        $names = $rows->whereNull('remote_device_id')->pluck('remote_name')->filter()->unique()->values();
        if ($names->isNotEmpty()) {
            $matched = DB::table('neighbor_sightings')->whereIntegerInRaw('device_id', $members->pluck('device_id')->unique())
                ->whereIn('remote_name', $names)->whereNotNull('remote_device_id')
                ->distinct()->get(['device_id', 'remote_name', 'remote_device_id']);
            foreach ($matched->groupBy(fn (object $r) => "{$r->device_id}|{$r->remote_name}") as $key => $same) {
                $known[$key] = $same->count() === 1 ? (int) $same[0]->remote_device_id : null;
            }
        }

        return $rows->groupBy('interface_id')->map(function (Collection $rows) use ($known) {
            $since = Carbon::parse($rows[0]->last_seen_at)->subMinutes(self::SAME_READING_MINUTES);

            return $rows->filter(fn (object $r) => Carbon::parse($r->last_seen_at)->gte($since))
                ->each(function (object $r) use ($known): void {
                    $r->remote_device_id ??= $known["{$r->device_id}|{$r->remote_name}"] ?? null;
                })->values();
        });
    }

    /**
     * The ports on other devices that heard one of ours.
     *
     * @param  Collection<int, NetworkInterface>  $members
     * @return Collection<int, Collection<int, object>> by our member interface id, latest first
     */
    private function heardFrom(Collection $members): Collection
    {
        $byDevice = $members->groupBy('device_id');
        $rows = DB::table('neighbor_sightings as s')->join('interfaces as i', 'i.id', '=', 's.interface_id')
            ->whereIntegerInRaw('s.remote_device_id', $byDevice->keys())->whereNotNull('s.remote_ports')
            ->orderByDesc('s.last_seen_at')
            ->get(['s.device_id', 's.interface_id', 's.remote_device_id', 's.remote_ports', 'i.name as port_name']);
        $out = [];
        foreach ($rows as $row) {
            $port = RecordNeighbors::port($byDevice[$row->remote_device_id], array_values(array_map(strval(...), (array) json_decode((string) $row->remote_ports, true))));
            if ($port !== null) {
                $out[$port][] = $row;
            }
        }

        return collect($out)->map(fn (array $rows) => collect($rows));
    }

    /**
     * @param  list<int>  $trunkIds
     * @return array<int, array{device_id: int, interface_id: ?int}> by our trunk; one with several links has no single answer
     */
    private function links(array $trunkIds): array
    {
        $ours = array_flip($trunkIds);
        $out = [];
        $links = Link::withoutGlobalScopes()->where(fn ($q) => $q->whereIntegerInRaw('a_interface_id', $trunkIds)->orWhereIntegerInRaw('b_interface_id', $trunkIds))
            ->get(['a_device_id', 'a_interface_id', 'b_device_id', 'b_interface_id']);
        foreach ($links as $l) {
            if (isset($ours[$l->a_interface_id])) {
                $out[$l->a_interface_id][] = ['device_id' => $l->b_device_id, 'interface_id' => $l->b_interface_id];
            }
            if (isset($ours[$l->b_interface_id])) {
                $out[$l->b_interface_id][] = ['device_id' => $l->a_device_id, 'interface_id' => $l->a_interface_id];
            }
        }

        return array_map(fn (array $l) => $l[0], array_filter($out, fn (array $l) => count($l) === 1));
    }

    /** @param  list<int|string>  $deviceIds */
    private function load(array $deviceIds): void
    {
        $ids = array_values(array_diff(array_unique(array_map(intval(...), $deviceIds)), array_keys($this->ports)));
        if ($ids === []) {
            return;
        }
        $this->ports += array_fill_keys($ids, new Collection);
        NetworkInterface::whereIntegerInRaw('device_id', $ids)
            ->get(['id', 'device_id', 'if_index', 'name', 'description', 'oper_status', 'is_aggregate', 'aggregate_interface_id'])
            ->groupBy('device_id')->each(function (Collection $ports, int $id): void {
                $this->ports[$id] = $ports;
            });
    }

    /** @return Collection<int, NetworkInterface> */
    private function portsOf(int $deviceId): Collection
    {
        $this->load([$deviceId]);

        return $this->ports[$deviceId];
    }

    /** @param  list<string>  $names */
    private function match(int $deviceId, array $names): ?NetworkInterface
    {
        $id = RecordNeighbors::port($this->portsOf($deviceId), $names);

        return $id === null ? null : $this->portsOf($deviceId)->firstWhere('id', $id);
    }

    /** The name to show for a port we don't have: HP gives its number first, then what's printed on it. */
    private static function label(array $names): ?string
    {
        foreach ($names as $name) {
            if (! ctype_digit($name)) {
                return $name;
            }
        }

        return $names[0] ?? null;
    }

    /** The trunk in a MikroTik port path: "bridge/bond1/sfp-sfpplus1" and "bond1/ether1" are in bond1. */
    private static function trunkInPath(array $names): ?string
    {
        foreach ($names as $path) {
            $parts = explode('/', $path);
            // Only next to the bare port name, or 1/A1 and Gi1/0/1 would read as paths; and a path
            // through a bridge alone has no trunk in it.
            if (count($parts) >= 2 && in_array(end($parts), $names, true) && (count($parts) >= 3 || ! str_starts_with(strtolower($parts[0]), 'bridge'))) {
                return $parts[count($parts) - 2];
            }
        }

        return null;
    }
}
