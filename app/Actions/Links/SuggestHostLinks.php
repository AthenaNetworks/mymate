<?php

namespace App\Actions\Links;

use App\Models\Device;
use App\Models\Link;
use App\Models\LinkSuggestion;
use App\Services\Neighbors\Octets;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;

/**
 * Suggest which switch port a device is plugged into from the switches' forwarding tables and the
 * routers' ARP caches (#106), for hosts that don't speak LLDP: PCs, PLCs, printers, servers.
 *
 *  1. A device's MACs: what an ARP cache in its own poll scope maps its mgmt_ip to, plus its LLDP
 *     chassis id when that's a MAC.
 *  2. Every port, on any other device in the same poll scope, that has learned one of those MACs.
 *  3. Drop the uplinks: a port already linked (or LLDP-suggested) to some other device, or one that
 *     has learned another switch's MAC, carries traffic through rather than ending at a host.
 *  4. Of what's left, the port with the fewest MACs is where the host is: every port between
 *     it and the host sees at least as much. A tie between ports is ambiguous and suggests nothing.
 *
 * Poll scope: two sites behind two agents can reuse the same private subnet (#49), so an ARP row
 * only names a device polled from the same place as the router that reported it, and a host is
 * only placed on a switch polled from that place too. The cost: a host one agent polls isn't
 * placed from a router or switch the central server polls.
 *
 * Only reads rows from recent discovery passes. Never draws a link: like the LLDP suggestions it
 * waits in the review queue. A host placed on a new port drops its pending suggestion for the
 * old one, so accepting the queue doesn't draw both cables.
 */
class SuggestHostLinks
{
    public function __construct(private RecordNeighbors $neighbors) {}

    /** @return int how many suggestions were added or refreshed */
    public function __invoke(): int
    {
        $since = now()->subSeconds(max(3600, 3 * (int) config('mymate.poll.discover_interval', 600)));

        // 1. Device => its MACs.
        $macsOf = [];
        $arp = DB::table('arp_entries as a')
            ->join('devices as r', 'r.id', '=', 'a.device_id')
            ->join('devices as d', fn ($j) => $j->on('d.mgmt_ip', '=', 'a.ip')
                ->whereRaw('d.agent_id is not distinct from r.agent_id'))
            ->where('a.seen_at', '>=', $since)
            ->distinct()->get(['d.id', 'a.mac']);
        foreach ($arp as $row) {
            $macsOf[$row->id][$row->mac] = true;
        }
        foreach (Device::withoutGlobalScopes()->whereNotNull('lldp_chassis_id')->pluck('lldp_chassis_id', 'id') as $id => $chassis) {
            if (($mac = Octets::mac($chassis)) !== null) {
                $macsOf[$id][$mac] = true;
            }
        }
        if ($macsOf === []) {
            return 0;
        }
        $deviceOfMac = [];
        foreach ($macsOf as $id => $macs) {
            foreach (array_keys($macs) as $mac) {
                // A MAC two devices claim (a shared VIP, a stale ARP entry) places neither.
                $deviceOfMac[$mac] = isset($deviceOfMac[$mac]) && $deviceOfMac[$mac] !== $id ? 0 : $id;
            }
        }

        // 2. Where each of those MACs has been learned.
        $fdb = DB::table('fdb_entries')->where('seen_at', '>=', $since)
            ->whereIn('mac', array_keys($deviceOfMac))
            ->get(['device_id', 'interface_id', 'mac']);
        if ($fdb->isEmpty()) {
            return 0;
        }

        // 3. Uplinks. Switches are the devices that report a forwarding table; a port that has
        //    learned one of their MACs leads towards that switch.
        $switches = DB::table('fdb_entries')->where('seen_at', '>=', $since)->distinct()->pluck('device_id')->flip();
        $towardSwitch = []; // interface id => [switch device id => true]
        foreach ($fdb as $e) {
            $owner = $deviceOfMac[$e->mac];
            if ($owner !== 0 && $owner !== $e->device_id && isset($switches[$owner])) {
                $towardSwitch[$e->interface_id][$owner] = true;
            }
        }
        $linkedTo = $this->linkedPorts($since);

        // 4. MAC count per candidate port, then pick per device.
        $counts = DB::table('fdb_entries')->where('seen_at', '>=', $since)
            ->whereIn('interface_id', $fdb->pluck('interface_id')->unique()->all())
            ->groupBy('interface_id')
            ->select('interface_id', DB::raw('count(distinct mac) as n'))
            ->pluck('n', 'interface_id');

        // Agent id per device (null: polled centrally).
        $scopeOf = Device::withoutGlobalScopes()
            ->whereIntegerInRaw('id', [...$fdb->pluck('device_id')->unique()->all(), ...array_unique(array_filter($deviceOfMac))])
            ->pluck('agent_id', 'id')->all();
        $candidates = [];
        foreach ($fdb as $e) {
            $host = $deviceOfMac[$e->mac];
            if ($host === 0 || $host === $e->device_id) {
                continue;
            }
            // Only a switch polled from the same place as the host says where it is.
            if (! array_key_exists($host, $scopeOf) || ! array_key_exists($e->device_id, $scopeOf) || $scopeOf[$e->device_id] !== $scopeOf[$host]) {
                continue;
            }
            $others = fn (array $ids) => array_diff(array_keys($ids), [$host]) !== [];
            if ($others($linkedTo[$e->interface_id] ?? []) || $others($towardSwitch[$e->interface_id] ?? [])) {
                continue;
            }
            $candidates[$host][$e->interface_id] = [$e->device_id, (int) ($counts[$e->interface_id] ?? PHP_INT_MAX)];
        }

        $n = 0;
        foreach ($candidates as $host => $ports) {
            uasort($ports, fn ($x, $y) => $x[1] <=> $y[1]);
            $best = array_values($ports);
            if (count($best) > 1 && $best[0][1] === $best[1][1]) {
                continue; // two ports equally close: can't tell which
            }
            [$switch] = $best[0];
            $port = (int) array_key_first($ports);
            $n += $this->neighbors->suggest($switch, $port, $host, null, 'fdb') ? 1 : 0;
            $this->dropMoved($host, $switch, $port);
        }

        return $n;
    }

