<?php

namespace App\Actions\Links;

use App\Models\Device;
use App\Models\Link;
use App\Models\LinkSuggestion;
use App\Services\Neighbors\Octets;
use Illuminate\Support\Facades\DB;

/**
 * Suggest which switch port a device is plugged into from the switches' forwarding tables and the
 * routers' ARP caches (#106), for hosts that don't speak LLDP: PCs, PLCs, printers, servers.
 *
 *  1. A device's MACs: what any ARP cache maps its mgmt_ip to, plus its LLDP chassis id when
 *     that's a MAC.
 *  2. Every port, on any other device, that has learned one of those MACs.
 *  3. Drop the uplinks: a port already linked (or LLDP-suggested) to some other device, or one that
 *     has learned another switch's MAC, carries traffic through rather than ending at a host.
 *  4. Of what's left, the port with the fewest MACs is where the host is: every port between
 *     it and the host sees at least as much. A tie between ports is ambiguous and suggests nothing.
 *
 * Only reads rows from recent discovery passes. Never draws a link: like the LLDP suggestions it
 * waits in the review queue.
 */
class SuggestHostLinks
{
    public function __construct(private RecordNeighbors $neighbors) {}

    /** @return int how many suggestions were added or refreshed */
    public function __invoke(): int
    {
        // Three passes, on top of the wait between reads of a slow device (MacReadSchedule).
        $passes = 3 * (int) config('mymate.poll.discover_interval', 600);
        $since = now()->subSeconds(max(3600, $passes + max(0, (int) config('mymate.neighbors.slow_interval', 3600))));

        // 1. Device => its MACs.
        $macsOf = [];
        $arp = DB::table('arp_entries as a')
            ->join('devices as d', 'd.mgmt_ip', '=', 'a.ip')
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
        $linkedTo = $this->linkedPorts();

        // 4. MAC count per candidate port, then pick per device.
        $counts = DB::table('fdb_entries')->where('seen_at', '>=', $since)
            ->whereIn('interface_id', $fdb->pluck('interface_id')->unique()->all())
            ->groupBy('interface_id')
            ->select('interface_id', DB::raw('count(distinct mac) as n'))
            ->pluck('n', 'interface_id');

        $candidates = [];
        foreach ($fdb as $e) {
            $host = $deviceOfMac[$e->mac];
            if ($host === 0 || $host === $e->device_id) {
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
            $n += $this->neighbors->suggest($switch, (int) array_key_first($ports), $host, null, 'fdb') ? 1 : 0;
        }

        return $n;
    }

    /**
     * Ports that already lead to a known device: an end of a drawn link, or of an LLDP / CDP /
     * MNDP suggestion. Interface id => [the device at the other end => true].
     *
     * @return array<int, array<int, true>>
     */
    private function linkedPorts(): array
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
        $add(LinkSuggestion::where('protocol', '!=', 'fdb')->toBase()->get($cols));

        return $out;
    }
}
