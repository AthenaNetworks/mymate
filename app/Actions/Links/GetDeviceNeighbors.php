<?php

namespace App\Actions\Links;

use App\Enums\PollMethod;
use App\Models\Device;
use App\Models\Link;
use App\Models\LinkSuggestion;
use App\Models\NetworkInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything the device page's Neighbors tab shows for one device:
 *
 *  - its LLDP / CDP / MNDP neighbours from the history (RecordNeighborSightings), each marked
 *    `current` when the latest read reported it, with the My Mate device at the far end and
 *    whether that cable is already a link or a suggestion. Older rows only with `history`.
 *  - the MACs its ports have learned and its ARP cache, as of the latest read (#106's
 *    fdb_entries / arp_entries), each MAC given an IP from any device's ARP cache and a device
 *    where the IP is a management address or the MAC a device's LLDP chassis id.
 *  - when the tables were last read and what couldn't be.
 */
class GetDeviceNeighbors
{
    /** A core switch can know thousands of MACs; the tab shows this many at most. */
    public const MAX_MACS = 5000;

    /** @return array<string, mixed> */
    public function __invoke(Device $device, bool $history = false): array
    {
        $readAt = $device->neighbors_read_at;
        $ifaces = NetworkInterface::where('device_id', $device->id)->get(['id', 'name', 'description'])->keyBy('id');
        $iface = fn (?int $id): ?array => $id !== null && isset($ifaces[$id])
            ? ['id' => $id, 'name' => $ifaces[$id]->name, 'description' => $ifaces[$id]->description]
            : null;

        $neighbors = $this->neighbors($device, $readAt, $history, $iface);
        [$ports, $truncated, $macReadAt] = $this->ports($device, $iface);

        return [
            'device_id' => $device->id,
            'supported' => $device->agent_id !== null
                || ($device->mgmt_ip !== null && $device->credential_id !== null && $device->poll_method !== PollMethod::None),
            'read_at' => $readAt?->toIso8601String(),
            'error' => $device->neighbor_error,
            'history' => $history,
            'history_days' => (int) config('mymate.neighbors.history_days', 30),
            'neighbors' => $neighbors,
            'mac_read_at' => $macReadAt,
            'truncated' => $truncated,
            'ports' => $ports,
            'arp' => $this->arp($device),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function neighbors(Device $device, ?Carbon $readAt, bool $history, callable $iface): array
    {
        $rows = DB::table('neighbor_sightings')->where('device_id', $device->id)
            ->when(! $history, fn ($q) => $readAt === null ? $q->whereRaw('false') : $q->where('last_seen_at', '>=', $readAt))
            ->orderByDesc('last_seen_at')->get();

        $remoteIds = $rows->pluck('remote_device_id')->filter()->unique()->values();
        $names = $this->deviceNames($remoteIds);
        [$links, $suggestions] = $this->cables($device->id, $remoteIds);

        $out = $rows->map(function ($r) use ($device, $readAt, $iface, $names, $links, $suggestions) {
            $remote = $r->remote_device_id !== null ? (int) $r->remote_device_id : null;
            $local = $r->interface_id !== null ? (int) $r->interface_id : null;
            $lastSeen = Carbon::parse($r->last_seen_at);

            return [
                'protocol' => $r->protocol,
                'interface' => $iface($local),
                'local_port' => $r->local_port,
                'remote_name' => $r->remote_name,
                'remote_chassis_id' => $r->remote_chassis_id,
                'remote_ports' => $r->remote_ports !== null ? json_decode($r->remote_ports, true) : [],
                'remote_ip' => $r->remote_ip,
                'device' => $remote !== null && isset($names[$remote]) ? ['id' => $remote, 'name' => $names[$remote]] : null,
                'link' => $remote !== null ? $this->cableStatus($device->id, $local, $remote, $links, $suggestions) : null,
                'first_seen_at' => Carbon::parse($r->first_seen_at)->toIso8601String(),
                'last_seen_at' => $lastSeen->toIso8601String(),
                'current' => $readAt !== null && $lastSeen->gte($readAt),
            ];
        });

        // Current first, then by our port, so a re-patched cable's old row sits under the new one.
        return $out->sortBy([
            fn ($a, $b) => $b['current'] <=> $a['current'],
            fn ($a, $b) => strnatcasecmp($a['interface']['name'] ?? $a['local_port'] ?? '', $b['interface']['name'] ?? $b['local_port'] ?? ''),
            fn ($a, $b) => strcmp($b['last_seen_at'], $a['last_seen_at']),
        ])->values()->all();
    }

    /**
     * The links and suggestions between this device and the given ones.
     *
     * @param  Collection<int, int>  $remoteIds
     * @return array{0: Collection<int, Link>, 1: Collection<int, LinkSuggestion>}
     */
    private function cables(int $deviceId, Collection $remoteIds): array
    {
        if ($remoteIds->isEmpty()) {
            return [collect(), collect()];
        }
        $pair = fn ($q, string $a, string $b) => $q->where(fn ($q) => $q->where($a, $deviceId)->whereIn($b, $remoteIds))
            ->orWhere(fn ($q) => $q->where($b, $deviceId)->whereIn($a, $remoteIds));

        return [
            Link::withoutGlobalScopes()->where(fn ($q) => $pair($q, 'a_device_id', 'b_device_id'))
                ->get(['a_device_id', 'a_interface_id', 'b_device_id', 'b_interface_id']),
            LinkSuggestion::where(fn ($q) => $pair($q, 'a_device_id', 'b_device_id'))
                ->get(['a_device_id', 'a_interface_id', 'b_device_id', 'b_interface_id', 'status']),
        ];
    }

    /**
     * Whether the cable on our port to the remote device is drawn ("linked"), waiting in the
     * suggestions ("suggested" / "ignored"), or neither (null). A side whose port isn't known
     * fits any port, as in RecordNeighbors::covered().
     *
     * @param  Collection<int, Link>  $links
     * @param  Collection<int, LinkSuggestion>  $suggestions
     */
    private function cableStatus(int $deviceId, ?int $local, int $remote, Collection $links, Collection $suggestions): ?string
    {
        $ourEnd = function ($row) use ($deviceId, $remote): ?array {
            if ($row->a_device_id === $deviceId && $row->b_device_id === $remote) {
                return [$row->a_interface_id];
            }
            if ($row->b_device_id === $deviceId && $row->a_device_id === $remote) {
                return [$row->b_interface_id];
            }

            return null;
        };
        $fits = function ($row) use ($ourEnd, $local): bool {
            $end = $ourEnd($row);

            return $end !== null && ($end[0] === null || $local === null || $end[0] === $local);
        };

        if ($links->contains($fits)) {
            return 'linked';
        }
        $s = $suggestions->first($fits);

        return $s === null ? null : ($s->status === 'ignored' ? 'ignored' : 'suggested');
    }

    /**
     * The MACs each port has learned, as of the latest read.
     *
     * @return array{0: list<array<string, mixed>>, 1: bool, 2: ?string}
     */
    private function ports(Device $device, callable $iface): array
    {
        $fdb = DB::table('fdb_entries')->where('device_id', $device->id)
            ->orderBy('interface_id')->orderBy('mac')->limit(self::MAX_MACS + 1)->get();
        $truncated = $fdb->count() > self::MAX_MACS;
        $fdb = $fdb->take(self::MAX_MACS);
        if ($fdb->isEmpty()) {
            return [[], false, null];
        }

        $macs = $fdb->pluck('mac')->unique()->values();
        $ipByMac = $this->ipsByMac($macs);
        $byIp = $this->devicesByIp(collect($ipByMac)->values()->unique()->values(), $device->id);
        $byChassis = Device::withoutGlobalScopes()->whereIn('lldp_chassis_id', $macs)->where('id', '!=', $device->id)
            ->get(['id', 'name', 'lldp_chassis_id'])->groupBy('lldp_chassis_id')
            ->filter(fn ($g) => $g->count() === 1)->map(fn ($g) => ['id' => $g->first()->id, 'name' => $g->first()->name]);

        $ports = $fdb->groupBy('interface_id')->map(function (Collection $rows, $ifId) use ($iface, $ipByMac, $byIp, $byChassis) {
            return [
                'interface' => $iface((int) $ifId),
                'macs' => $rows->map(function ($r) use ($ipByMac, $byIp, $byChassis) {
                    $ip = $ipByMac[$r->mac] ?? null;

                    return [
                        'mac' => $r->mac,
                        'vlan' => $r->vlan !== null ? (int) $r->vlan : null,
                        'ip' => $ip,
                        'device' => ($ip !== null ? ($byIp[$ip] ?? null) : null) ?? ($byChassis[$r->mac] ?? null),
                    ];
                })->values()->all(),
            ];
        })->sortBy(fn ($p) => $p['interface']['name'] ?? '', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return [$ports, $truncated, Carbon::parse($fdb->max('seen_at'))->toIso8601String()];
    }

    /** @return list<array<string, mixed>> */
    private function arp(Device $device): array
    {
        $rows = DB::table('arp_entries')->where('device_id', $device->id)->orderBy('ip')->get(['ip', 'mac', 'seen_at']);
        $byIp = $this->devicesByIp($rows->pluck('ip')->unique()->values(), $device->id);

        return $rows->map(fn ($r) => ['ip' => $r->ip, 'mac' => $r->mac, 'device' => $byIp[$r->ip] ?? null])
            ->sortBy('ip', SORT_NATURAL)->values()->all();
    }

    /**
     * An IP for each MAC, from any device's ARP cache (routers see the most). The newest wins.
     *
     * @param  Collection<int, string>  $macs
     * @return array<string, string>
     */
    private function ipsByMac(Collection $macs): array
    {
        $out = [];
        foreach ($macs->chunk(1000) as $chunk) {
            foreach (DB::table('arp_entries')->whereIn('mac', $chunk->all())->orderBy('seen_at')->get(['mac', 'ip']) as $r) {
                $out[$r->mac] = $r->ip;
            }
        }

        return $out;
    }

    /**
     * The device each IP is the management address of.
     *
     * @param  Collection<int, string>  $ips
     * @return array<string, array{id: int, name: string}>
     */
    private function devicesByIp(Collection $ips, int $self): array
    {
        $out = [];
        foreach ($ips->chunk(1000) as $chunk) {
            foreach (Device::withoutGlobalScopes()->whereIn('mgmt_ip', $chunk->all())->where('id', '!=', $self)->get(['id', 'name', 'mgmt_ip']) as $d) {
                // Two devices on one address (behind different agents) is ambiguous: name neither.
                $out[$d->mgmt_ip] = isset($out[$d->mgmt_ip]) ? null : ['id' => $d->id, 'name' => $d->name];
            }
        }

        return array_filter($out);
    }

    /**
     * @param  Collection<int, int>  $ids
     * @return array<int, string>
     */
    private function deviceNames(Collection $ids): array
    {
        return $ids->isEmpty() ? [] : Device::withoutGlobalScopes()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }
}