    /**
     * The host has just been placed on $switch / $port: its pending forwarding-table suggestions
     * for anywhere else are out of date (it moved), so they go. Only rows where the host is the
     * open end, so another host placed on one of its ports keeps its suggestion. LLDP / CDP rows
     * and ignored ones are left alone.
     */
    private function dropMoved(int $host, int $switch, int $port): void
    {
        $keep = $switch < $host ? LinkSuggestion::key($switch, $port, $host, null) : LinkSuggestion::key($host, null, $switch, $port);

        LinkSuggestion::where('protocol', 'fdb')->where('status', 'new')->where('pair_key', '!=', $keep)
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('a_device_id', $host)->whereNull('a_interface_id'))
                ->orWhere(fn ($q) => $q->where('b_device_id', $host)->whereNull('b_interface_id')))
            ->delete();
    }

    /**
     * Ports that already lead to a known device: an end of a drawn link, or of an LLDP / CDP /
     * MNDP suggestion that's still being reported. A suggestion nobody has seen since $since says
     * nothing about the port now (the device was unplugged), whether it's new or ignored; an
     * ignored one still keeps its own cable from being suggested again. Interface id => [the
     * device at the other end => true].
     *
     * @return array<int, array<int, true>>
     */
    private function linkedPorts(DateTimeInterface $since): array
    {
        $out = [];
        $add = function ($rows) use (&$out) {
            foreach ($rows as $r) {
                if ($r->a_interface_id !== null) {
                    $out[$r->a_interface_id][$r->b_device_id] = true;
                }
                if ($r->b_interface_id !== null) {
                    $out[$r->b_interface_id][$r->a_device_id] = true;
                }
            }
        };
        $cols = ['a_device_id', 'a_interface_id', 'b_device_id', 'b_interface_id'];
        $add(Link::withoutGlobalScopes()->toBase()->get($cols));
        $add(LinkSuggestion::where('protocol', '!=', 'fdb')->where('last_seen_at', '>=', $since)->toBase()->get($cols));

        return $out;
    }
}
