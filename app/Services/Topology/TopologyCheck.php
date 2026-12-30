<?php

namespace App\Services\Topology;

use App\Services\Neighbors\Octets;

/**
 * Checks what My Mate has recorded about where devices are plugged in (parents and links) against
 * what the network itself reports, for one group of devices that share a network (a site).
 *
 * Works on plain rows and touches no database, see App\Actions\Topology\CheckTopology for the
 * loading. How a device's place is worked out, strongest evidence first:
 *
 *  1. An LLDP report naming both ends. LLDP isn't forwarded by switches, so it means one cable.
 *     CDP and MNDP can be flooded across a whole network by gear that doesn't speak them, so they
 *     never place a device.
 *  2. MAC tables: a switch that has learned the device's MAC on a port other than its own uplink
 *     has the device behind that port. The nearest such switch is the one with none of the
 *     others behind it.
 *
 * A trunk (LACP group, bond) and its member ports are one place. LLDP names the member a cable is in
 * and MAC tables name the trunk, so every port is turned into its trunk as it's read; `wires` keeps
 * the members, to show.
 *
 * In MLAG one trunk's cables go to two switches acting as a pair, each with its own half of it. The
 * halves are one place too, with two legs: a device there is on both switches, either can be its
 * parent, and it should have a link to each.
 *
 * Two rules keep it honest. Missing evidence is never "wrong": a device that's down, or behind a
 * switch My Mate can't read, is "can't verify". And "wrong" needs the same answer from two reads
 * of the tables, because a single read can come back short.
 */
final class TopologyCheck
{
    public const TOP = 'top';

    public const VERIFIED = 'verified';

    public const WRONG = 'wrong';

    public const INCOMPLETE = 'incomplete';

    public const UNVERIFIED = 'unverified';

    /** Settled by hand: right though the network can't show it, meant to differ from it, or put aside. */
    public const CONFIRMED = 'confirmed';

    public const INTENDED = 'intended';

    public const DISMISSED = 'dismissed';

    public const SETTLED = [self::CONFIRMED, self::INTENDED, self::DISMISSED];

    /** What a finding rests on, for the ones good enough to accept without a second look. */
    public const STRONG = ['lldp', 'mlag', 'only_mac'];

    /** Types that should have a link; for a printer or a camera the parent is enough. */
    private const WANTS_LINK = ['router', 'switch', 'ap', 'server'];

    /** "Wrong" needs this many reads that agree. */
    public const READS_NEEDED = 2;

    /** Interfaces that aren't sockets. */
    private const VIRTUAL_PORT = '/^(lo|vlan|bridge|br-|ovpn|l2tp|pptp|sstp|wg|wireguard|gre|eoip|ipip|pppoe|veth|docker|tun|tap|null|dummy|vrrp|zerotier|<)/i';

    /** Named like a trunk, for devices whose trunks My Mate can't read (behind a remote agent, say). */
    private const TRUNK_NAME = '/^(trk|lag|bond|po\d|port-?channel|ae\d|team|lacp|agg)/i';

    /** The port a container is on. Its type over SNMP doesn't say: RouterOS gives VPNs and loopback the same one. */
    private const CONTAINER_PORT = '/^veth/i';

    /** A bridge spans the whole device, so a link recorded on it says nothing about the port. */
    private const BRIDGE_NAME = '/^bridge/i';

    /** MAC prefixes of virtual machines: VMware, Hyper-V, QEMU/KVM, Xen, Proxmox, Nutanix, VirtualBox. */
    private const VM_PREFIXES = ['00:50:56', '00:0c:29', '00:05:69', '00:1c:14', '00:15:5d', '52:54:00', '00:16:3e', 'bc:24:11', '50:6b:8d', '08:00:27'];

    /** The Dude import numbers its placeholder ports from here. */
    private const STUB_IF_BASE = 1_000_000;

    /** @var array<int, true> the real routers of the group */
    private array $routers = [];

    /** @var array<int, array<string, true>> device => its MACs */
    private array $macs = [];

    /** @var array<string, int> MAC => the one device it belongs to; 0 when several claim it */
    private array $owner = [];

    /** @var array<string, true> MACs that answer for a gateway address (x.x.x.1) */
    private array $gateway = [];

    /** @var array<int, array<string, true>> router => MACs numbered next to its own: its other ports */
    private array $routerMacs = [];

    /** @var array<string, true> other MACs that are probably a router's */
    private array $nearRouter = [];

    /** @var array<int, array<int, array<string, true>>> switch => port => MACs learned there */
    private array $table = [];

    /** @var array<int, string> device => when its MAC table was read */
    private array $tableAt = [];

    /** @var array<int, ?int> switch => the port that leads to the router */
    private array $uplink = [];

    /** @var array<int, array<int, int>> device => switch => the port it's behind there */
    private array $seen = [];

    /** @var array<int, array<int, array{cables: list<array{port: ?int, own: ?int, port_name: ?string}>, wires: list<array{port: ?int, own: ?int, port_name: ?string}>, at: string}>> device => what LLDP says it's plugged into: each wire, and each cable, which is a trunk's wires together */
    private array $direct = [];

    /** @var array<int, array{other: int, known: bool, sure: bool}> trunk => the other half of it, in MLAG. `known` from the switches' own settings, else worked out; `sure` unless that was from MACs alone */
    private array $half = [];

    /** @var array<int, array<int, array<int, true>>> switch => the other switch of its MLAG pair => the ports between them */
    private array $peers = [];

    /** @var array<int, ?array<string, mixed>> device => where it was found */
    private array $found = [];

    /** @var array<int, list<object>> device => its links */
    private array $linksOf = [];

    /** @var array<int, int> hops from a router along the recorded links */
    private array $depth = [];

    /** @var array<int, list<object>> */
    private array $portsOf = [];

    /** @var array<int, list<object>> trunk => its member ports */
    private array $membersOf = [];

    /** @var array<int, array{record: array<string, mixed>, found: ?array{key: string, text: string}, result: string}> what a mark made now would rest on */
    private array $snapshots = [];

    /** @var list<int> devices whose mark no longer fits what's recorded */
    private array $lapsed = [];

    /**
     * @param  array<int, object>  $devices  id => {id, name, type, status, paused, polled, ip, parent_id, chassis, group, error}.
     *                                       Devices of other groups that a parent or link names are here too.
     * @param  string  $group  the group being checked
     * @param  iterable<object>  $fdb  {device_id, interface_id, mac, seen_at}
     * @param  iterable<object>  $arp  {device_id, ip, mac}
     * @param  array<int, object>  $ports  id => {id, device_id, if_index, name, description, oper_status, speed_mbps, bps_in, bps_out, is_aggregate, members_complete, aggregate_interface_id, trunk_seen_up_at, mlag_id, mlag_peer_port}
     * @param  iterable<object>  $links  {id, a_device_id, a_interface_id, b_device_id, b_interface_id}
     * @param  iterable<object>  $neighbors  current LLDP reports {device_id, interface_id, remote_device_id, remote_ports, seen_at}
     * @param  array<int, object>  $reads  device => {signature, reads}
     * @param  array<int, object>  $marks  device => {kind, note, place, snapshot, user, at}, what was settled by hand
     */
    public function __construct(
        private array $devices,
        private string $group,
        private iterable $fdb,
        private iterable $arp,
        private array $ports,
        private iterable $links,
        private iterable $neighbors,
        private array $reads = [],
        private array $marks = [],
    ) {}

    /** @return array{devices: list<array<string, mixed>>, limits: list<array<string, mixed>>, counts: array<string, int>, read_from: ?string, read_to: ?string} */
    public function run(): array
    {
        foreach ($this->ports as $p) {
            $this->portsOf[(int) $p->device_id][] = $p;
            if (($p->aggregate_interface_id ?? null) !== null) {
                $this->membersOf[(int) $p->aggregate_interface_id][] = $p;
            }
        }
        $this->findRouters();
        $this->findMacs();
        $this->readTables();
        $this->findPairs();
        $this->readNeighbors();
        $this->indexLinks();
        foreach ($this->members() as $id => $d) {
            $this->found[$id] = $this->place($id);
        }

        $rows = [];
        foreach ($this->members() as $id => $d) {
            $rows[$id] = $this->judge($id);
        }
        foreach ($this->treeParents() as $id => $parent) {
            $rows[$id]['tree_parent_id'] = $parent;
        }

        return [
            'devices' => array_values($rows),
            'limits' => $this->limits(),
            'counts' => self::tally(array_column($rows, 'result')),
            'read_from' => $this->tableAt === [] ? null : min($this->tableAt),
            'read_to' => $this->tableAt === [] ? null : max($this->tableAt),
        ];
    }

    /**
     * How many devices got each result. The ones settled by hand count as one, whatever was decided.
     *
     * @param  iterable<string>  $results
     * @return array<string, int>
     */
    public static function tally(iterable $results): array
    {
        $counts = array_fill_keys([self::TOP, self::VERIFIED, self::WRONG, self::INCOMPLETE, self::UNVERIFIED, 'settled'], 0);
        foreach ($results as $r) {
            $counts[in_array($r, self::SETTLED, true) ? 'settled' : $r]++;
        }

        return $counts;
    }

    /**
     * What's recorded and found for a device, for a mark to be held against later. Call after run().
     *
     * @return ?array{record: array<string, mixed>, found: ?array{key: string, text: string}, result: string}
     */
    public function snapshot(int $id): ?array
    {
        return $this->snapshots[$id] ?? null;
    }

    /**
     * The devices whose mark is about something that is no longer recorded. Call after run().
     *
     * @return list<int>
     */
    public function lapsed(): array
    {
        return $this->lapsed;
    }

    /**
     * What identifies where each device was found, and when that was read, for the two-reads rule.
     * Call after run().
     *
     * @return array<int, array{signature: string, at: string}>
     */
    public function signatures(): array
    {
        $out = [];
        foreach ($this->found as $id => $f) {
            if ($f !== null && $f['at'] !== null) {
                $out[$id] = ['signature' => $this->placeKey($f), 'at' => $f['at']];
            }
        }

        return $out;
    }

    /**
     * The other MACs on the port a device was found on, and whose they are: devices first, then the ones
     * with an address, then the bare ones. A device with several there is listed once. What the device
     * has behind itself is only counted. Call after run().
     *
     * @return ?array{device: array<string, mixed>, port: ?string, count: int, behind: int, at: ?string, rows: list<array{device: ?array<string, mixed>, macs: list<string>, ips: list<string>, made_up: bool}>}
     */
    public function portMacs(int $id): ?array
    {
        $f = $this->found[$id] ?? null;
        if ($f === null) {
            return null;
        }
        ['macs' => $macs, 'behind' => $behind] = $this->sharing($id);
        $ips = [];
        foreach ($this->arp as $a) {
            $ips[strtolower($a->mac)][$a->ip] = true;
        }
        $devices = $others = [];
        foreach ($macs as $mac) {
            // One that several devices claim is listed with each: it's the address of all of them.
            $who = array_keys(array_filter($this->members(), fn (int $x) => isset($this->macs[$x][$mac]) || isset($this->routerMacs[$x][$mac]), ARRAY_FILTER_USE_KEY));
            foreach ($who as $x) {
                $devices[$x][] = $mac;
            }
            if ($who === []) {
                $at = array_keys($ips[$mac] ?? []);
                usort($at, strnatcmp(...));
                $others[] = ['device' => null, 'macs' => [$mac], 'ips' => $at, 'made_up' => (hexdec($mac[1]) & 2) !== 0 && ! self::isVmMac($mac)];
            }
        }
        $rows = array_map(fn (int $x) => ['device' => $this->ref($x), 'macs' => $devices[$x], 'ips' => [], 'made_up' => false], array_keys($devices));
        usort($rows, fn (array $a, array $b) => strnatcasecmp($a['device']['name'], $b['device']['name']));
        usort($others, fn (array $a, array $b) => [$a['ips'] === []] <=> [$b['ips'] === []] ?: strnatcmp($a['ips'][0] ?? $a['macs'][0], $b['ips'][0] ?? $b['macs'][0]));

        return [
            'device' => $this->ref($f['device']),
            'port' => $this->portName($f['port']) ?? $f['port_name'],
            'count' => count($macs),
            'behind' => $behind,
            'at' => $this->tableAt[$f['device']] ?? null,
            'rows' => [...$rows, ...$others],
        ];
    }

    /** @return list<string> a device's own MACs, the ones seen on the port it was found on first */
    private function ownMacs(int $id): array
    {
        $macs = array_map(strval(...), array_keys($this->macs[$id] ?? []));
        $here = [];
        foreach ($this->legs($this->found[$id] ?? null) as $on => $port) {
            $here += $port !== null ? ($this->table[$on][$port] ?? []) : [];
        }
        usort($macs, fn (string $a, string $b) => [! isset($here[$a]), $a] <=> [! isset($here[$b]), $b]);

        return $macs;
    }

    /**
     * The other MACs where a device was found, on both halves of an MLAG trunk, and how many more there
     * are only because they're behind the device itself.
     *
     * @return array{macs: list<string>, behind: int}
     */
    private function sharing(int $id): array
    {
        $there = [];
        foreach ($this->legs($this->found[$id] ?? null) as $on => $port) {
            $there += $port !== null ? ($this->table[$on][$port] ?? []) : [];
        }
        $there = array_diff_key($there, $this->macs[$id] ?? [], $this->routerMacs[$id] ?? []);
        $own = ($this->uplink[$id] ?? null) !== null ? array_diff_key($this->table[$id] ?? [], [$this->uplink[$id] => true]) : [];
        $macs = array_keys(array_diff_key($there, ...array_values($own)));
        sort($macs);

        return ['macs' => $macs, 'behind' => count($there) - count($macs)];
    }

    /** @param  array<string, mixed>  $found */
    private static function signature(array $found): string
    {
        return $found['device'].':'.($found['port'] ?? '');
    }

    /** The same place whichever leg of an MLAG trunk it was found on, so the reads still agree. */
    private function placeKey(array $f): string
    {
        $half = $f['port'] !== null ? ($this->half[$f['port']] ?? null) : null;

        return $half === null ? self::signature($f) : 'mlag:'.min($f['port'], $half['other']).':'.max($f['port'], $half['other']);
    }

    /**
     * The switches a found device is on, and the port on each: one, or the two legs of an MLAG trunk.
     *
     * @return array<int, ?int> device => port, the one it was found on first
     */
    private function legs(?array $f): array
    {
        if ($f === null) {
            return [];
        }
        $other = $f['port'] !== null ? ($this->half[$f['port']]['other'] ?? null) : null;

        return [$f['device'] => $f['port']] + ($other !== null ? [(int) $this->ports[$other]->device_id => $other] : []);
    }

    /** @return array<int, object> the group's own devices */
    private function members(): array
    {
        return array_filter($this->devices, fn (object $d) => $d->group === $this->group);
    }

    private function isMember(int $id): bool
    {
        return isset($this->devices[$id]) && $this->devices[$id]->group === $this->group;
    }

    private function type(int $id): string
    {
        return $this->devices[$id]->type ?? 'unknown';
    }

    /**
     * By type, or because it acts like one: MACs learned on several ports. UniFi switches are detected
     * as servers (net-snmp on Linux).
     */
    private function isSwitch(int $id): bool
    {
        return match ($this->type($id)) {
            'switch' => true,
            'router', 'ap', 'internet' => false,
            default => count($this->table[$id] ?? []) > 1,
        };
    }

    // --- Reading the evidence ---------------------------------------------------------------

    /**
     * The group's routers. A "router" with a single socket is a virtual machine running a router's
     * software (a DNS responder, a spare), not the way out, as long as there's a real one. So is one
     * whose ports aren't known and that has a virtual machine's MAC, unless it's somebody's gateway.
     */
    private function findRouters(): void
    {
        $single = $vmIps = $gateways = [];
        foreach ($this->arp as $a) {
            $mac = strtolower($a->mac);
            if (self::isVmMac($mac)) {
                $vmIps[$a->ip] = $mac;
                if (str_ends_with($a->ip, '.1')) {
                    $gateways[$mac] = true;
                }
            }
        }
        foreach ($this->members() as $id => $d) {
            if ($d->type !== 'router') {
                continue;
            }
            $sockets = array_filter($this->portsOf[$id] ?? [], fn (object $p) => ! self::isPlaceholder($p) && preg_match(self::VIRTUAL_PORT, (string) $p->name) !== 1);
            $mac = $vmIps[$d->ip] ?? null;
            if (count($sockets) === 1 || ($sockets === [] && $mac !== null && ! isset($gateways[$mac]))) {
                $single[$id] = true;
            } else {
                $this->routers[$id] = true;
            }
        }
        if ($this->routers === []) {
            $this->routers = $single;
        }
    }

    private function findMacs(): void
    {
        $byIp = [];
        foreach ($this->members() as $id => $d) {
            if ($d->ip) {
                $byIp[$d->ip][] = $id;
            }
        }
        $claim = function (int $id, string $mac): void {
            $this->macs[$id][$mac] = true;
            $this->owner[$mac] = isset($this->owner[$mac]) && $this->owner[$mac] !== $id ? 0 : $id;
        };
        foreach ($this->arp as $a) {
            $ids = $byIp[$a->ip] ?? [];
            if (count($ids) === 1) {
                $claim($ids[0], strtolower($a->mac));
            }
        }
        foreach ($this->members() as $id => $d) {
            if (($mac = Octets::mac($d->chassis)) !== null) {
                $claim($id, $mac);
            }
        }
        $this->settleClusters();

        // A router has a MAC per port, and only one of them is its management address's. The
        // gateway addresses in its network, and MACs numbered next to its own, are taken as its
        // too, unless another device is known to own them.
        $all = [];
        foreach ($this->arp as $a) {
            $all[strtolower($a->mac)] = true;
        }
        foreach ($this->fdb as $f) {
            $all[strtolower($f->mac)] = true;
        }
        foreach (array_keys($this->routers) as $r) {
            $ip = (string) $this->devices[$r]->ip;
            $net = $ip !== '' ? implode('.', array_slice(explode('.', $ip), 0, 2)).'.' : null;
            foreach ($this->arp as $a) {
                $mac = strtolower($a->mac);
                $gateway = str_ends_with($a->ip, '.1');
                if ($a->ip === $ip && ($gateway || count($this->routers) === 1) && $this->owner[$mac] === $r) {
                    $this->gateway[$mac] = true;
                } elseif ($net !== null && $gateway && str_starts_with($a->ip, $net) && ! isset($this->owner[$mac])) {
                    $this->gateway[$mac] = true;
                }
            }
            foreach (array_keys($this->macs[$r] ?? []) as $mac) {
                if ($this->owner[$mac] === $r) {
                    $this->nearRouter[$mac] = true;
                }
            }
            $own = Octets::mac($this->devices[$r]->chassis);
            if ($own !== null) {
                foreach (array_keys($all) as $mac) {
                    if (! isset($this->owner[$mac]) && abs(self::number($mac) - self::number($own)) <= 32) {
                        $this->routerMacs[$r][$mac] = true;
                        $this->nearRouter[$mac] = true;
                    }
                }
            }
        }
    }

    /**
     * A cluster's address is answered by one of its machines, with that machine's own MAC, so the MAC is
     * the machine's. The cluster is the one with other virtual machines recorded on it. When that
     * doesn't leave exactly one owner, the MAC stays nobody's.
     */
    private function settleClusters(): void
    {
        $runs = []; // device => the virtual machines recorded on it
        foreach ($this->members() as $id => $d) {
            if ($d->parent_id !== null && $d->parent_id !== $id && $this->isVm($id)) {
                $runs[$d->parent_id][] = $id;
            }
        }
        foreach ($this->owner as $mac => $who) {
            if ($who !== 0 || ! self::isVmMac((string) $mac)) {
                continue;
            }
            $claims = array_keys(array_filter($this->members(), fn (int $x) => isset($this->macs[$x][$mac]), ARRAY_FILTER_USE_KEY));
            $own = array_values(array_filter($claims, fn (int $x) => array_diff($runs[$x] ?? [], $claims) === []));
            if (count($own) === 1) {
                $this->owner[$mac] = $own[0];
            }
        }
    }

    /** The trunk a port is a member of, else the port itself. */
    private function whole(?int $port): ?int
    {
        $trunk = $port !== null ? ($this->ports[$port]->aggregate_interface_id ?? null) : null;

        return $trunk !== null && isset($this->ports[(int) $trunk]) ? (int) $trunk : $port;
    }

    private function isTrunk(int $port): bool
    {
        $p = $this->ports[$port] ?? null;

        return $p !== null && (($p->is_aggregate ?? false) || preg_match(self::TRUNK_NAME, (string) $p->name) === 1);
    }

    /** Whether all of a trunk's members are known, so that any other port certainly isn't one. */
    private function membersKnown(int $trunk): bool
    {
        return ($this->ports[$trunk]->members_complete ?? null) === true;
    }

    private static function number(string $mac): int
    {
        return (int) hexdec(str_replace(':', '', $mac));
    }

    /** The MAC tables: each switch's uplink, and which devices are behind which of its other ports. */
    private function readTables(): void
    {
        foreach ($this->fdb as $f) {
            $id = (int) $f->device_id;
            if ($this->isMember($id)) {
                $this->table[$id][$this->whole((int) $f->interface_id)][strtolower($f->mac)] = true;
                $this->tableAt[$id] = max($this->tableAt[$id] ?? '', (string) $f->seen_at);
            }
        }

        // A switch's uplink is the port that has learned the gateway's MAC, else the one with a router
        // as its LLDP neighbour, else one with a MAC that's probably a router's. In that order,
        // because a site can have more routers than the one that's its way out: a lab router behind an
        // access switch, or a second cable to the main one. Of several, the one with the most MACs.
        $toRouter = [];
        foreach ($this->neighbors as $n) {
            if ($n->interface_id !== null && isset($this->routers[(int) $n->remote_device_id])) {
                $toRouter[(int) $n->device_id][$this->whole((int) $n->interface_id)] = true;
            }
        }
        foreach ($this->table as $id => $ports) {
            if (isset($this->routers[$id])) {
                continue;
            }
            $having = fn (array $wanted) => array_filter($ports, fn (array $macs) => array_intersect_key($macs, $wanted) !== []);
            $candidates = $having($this->gateway) ?: array_intersect_key($ports, $toRouter[$id] ?? []) ?: $having($this->nearRouter);
            uasort($candidates, fn (array $a, array $b) => count($b) <=> count($a));
            $this->uplink[$id] = array_key_first($candidates);
        }

        foreach ($this->table as $id => $ports) {
            $router = isset($this->routers[$id]);
            if (! $router && $this->uplink[$id] === null) {
                continue; // can't tell which side of this switch anything is on
            }
            foreach ($ports as $port => $macs) {
                if (! $router && $port === $this->uplink[$id]) {
                    continue;
                }
                foreach (array_keys($macs) as $mac) {
                    $who = $this->owner[$mac] ?? 0;
                    if ($who !== 0 && $who !== $id && ! isset($this->routers[$who])) {
                        $this->seen[$who][$id] = $port;
                    }
                }
            }
        }
    }

    /**
     * MLAG pairs: which trunks are two halves of one, and which ports join the pair.
     *
     * Known where both switches were read over the RouterOS API: the port each calls its peer port has
     * the other at the far end, and the halves share an id. (The id alone won't do, two pairs can use
     * the same one.) Elsewhere it's worked out, for two switches cabled to each other: one trunk whose
     * members land on both, or a MAC that both have on a trunk.
     */
    private function findPairs(): void
    {
        $between = []; // device => device => the ports LLDP has between them
        $lands = [];   // trunk => switch => the trunk there that one of its members is plugged into
        foreach ($this->neighbors as $n) {
            [$d, $r] = [(int) $n->device_id, (int) $n->remote_device_id];
            if ($d === $r || ! $this->isMember($d) || ! $this->isMember($r)) {
                continue;
            }
            $here = $this->whole($n->interface_id !== null ? (int) $n->interface_id : null);
            $there = $this->whole($this->portNamed($r, is_string($n->remote_ports) ? (array) json_decode($n->remote_ports, true) : []));
            foreach ([[$d, $here, $r, $there], [$r, $there, $d, $here]] as [$x, $port, $y, $far]) {
                $between[$x][$y] ??= [];
                if ($port !== null) {
                    $between[$x][$y][$port] = true;
                    if ($far !== null && $this->isTrunk($port) && $this->isTrunk($far)) {
                        $lands[$port][$y][$far] = true;
                    }
                }
            }
        }

        $ids = $peerPorts = [];
        foreach ($this->ports as $id => $p) {
            $d = (int) $p->device_id;
            if (($p->mlag_id ?? null) !== null) {
                $ids[$d][(int) $p->mlag_id] = (int) $id;
            }
            if ($p->mlag_peer_port ?? false) {
                $peerPorts[$d][$this->whole((int) $id)] = true;
            }
        }
        foreach ($peerPorts as $a => $ports) {
            foreach ($between[$a] ?? [] as $b => $cables) {
                if (array_intersect_key($cables, $ports) === [] || isset($this->peers[$a][$b])) {
                    continue;
                }
                foreach (array_intersect_key($ids[$a] ?? [], $ids[$b] ?? []) as $id => $port) {
                    $this->join($port, $ids[$b][$id], true, true, $ports, $peerPorts[$b] ?? $between[$b][$a]);
                }
            }
        }

        foreach ($lands as $at) {
            if (count($at) !== 2 || max(array_map('count', $at)) > 1) {
                continue;
            }
            [$a, $b] = array_keys($at);
            [$p, $q] = [array_key_first($at[$a]), array_key_first($at[$b])];
            if (isset($between[$a][$b]) && ! isset($this->half[$p]) && ! isset($this->half[$q])) {
                $this->join($p, $q, false, true, $between[$a][$b], $between[$b][$a]);
            }
        }

        $shared = [];
        foreach ($this->seen as $on) {
            foreach ($on as $a => $p) {
                foreach ($on as $b => $q) {
                    if ($a < $b && isset($between[$a][$b]) && $this->isTrunk($p) && $this->isTrunk($q)
                        && ! isset($between[$a][$b][$p]) && ! isset($between[$b][$a][$q])) {
                        $shared[$p][$q] = $shared[$q][$p] = [$a, $b];
                    }
                }
            }
        }
        foreach ($shared as $p => $others) {
            $q = array_key_first($others);
            if (count($others) === 1 && count($shared[$q]) === 1 && ! isset($this->half[$p]) && ! isset($this->half[$q])) {
                [$a, $b] = [(int) $this->ports[$p]->device_id, (int) $this->ports[$q]->device_id];
                $this->join($p, $q, false, false, $between[$a][$b], $between[$b][$a]);
            }
        }

        // Each switch of a pair learns what the other has over the cable between them. That says
        // nothing about where a device is when the other one has it on a port of its own, or, for
        // the other switch itself, when that isn't its way to the router.
        $was = $this->seen;
        foreach ($was as $who => $on) {
            foreach ($on as $a => $port) {
                foreach ($this->peers[$a] ?? [] as $b => $ports) {
                    $own = $who === $b ? ($this->uplink[$b] ?? null) : ($on[$b] ?? null);
                    if (isset($ports[$port]) && $own !== null && ! isset($this->peers[$b][$a][$own])) {
                        unset($this->seen[$who][$a]);
                    }
                }
            }
        }
    }

    /**
     * @param  array<int, true>  $pPeers  the ports from $p's switch to $q's
     * @param  array<int, true>  $qPeers  and back
     */
    private function join(int $p, int $q, bool $known, bool $sure, array $pPeers, array $qPeers): void
    {
        [$a, $b] = [(int) $this->ports[$p]->device_id, (int) $this->ports[$q]->device_id];
        $this->half[$p] = ['other' => $q, 'known' => $known, 'sure' => $sure];
        $this->half[$q] = ['other' => $p, 'known' => $known, 'sure' => $sure];
        $this->peers[$a][$b] = ($this->peers[$a][$b] ?? []) + $pPeers;
        $this->peers[$b][$a] = ($this->peers[$b][$a] ?? []) + $qPeers;
    }

    /** LLDP reports, turned into "this device is plugged into that one". */
    private function readNeighbors(): void
    {
        foreach ($this->neighbors as $n) {
            $d = (int) $n->device_id;
            $r = (int) $n->remote_device_id;
            if ($d === $r || ! $this->isMember($d) || ! $this->isMember($r)) {
                continue;
            }
            $here = $n->interface_id !== null ? (int) $n->interface_id : null;
            $names = is_string($n->remote_ports) ? (array) json_decode($n->remote_ports, true) : [];
            $there = $this->portNamed($r, $names);
            $below = fn (int $child, int $up) => $child === $d
                ? $this->addWire($child, $up, $there, $here, $names[0] ?? null, (string) $n->seen_at)
                : $this->addWire($child, $up, $here, $there, null, (string) $n->seen_at);
            [$hereWhole, $thereWhole] = [$this->whole($here), $this->whole($there)];

            $dRouter = isset($this->routers[$d]);
            $rRouter = isset($this->routers[$r]);
            if (isset($this->peers[$d][$r]) && ! $dRouter && ! $rRouter) {
                // An MLAG pair is side by side, unless one gets to the router through the other.
                if (isset($this->peers[$d][$r][$this->uplink[$d] ?? 0])) {
                    $below($d, $r);
                } elseif (isset($this->peers[$r][$d][$this->uplink[$r] ?? 0])) {
                    $below($r, $d);
                }
            } elseif ($dRouter && $rRouter) {
                // Between routers nothing says which is upstream: take what's recorded.
                if ($this->devices[$d]->parent_id === $r) {
                    $below($d, $r);
                } elseif ($this->devices[$r]->parent_id === $d) {
                    $below($r, $d);
                }
            } elseif ($dRouter) {
                $this->routerBehind($d, $r, $thereWhole) ? $below($d, $r) : $below($r, $d);
            } elseif ($rRouter) {
                $this->routerBehind($r, $d, $hereWhole) ? $below($r, $d) : $below($d, $r);
            } elseif (isset($this->seen[$d][$r]) !== isset($this->seen[$r][$d])) {
                isset($this->seen[$d][$r]) ? $below($d, $r) : $below($r, $d);
            } elseif ($this->isSwitch($r) && ! $this->isSwitch($d)) {
                $below($d, $r);
            } elseif ($this->isSwitch($d) && ! $this->isSwitch($r)) {
                $below($r, $d);
            } elseif ($hereWhole !== null && ($this->uplink[$d] ?? null) !== null && isset($this->table[$d][$hereWhole])) {
                $hereWhole === $this->uplink[$d] ? $below($d, $r) : $below($r, $d);
            } elseif ($thereWhole !== null && ($this->uplink[$r] ?? null) !== null && isset($this->table[$r][$thereWhole])) {
                $thereWhole === $this->uplink[$r] ? $below($r, $d) : $below($d, $r);
            }
        }
        foreach ($this->direct as $child => $ups) {
            foreach ($ups as $up => $n) {
                $this->direct[$child][$up]['cables'] = $this->bundle($n['wires']);
            }
        }
    }

    /**
     * Whether a router is plugged in behind a switch, not the other way round: it's on a port that
     * isn't the switch's uplink, and the uplink doesn't lead to it too (which a second cable to the
     * main router would).
     */
    private function routerBehind(int $router, int $switch, ?int $port): bool
    {
        $uplink = $this->uplink[$switch] ?? null;
        if ($uplink === null || count($this->routers) === 1) {
            return false;
        }
        $macs = ($this->routerMacs[$router] ?? []) + array_filter($this->macs[$router] ?? [], fn (string $mac) => $this->owner[$mac] === $router, ARRAY_FILTER_USE_KEY);
        foreach ($port === null ? $this->table[$switch] : [] as $p => $learned) {
            if (array_intersect_key($learned, $macs) !== []) {
                $port = $p;
                break;
            }
        }

        return $port !== null && $port !== $uplink && isset($this->table[$switch][$port])
            && array_intersect_key($this->table[$switch][$uplink], $macs) === [];
    }

    /** One wire reported from one end, or from the other end too: the two reports are matched by a port they share. */
    private function addWire(int $child, int $up, ?int $port, ?int $own, ?string $portName, string $at): void
    {
        $wires = $this->direct[$child][$up]['wires'] ?? [];
        $new = ['port' => $port, 'own' => $own, 'port_name' => $portName];
        $match = array_find_key($wires, fn (array $w) => self::sharesEnd($w, $new) && self::fits($w['port'], $port) && self::fits($w['own'], $own));
        if ($match === null) {
            $wires[] = $new;
        } else {
            foreach ($new as $k => $v) {
                $wires[$match][$k] ??= $v;
            }
        }
        $this->direct[$child][$up] = ['cables' => [], 'wires' => $wires, 'at' => max($at, $this->direct[$child][$up]['at'] ?? '')];
    }

    /**
     * The wires between two devices, with a trunk's put together as one cable between the trunks. When
     * the members at one end aren't known to be a trunk, that end is left open: the wires share a trunk
     * at the other end, so they are one there too, but which one isn't known.
     *
     * @param  list<array{port: ?int, own: ?int, port_name: ?string}>  $wires
     * @return list<array{port: ?int, own: ?int, port_name: ?string}>
     */
    private function bundle(array $wires): array
    {
        $cables = [];
        $open = []; // cable => the ends that can't be named
        foreach ($wires as $w) {
            $new = ['port' => $this->whole($w['port']), 'own' => $this->whole($w['own']), 'port_name' => $w['port_name']];
            // Two different trunks at one end are two cables, even when the other end is shared: a
            // firewall pair has one trunk of its own to a different trunk of the switch for each unit.
            $loose = fn (?int $a, ?int $b) => self::fits($a, $b) || (! $this->isTrunk($a) && ! $this->isTrunk($b));
            $match = array_find_key($cables, fn (array $c) => self::sharesEnd($c, $new) && (
                (self::fits($c['port'], $new['port']) && self::fits($c['own'], $new['own']))
                || ($new['port'] !== null && $c['port'] === $new['port'] && $this->isTrunk($new['port']) && $loose($c['own'], $new['own']))
                || ($new['own'] !== null && $c['own'] === $new['own'] && $this->isTrunk($new['own']) && $loose($c['port'], $new['port']))
            ));
            if ($match === null) {
                $cables[] = $new;

                continue;
            }
            foreach (['port', 'own'] as $end) {
                if (! self::fits($cables[$match][$end], $new[$end])) {
                    $open[$match][$end] = true;
                } else {
                    $cables[$match][$end] ??= $new[$end];
                }
            }
            $cables[$match]['port_name'] ??= $new['port_name'];
        }
        foreach ($open as $i => $ends) {
            foreach (array_keys($ends) as $end) {
                $cables[$i][$end] = null;
                if ($end === 'port') {
                    $cables[$i]['port_name'] = null; // one member's name, not the trunk's
                }
            }
        }

        return $cables;
    }

    private static function fits(?int $a, ?int $b): bool
    {
        return $a === null || $b === null || $a === $b;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private static function sharesEnd(array $a, array $b): bool
    {
        return ($b['port'] !== null && $a['port'] === $b['port']) || ($b['own'] !== null && $a['own'] === $b['own']);
    }

    /**
     * The cable that carries a device's traffic, out of the ones LLDP reports to the same upstream:
     * the one on its uplink port, or on the port its MAC is learned on. A port that can't be matched
     * up is left out rather than guessed.
     *
     * @return array{port: ?int, own: ?int, port_name: ?string}
     */
    private function mainCable(int $id, int $up): array
    {
        $cables = $this->direct[$id][$up]['cables'];
        $own = $this->uplink[$id] ?? null;
        $port = $this->seen[$id][$up] ?? null;
        $only = fn (string $end) => count($v = array_unique(array_filter(array_column($cables, $end)))) === 1 ? reset($v) : null;
        foreach ($cables as $c) {
            if (($own !== null && $c['own'] === $own) || ($port !== null && $c['port'] === $port)) {
                return ['port' => $c['port'] ?? $port ?? $only('port'), 'own' => $c['own'] ?? $own, 'port_name' => $c['port_name']];
            }
        }

        return ['port' => $port ?? $only('port'), 'own' => $only('own') ?? $own, 'port_name' => count($cables) === 1 ? $cables[0]['port_name'] : null];
    }

    /** @param  list<string>  $names */
    private function portNamed(int $device, array $names): ?int
    {
        foreach ($names as $name) {
            $want = strtolower(trim((string) $name));
            foreach (['name', 'description'] as $field) {
                $hit = array_values(array_filter($this->portsOf[$device] ?? [], fn (object $p) => strtolower(trim((string) $p->{$field})) === $want));
                if (count($hit) === 1) {
                    return (int) $hit[0]->id;
                }
            }
            if (ctype_digit($want)) {
                foreach ($this->portsOf[$device] ?? [] as $p) {
                    if ((int) $p->if_index === (int) $want) {
                        return (int) $p->id;
                    }
                }
            }
        }

        return null;
    }

    private function indexLinks(): void
    {
        $next = [];
        foreach ($this->links as $l) {
            $a = (int) $l->a_device_id;
            $b = (int) $l->b_device_id;
            if ($a === $b) {
                continue;
            }
            $this->linksOf[$a][] = (object) ['id' => (int) $l->id, 'far' => $b, 'own_port' => $l->a_interface_id, 'far_port' => $l->b_interface_id];
            $this->linksOf[$b][] = (object) ['id' => (int) $l->id, 'far' => $a, 'own_port' => $l->b_interface_id, 'far_port' => $l->a_interface_id];
            $next[$a][] = $b;
            $next[$b][] = $a;
        }
        $queue = array_keys($this->routers);
        $this->depth = array_fill_keys($queue, 0);
        for ($i = 0; $i < count($queue); $i++) {
            foreach ($next[$queue[$i]] ?? [] as $n) {
                if (! isset($this->depth[$n]) && $this->isMember($n)) {
                    $this->depth[$n] = $this->depth[$queue[$i]] + 1;
                    $queue[] = $n;
                }
            }
        }
    }

    // --- Where a device is ------------------------------------------------------------------

    /**
     * The switch (or router) and port a device is plugged into, as far as the network shows.
     *
     * `sure` is false when it only fits: a switch that no other readable switch has behind it, so
     * it's taken to be on the router. That can confirm what's recorded, never contradict it.
     *
     * @return ?array{device: int, port: ?int, port_name: ?string, own: ?int, by: string, sure: bool, at: ?string, others: int}
     */
    private function place(int $id): ?array
    {
        $nearest = $this->nearest($id);
        $direct = $this->direct[$id] ?? [];
        $recorded = array_flip(array_column($this->linksOf[$id] ?? [], 'far'));
        if (($p = $this->devices[$id]->parent_id) !== null) {
            $recorded[$p] = true;
        }
        if ($direct !== []) {
            // With several LLDP upstreams (a ring, a standby path, more than one router) prefer the one
            // the MACs go through, then the one that's recorded.
            $likely = array_intersect_key($direct, array_flip($nearest)) ?: $direct;
            $up = array_key_first(array_intersect_key($likely, $recorded) ?: $likely);
            $cable = $this->mainCable($id, $up);

            return [
                'device' => $up, 'port' => $cable['port'], 'port_name' => $cable['port_name'], 'own' => $cable['own'],
                'by' => 'lldp', 'sure' => true, 'at' => $direct[$up]['at'], 'others' => 0,
            ];
        }
        if (isset($this->routers[$id])) {
            return null;
        }
        if (count($nearest) === 2 && $this->areHalves($this->seen[$id][$nearest[0]], $this->seen[$id][$nearest[1]])) {
            sort($nearest);
            $nearest = array_slice(array_values(array_filter($nearest, fn (int $s) => isset($recorded[$s]))) ?: $nearest, 0, 1);
        }
        if (count($nearest) === 1) {
            $up = $nearest[0];
            $port = $this->seen[$id][$up];
            // What a switch has behind it comes in on the same port, and says nothing against it.
            $behind = ($this->uplink[$id] ?? null) !== null ? array_diff_key($this->table[$id] ?? [], [$this->uplink[$id] => true]) : [];
            $others = count(array_diff_key($this->table[$up][$port], $this->macs[$id] ?? [], ...array_values($behind)));

            return ['device' => $up, 'port' => $port, 'port_name' => null, 'own' => $this->uplink[$id] ?? null, 'by' => 'mac', 'sure' => $this->half[$port]['sure'] ?? true, 'at' => $this->tableAt[$up], 'others' => $others];
        }
        if ($nearest === [] && ($this->uplink[$id] ?? null) !== null && count($this->routers) === 1 && ! isset($this->seen[$id])) {
            return ['device' => array_key_first($this->routers), 'port' => null, 'port_name' => null, 'own' => $this->uplink[$id], 'by' => 'gateway', 'sure' => false, 'at' => $this->tableAt[$id], 'others' => 0];
        }

        return null;
    }

    private function areHalves(?int $p, ?int $q): bool
    {
        return $p !== null && $q !== null && ($this->half[$p]['other'] ?? null) === $q;
    }

    /** Found on the same port, or on the two halves of one MLAG trunk. */
    private function samePlace(array $a, array $b): bool
    {
        return ($a['device'] === $b['device'] && $a['port'] === $b['port']) || $this->areHalves($a['port'], $b['port']);
    }

    /** @return list<int> the switches that see a device and have no other such switch behind them */
    private function nearest(int $id): array
    {
        $see = array_keys($this->seen[$id] ?? []);

        return array_values(array_filter($see, function (int $s) use ($see, $id) {
            foreach ($see as $other) {
                if ($other !== $s && ! $this->areHalves($this->seen[$id][$s], $this->seen[$id][$other]) && $this->isAbove($s, $other)) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** Whether one switch is upstream of another, by its MAC table or along LLDP cables. */
    private function isAbove(int $upper, int $lower): bool
    {
        if (isset($this->seen[$lower][$upper])) {
            return true;
        }
        $path = [$lower => true];
        for ($queue = [$lower]; $queue !== [];) {
            foreach (array_keys($this->direct[array_shift($queue)] ?? []) as $up) {
                if ($up === $upper) {
                    return true;
                }
                if (! isset($path[$up])) {
                    $path[$up] = true;
                    $queue[] = $up;
                }
            }
        }

        return false;
    }

    /**
     * A switch on the same port, when there is one: the device is behind that port, but not
     * necessarily plugged straight into it. Usually a switch My Mate can't look inside; also one whose
     * table just doesn't have the device's MAC this time. Switches recorded as being behind the
     * device itself don't count.
     */
    private function switchBetween(int $id): ?int
    {
        $f = $this->found[$id] ?? null;
        if ($f === null || $f['by'] !== 'mac') {
            return null;
        }
        foreach ($this->found as $other => $o) {
            if ($other !== $id && $o !== null && $this->samePlace($o, $f) && ! isset($this->peers[$id][$other])
                && $this->isSwitch($other) && ! $this->recordedBelow($other, $id)) {
                return $other;
            }
        }

        return null;
    }

    /** Whether $x is recorded as being somewhere below $id. */
    private function recordedBelow(int $x, int $id): bool
    {
        $seen = [];
        for ($queue = [$x]; $queue !== [];) {
            $at = array_shift($queue);
            if (isset($seen[$at])) {
                continue;
            }
            $seen[$at] = true;
            $ups = ($p = $this->devices[$at]->parent_id ?? null) !== null ? [$p] : [];
            foreach ($this->linksOf[$at] ?? [] as $l) {
                if (($this->depth[$l->far] ?? PHP_INT_MAX) < ($this->depth[$at] ?? PHP_INT_MAX)) {
                    $ups[] = $l->far;
                }
            }
            if (in_array($id, $ups, true)) {
                return true;
            }
            array_push($queue, ...$ups);
        }

        return false;
    }

    /**
     * Whether a device found elsewhere certainly isn't plugged into $x. Not when $x is something My
     * Mate can't look inside and could be sitting between the two.
     */
    private function ruledOut(int $id, int $x): bool
    {
        $f = $this->found[$id];
        if ($f === null || ! $f['sure']) {
            return false;
        }
        $legs = $this->legs($f);
        if (array_key_exists($x, $legs)) {
            return false;
        }
        $o = $this->found[$x] ?? null;
        if ($f['by'] === 'lldp' || $this->type($x) === 'router') {
            return true;
        }
        // Somewhere behind the same port, however many switches down: the device may well be on it.
        $seen = [];
        for ($at = $o; $at !== null && ! isset($seen[$at['device']]); $at = $this->found[$at['device']] ?? null) {
            if (array_key_exists($at['device'], $legs)) {
                if ($at['port'] === null || $this->samePlace($at, $f)) {
                    return false;
                }
                break;
            }
            $seen[$at['device']] = true;
        }

        return isset($this->uplink[$x]) || ($o !== null && $o['sure']);
    }

    // --- What's recorded, against that ------------------------------------------------------

    /** @return array<string, mixed> */
    private function judge(int $id): array
    {
        $d = $this->devices[$id];
        $f = $this->found[$id];
        $vm = $this->isVm($id);
        [$links, $extra] = $this->sortLinks($id, $this->upLinks($id));
        $parent = $d->parent_id !== null && $d->parent_id !== $id ? $d->parent_id : null;
        $problems = [];
        $reason = null;
        $result = null;

        if (isset($this->routers[$id]) && $f === null) {
            $inside = $parent !== null && $this->isMember($parent);
            $result = $inside ? self::UNVERIFIED : self::TOP;
            $reason = $inside ? 'No switch reports which way a router faces, and it has no LLDP report about its parent.' : null;
        } elseif ($vm && $f !== null) {
            [$result, $problems, $reason] = $this->judgeVm($id, $parent);
        } elseif ($f === null) {
            $result = self::UNVERIFIED;
            $reason = $this->whyNotFound($id);
        } else {
            [$result, $problems, $reason] = $this->judgePlaced($id, $parent, $links);
        }

        $reads = null;
        if ($f !== null) {
            $r = $this->reads[$id] ?? null;
            $reads = $r !== null && $r->signature === $this->placeKey($f) ? (int) $r->reads : 0;
        }
        if ($result === self::WRONG && $reads < self::READS_NEEDED) {
            $result = self::UNVERIFIED;
            $reason = 'It looks to be somewhere else than recorded, but that has only been read once. My Mate checks again before calling it wrong.';
        }

        $ends = fn (bool $isExtra) => array_values(array_map(fn (object $l) => self::linkEnds($l), array_filter($links, fn (object $l) => isset($extra[$l->id]) === $isExtra)));
        $this->snapshots[$id] = $now = [
            'record' => ['parent' => $parent, 'links' => $ends(false), 'extra' => $ends(true)],
            'found' => $f !== null ? ['key' => $this->placeKey($f), 'text' => $this->placeName($f)] : null,
            'result' => $result,
        ];
        $mark = $this->mark($id, $now, (int) $reads);
        $changes = $this->changes($id, $result, $problems, $links, $extra);
        $host = $this->needsHost($id, $parent);
        if ($mark !== null && $mark['stands']) {
            // Settled, so there's nothing to put right but links left over beside a good one.
            $result = $mark['kind'];
            $changes = array_values(array_filter($changes, fn (array $c) => $c['kind'] === 'link_remove' && isset($extra[$c['link_id']])));
            $host = null;
        }

        return [
            'id' => $id,
            'name' => $d->name,
            'device_type' => $d->type,
            'status' => $d->status,
            'paused' => $d->paused,
            'mgmt_ip' => $d->ip,
            'macs' => $this->ownMacs($id),
            'result' => $result,
            'problems' => $problems,
            'reason' => $reason,
            'recorded' => [
                'parent' => $this->ref($parent),
                'links' => array_map(fn (object $l) => [
                    'id' => $l->id,
                    'device' => $this->ref($l->far),
                    'far_port' => $this->recordedPort($l->far_port),
                    'own_port' => $this->recordedPort($l->own_port),
                    'extra' => isset($extra[$l->id]),
                ], $links),
            ],
            'found' => $f === null ? null : [
                'device' => $this->ref($f['device']),
                'port' => $this->portName($f['port']) ?? $f['port_name'],
                'own_port' => $this->portName($f['own']),
                'port_info' => $this->portInfo($f['port']),
                'own_port_info' => $this->portInfo($f['own']),
                'legs' => $this->legsInfo($f),
                'sure' => $f['sure'],
                'reads' => $reads,
                'by' => $by = $this->strength($f, (int) $reads),
                'strong' => in_array($by, self::STRONG, true),
                'others' => $f['others'],
            ],
            'port_macs' => count($this->sharing($id)['macs']),
            'virtual' => $vm,
            'changes' => $changes,
            'needs_host' => $host,
            // What the changes were worked out from. Accepting sends it back, so nothing is saved
            // that isn't what was looked at.
            'token' => $changes === [] && $host === null ? null : sha1((string) json_encode([
                $parent,
                array_map(fn (array $c) => [$c['key'], self::ids($c['before']), self::ids($c['after'])], $changes),
                $host['place'] ?? null,
            ])),
            'mark' => $mark,
            // The same for settling it by hand, which every device can be sent back with.
            'state' => sha1((string) json_encode([$now, $mark])),
            'evidence' => $this->evidence($id, $parent, $links),
            'tree_parent_id' => null,
        ];
    }

    /** @return list<?int> what a link is to a device: the far end, and the port at each */
    private static function linkEnds(object $l): array
    {
        return array_map(fn ($x) => $x !== null ? (int) $x : null, [$l->far, $l->far_port, $l->own_port]);
    }

    /**
     * What was decided by hand about a device, and whether that still settles it. Only for what isn't
     * verified. One that confirmed a record, or meant it to differ, goes with that record.
     *
     *  - Confirmed answers "can't verify". Once the network shows something, that counts.
     *  - Intended is about the place it was found in then: anywhere else, twice in a row, is news.
     *  - Dismissed comes back for that too, for a finding where there was none, and for a changed record.
     *
     * @param  array{record: array<string, mixed>, found: ?array{key: string, text: string}, result: string}  $now
     * @return ?array{kind: string, note: ?string, place: ?array<string, mixed>, found: ?string, user: ?array<string, mixed>, at: string, stands: bool}
     */
    private function mark(int $id, array $now, int $reads): ?array
    {
        $m = $this->marks[$id] ?? null;
        if ($m === null) {
            return null;
        }
        $then = $m->snapshot;
        $has = array_map(self::linkEnds(...), $this->linksOf[$id] ?? []);
        $gone = array_any($then['record']['links'], fn (array $l) => ! in_array($l, $has, true));
        $added = $m->kind !== self::CONFIRMED && array_any($now['record']['links'], fn (array $l) => ! in_array($l, [...$then['record']['links'], ...$then['record']['extra']], true));
        $changed = $then['record']['parent'] !== $now['record']['parent'] || $gone || $added;
        if ($changed && $m->kind !== self::DISMISSED) {
            $this->lapsed[] = $id;

            return null;
        }
        $result = $now['result'];
        if ($result === self::TOP || $result === self::VERIFIED) {
            return null;
        }
        $moved = $now['found'] !== null && $reads >= self::READS_NEEDED && $now['found']['key'] !== ($then['found']['key'] ?? null);

        return [
            'kind' => $m->kind,
            'note' => $m->note,
            'place' => $m->place,
            'found' => $then['found']['text'] ?? null,
            'user' => $m->user,
            'at' => $m->at,
            'stands' => match ($m->kind) {
                self::CONFIRMED => $result === self::UNVERIFIED,
                self::INTENDED => ! $moved,
                default => ! $changed && ! $moved && ($result === self::UNVERIFIED || $result === $then['result']),
            },
        ];
    }

    /**
     * @param  list<object>  $links
     * @return array{0: string, 1: list<string>, 2: ?string}
     */
    private function judgePlaced(int $id, ?int $parent, array $links): array
    {
        $f = $this->found[$id];
        $up = $f['device'];
        $legs = $this->legs($f);
        $toUp = array_values(array_filter($links, fn (object $l) => array_key_exists($l->far, $legs)));
        $elsewhere = array_values(array_filter($links, fn (object $l) => ! array_key_exists($l->far, $legs) && ! isset($this->direct[$id][$l->far]) && ! isset($this->peers[$id][$l->far])));
        $wrong = [];
        $missing = [];
        $unsure = null; // why the recorded port can't be told from the one it was found on
        $blocked = null; // something unreadable that keeps this from being settled

        $other = $parent !== null && ! array_key_exists($parent, $legs) && ! isset($this->direct[$id][$parent]) && ! isset($this->peers[$id][$parent]) ? $parent : null;
        if ($other !== null) {
            $this->ruledOut($id, $other) ? $wrong[] = 'parent' : $blocked = $other;
        }

        if ($toUp !== []) {
            foreach ($legs as $on => $port) {
                $states = [];
                foreach ($toUp as $l) {
                    if ($l->far === $on) {
                        $states[] = $this->linkPorts($id, $l, ['device' => $on, 'port' => $port] + $f);
                    }
                }
                $has = fn (string $state) => in_array($state, array_column($states, 0), true);
                match (true) {
                    $states === [] => $this->legInUse($port) ? $missing[] = 'leg' : null,
                    $has('ok') => null,
                    $has('member') => $missing[] = 'member',
                    $has('missing') => $missing[] = 'port',
                    $has('unsure') => $unsure = array_find($states, fn (array $s) => $s[0] === 'unsure')[1],
                    // Two switches that only look like an MLAG pair can confirm a port, not contradict one.
                    ! ($this->half[$port]['sure'] ?? true) => $unsure = "It's on both ".implode(' and ', array_map(fn (int $s) => $this->devices[$s]->name, array_keys($legs))).', which look like an MLAG pair, but not on the port that is recorded.',
                    default => $wrong[] = 'port',
                };
            }
            [$wrong, $missing] = [array_values(array_unique($wrong)), array_values(array_unique($missing))];
        } elseif ($elsewhere !== []) {
            $not = array_filter($elsewhere, fn (object $l) => $this->ruledOut($id, $l->far));
            count($not) === count($elsewhere) ? $wrong[] = 'link' : $blocked ??= $elsewhere[0]->far;
        }

        if ($wrong !== []) {
            return [self::WRONG, [...$wrong, ...$missing, ...($parent === null ? ['no_parent'] : [])], null];
        }
        if ($blocked !== null) {
            return [self::UNVERIFIED, [], $f['by'] !== 'gateway'
                ? "It's somewhere behind {$this->placeName($f)}, but {$this->devices[$blocked]->name} doesn't show it, so the last step can't be checked."
                : "Nothing on the network shows whether it's plugged into {$this->devices[$blocked]->name}."];
        }
        if ($unsure !== null) {
            return [self::UNVERIFIED, [], $unsure];
        }
        if ($f['by'] === 'gateway' && $parent === null && $toUp === []) {
            return [self::UNVERIFIED, [], 'Nothing is recorded, and no switch My Mate can read shows where it is.'];
        }
        $between = $this->switchBetween($id);
        if ($between !== null) {
            return [self::UNVERIFIED, [], "It's somewhere behind {$this->placeName($f)}, and so is {$this->devices[$between]->name}, so it may be plugged into that instead."];
        }

        // Switches, routers, access points and servers should have a link; for a printer or a
        // camera the parent is enough. A link doesn't stand in for a parent: alerts only follow links
        // when their policy says so, and upgrades, outages and the geo map never do.
        $wantsLink = in_array($this->type($id), self::WANTS_LINK, true);
        if ($toUp === [] && ($parent === null || $wantsLink) && $this->directOther($id, $links) === null) {
            $missing[] = $parent === null ? 'unrecorded' : 'link';
        } elseif ($parent === null) {
            $missing[] = 'no_parent';
        }

        return [$missing === [] ? self::VERIFIED : self::INCOMPLETE, $missing, null];
    }

    /** @return list<array{device: ?array<string, mixed>, port: string, status: ?string, in_use: bool, info: ?array<string, mixed>}> both legs of an MLAG trunk, else none */
    private function legsInfo(array $f): array
    {
        $legs = $this->legs($f);

        return count($legs) < 2 ? [] : array_map(fn (int $on, int $port) => [
            'device' => $this->ref($on), 'port' => $this->portName($port), 'status' => $this->ports[$port]->oper_status, 'in_use' => $this->legInUse($port),
            'info' => $this->portInfo($port),
        ], array_keys($legs), array_values($legs));
    }

    /**
     * Whether one leg of an MLAG trunk should have a link. Not when that half has never been up: every
     * half is set up on both switches, also for a device with a cable to only one. And not when the
     * pair was only guessed from MACs.
     */
    private function legInUse(?int $port): bool
    {
        $p = $port !== null ? ($this->ports[$port] ?? null) : null;

        return $p !== null && ($this->half[$port]['sure'] ?? false) && ($p->oper_status === 'up' || ($p->trunk_seen_up_at ?? null) !== null);
    }

    /** @return ?array{description: ?string, status: ?string, speed_mbps: ?int, bps_in: ?int, bps_out: ?int, trunk: ?array<string, mixed>} */
    private function portInfo(?int $port): ?array
    {
        $p = $port !== null ? ($this->ports[$port] ?? null) : null;

        return $p === null || self::isPlaceholder($p) ? null : [
            'description' => $p->description ?: null,
            'status' => $p->oper_status,
            'speed_mbps' => $p->speed_mbps ?? null,
            'bps_in' => $p->bps_in ?? null,
            'bps_out' => $p->bps_out ?? null,
            'trunk' => $this->trunkInfo((int) $p->id),
        ];
    }

    /** @return ?array{up: int, total: int, complete: bool, members: list<array{port: string, status: ?string}>} a trunk's member ports; null when it isn't one or none are known */
    private function trunkInfo(int $port): ?array
    {
        $members = $this->membersOf[$port] ?? [];

        return $members === [] ? null : [
            // One with no state yet isn't known to be down.
            'up' => count(array_filter($members, fn (object $m) => $m->oper_status !== 'down')),
            'total' => count($members),
            'complete' => $this->membersKnown($port),
            'members' => array_map(fn (object $m) => ['port' => (string) $m->name, 'status' => $m->oper_status], $members),
        ];
    }

    /** A recorded link to a second LLDP upstream: a ring or a standby path, just as real. */
    private function directOther(int $id, array $links): ?int
    {
        foreach ($links as $l) {
            if (isset($this->direct[$id][$l->far])) {
                return $l->far;
            }
        }

        return null;
    }

    /**
     * A virtual machine moves between hosts, so it's checked against its host or cluster, not a port.
     *
     * @return array{0: string, 1: list<string>, 2: ?string}
     */
    private function judgeVm(int $id, ?int $parent): array
    {
        $f = $this->found[$id];
        if ($parent !== null && $this->canRun($parent, $id)) {
            $host = $this->devices[$parent]->name;
            $at = $this->found[$parent] ?? null;

            return match (true) {
                $this->containerOn($id) === $parent, $at !== null && $this->samePlace($at, $f) => [self::VERIFIED, [], null],
                $at === null => [self::UNVERIFIED, [], "It's a virtual machine, and My Mate doesn't know which port {$host} is on, so this can't be checked."],
                default => [self::UNVERIFIED, [], "It's a virtual machine, and {$host} was found on a different port. That's normal if it can move between hosts, or if its host has a separate port for virtual machines, so this can't be checked."],
            };
        }
        if ($parent !== null) {
            return [self::UNVERIFIED, [], "It's a virtual machine, so its parent should be the host or cluster it runs on, not {$this->devices[$parent]->name}."];
        }
        if (($on = $this->containerOn($id)) !== null) {
            return [self::INCOMPLETE, ['host'], "It's on a container port of {$this->devices[$on]->name}, which is probably what runs it."];
        }
        $hosts = $this->hostsBeside($id);
        if (count($hosts) === 1) {
            return [self::INCOMPLETE, ['host'], "It's a virtual machine on the same port as {$this->devices[$hosts[0]]->name}, which is probably its host."];
        }

        return [self::UNVERIFIED, [], "It's a virtual machine with no host or cluster recorded, and My Mate can't tell which one runs it."];
    }

    /**
     * Whether a recorded parent can be what a virtual machine runs on. Whoever recorded it knows better
     * than its type or MAC does (a cluster's address has a virtual machine's MAC), so anything goes but
     * network gear, and that too when the virtual machine is on one of its container ports.
     */
    private function canRun(int $host, int $id): bool
    {
        return isset($this->devices[$host]) && $host !== $id && ($this->containerOn($id) === $host
            || (! in_array($this->type($host), ['router', 'switch', 'ap', 'internet'], true) && ! $this->isSwitch($host)));
    }

    /** The device a container runs on: the one that has it on a container port of its own. */
    private function containerOn(int $id): ?int
    {
        $f = $this->found[$id] ?? null;

        return $f !== null && $f['port'] !== null && preg_match(self::CONTAINER_PORT, (string) $this->portName($f['port'])) === 1 ? $f['device'] : null;
    }

    /** @return list<int> the servers on the same port as a virtual machine: any of them could run it */
    private function hostsBeside(int $id): array
    {
        $f = $this->found[$id];

        return array_values(array_filter(array_keys($this->members()), fn (int $x) => $x !== $id && $this->type($x) === 'server'
            && ! $this->isSwitch($x) && ! $this->isVm($x) && ($this->found[$x] ?? null) !== null && $this->samePlace($this->found[$x], $f)));
    }

    /**
     * A virtual machine with no host or cluster recorded: the port it's behind, and what it probably
     * runs on, which is a server on that port or the one its neighbours there are recorded on.
     *
     * @return ?array{place: string, hosts: list<array<string, mixed>>}
     */
    private function needsHost(int $id, ?int $parent): ?array
    {
        $f = $this->found[$id];
        if ($f === null || ! $this->isVm($id) || ($parent !== null && $this->canRun($parent, $id))) {
            return null;
        }
        $place = $this->placeKey($f);
        $on = $this->containerOn($id);
        $hosts = array_fill_keys($on !== null ? [$on] : $this->hostsBeside($id), 0);
        foreach ($this->members() as $x => $d) {
            if ($x !== $id && $d->parent_id !== null && $d->parent_id !== $id && $this->found[$x] !== null && $this->placeKey($this->found[$x]) === $place
                && $this->isVm($x) && $this->canRun($d->parent_id, $x)) {
                $hosts[$d->parent_id] = ($hosts[$d->parent_id] ?? 0) + 1;
            }
        }
        arsort($hosts);

        return ['place' => $place, 'hosts' => array_map(fn (int $x) => $this->ref($x), array_keys($hosts))];
    }

    // --- What would put it right -------------------------------------------------------------

    /**
     * What a place rests on. A MAC with others on its port may be behind a switch My Mate doesn't
     * know, and one seen in a single read may not be there in the next.
     */
    private function strength(array $f, int $reads): string
    {
        return match (true) {
            $f['by'] === 'lldp' => 'lldp',
            ! $f['sure'] => 'unsure',
            $f['others'] > 0 => 'shared',
            $reads < self::READS_NEEDED => 'once',
            $f['port'] !== null && ($this->half[$f['port']]['known'] ?? false) => 'mlag',
            default => 'only_mac',
        };
    }

    /**
     * The changes that would make what's recorded match what was found. A link that's there is
     * corrected, never replaced, so its place and look on maps stay. Links to somewhere the network
     * doesn't show are left alone, apart from the one that's moved: only extra links are removed.
     *
     * @param  list<string>  $problems
     * @param  list<object>  $links
     * @param  array<int, true>  $extra
     * @return list<array{key: string, kind: 'link_set'|'link_add'|'link_remove'|'parent', link_id: ?int, before: ?array<string, mixed>, after: ?array<string, mixed>}>
     */
    private function changes(int $id, string $result, array $problems, array $links, array $extra): array
    {
        $out = [];
        $f = $this->found[$id];
        $gone = $extra;
        if ($f !== null && in_array($result, [self::WRONG, self::INCOMPLETE], true) && ! in_array('host', $problems, true)) {
            $legs = $this->legs($f);
            $needed = array_filter($legs, fn (?int $port, int $on) => $on === $f['device'] || $this->legInUse($port), ARRAY_FILTER_USE_BOTH);
            $add = fn (int $on, ?int $own = null) => [
                'key' => "add:{$on}", 'kind' => 'link_add', 'link_id' => null, 'before' => null,
                'after' => $this->end($on, $needed[$on], $f['own'] ?? $own),
            ];
            if (array_intersect($problems, ['port', 'member', 'leg']) !== []) {
                foreach ($legs as $on => $port) {
                    $here = array_values(array_filter($links, fn (object $l) => $l->far === $on));
                    $states = array_map(fn (object $l) => $this->linkPorts($id, $l, ['device' => $on, 'port' => $port] + $f)[0], $here);
                    if ($here === []) {
                        if (isset($needed[$on]) && in_array('leg', $problems, true)) {
                            // Both cables of an MLAG trunk go into the same trunk on the device.
                            $other = array_find($links, fn (object $l) => array_key_exists($l->far, $legs) && $this->recordedPort($l->own_port) !== null);
                            $out[] = $add($on, $other !== null ? $this->whole((int) $other->own_port) : null);
                        }

                        continue;
                    }
                    // The one judgePlaced() went by, in the same order.
                    $state = array_find(['ok', 'member', 'missing', 'unsure', 'wrong'], fn (string $s) => in_array($s, $states, true));
                    if ($state === 'ok' || $state === 'unsure') {
                        continue;
                    }
                    $l = $here[array_search($state, $states, true)];
                    $own = $l->own_port !== null ? (int) $l->own_port : null;
                    $out[] = $this->setLink($l, $state === 'member'
                        ? $this->end($on, $this->whole($l->far_port !== null ? (int) $l->far_port : null), $this->whole($own))
                        : $this->end($on, $port ?? ($l->far_port !== null ? (int) $l->far_port : null), $f['own'] ?? $own));
                    // Once this one matches, others to the same switch without a port are left over.
                    foreach ($here as $o) {
                        if ($o !== $l && $port !== null && $this->recordedPort($o->far_port) === null) {
                            $gone[$o->id] = true;
                        }
                    }
                }
            }
            if (in_array('link', $problems, true) || (in_array('unrecorded', $problems, true) && in_array($this->type($id), self::WANTS_LINK, true))) {
                $on = array_keys($needed);
                if ($result === self::WRONG && in_array('link', $problems, true)) {
                    $l = array_find($links, fn (object $l) => ! array_key_exists($l->far, $legs) && ! isset($this->direct[$id][$l->far]) && ! isset($this->peers[$id][$l->far]));
                    if ($l !== null) {
                        $first = array_shift($on);
                        $own = $l->own_port !== null && $this->recordedPort($l->own_port) !== null ? (int) $l->own_port : null;
                        $out[] = $this->setLink($l, $this->end($first, $needed[$first], $f['own'] ?? $own));
                    }
                }
                foreach ($on as $x) {
                    $out[] = $add($x);
                }
            }
            if (array_intersect($problems, ['parent', 'no_parent', 'unrecorded']) !== []) {
                $was = $this->devices[$id]->parent_id;
                // Plugged into two places by LLDP, and linked to the other one: the parent goes with the link.
                $linked = $result === self::INCOMPLETE && array_find($links, fn (object $l) => array_key_exists($l->far, $legs)) === null ? $this->directOther($id, $links) : null;
                $out[] = [
                    'key' => 'parent', 'kind' => 'parent', 'link_id' => null,
                    'before' => $was !== null ? ['device' => $this->ref($was)] : null, 'after' => ['device' => $this->ref($linked ?? $f['device'])],
                ];
            }
        }
        foreach ($links as $l) {
            if (isset($gone[$l->id])) {
                $out[] = ['key' => "remove:{$l->id}", 'kind' => 'link_remove', 'link_id' => $l->id, 'before' => $this->end($l->far, $l->far_port, $l->own_port), 'after' => null];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $after
     * @return array<string, mixed>
     */
    private function setLink(object $l, array $after): array
    {
        return ['key' => "link:{$l->id}", 'kind' => 'link_set', 'link_id' => $l->id, 'before' => $this->end($l->far, $l->far_port, $l->own_port), 'after' => $after];
    }

    /**
     * A link as seen from the device it's for: what's at the far end, and the port at each.
     *
     * @return array{device: ?array<string, mixed>, port: ?string, port_id: ?int, own_port: ?string, own_port_id: ?int}
     */
    private function end(int $far, int|string|null $port, int|string|null $own): array
    {
        return [
            'device' => $this->ref($far),
            'port' => $this->recordedPort($port), 'port_id' => $port !== null ? (int) $port : null,
            'own_port' => $this->recordedPort($own), 'own_port_id' => $own !== null ? (int) $own : null,
        ];
    }

    /**
     * @param  ?array<string, mixed>  $end
     * @return ?list<?int>
     */
    private static function ids(?array $end): ?array
    {
        return $end === null ? null : [$end['device']['id'] ?? null, $end['port_id'] ?? null, $end['own_port_id'] ?? null];
    }

    private function isVm(int $id): bool
    {
        if (isset($this->routers[$id]) || $this->type($id) === 'ap' || $this->isSwitch($id)) {
            return false;
        }

        return array_any(array_keys($this->macs[$id] ?? []), self::isVmMac(...));
    }

    private static function isVmMac(string $mac): bool
    {
        return in_array(substr($mac, 0, 8), self::VM_PREFIXES, true);
    }

    /**
     * The links that lead up from a device: to a router, switch or AP (or whatever it was found
     * on), leaving out the ones that lead to things below it.
     *
     * @return list<object>
     */
    private function upLinks(int $id): array
    {
        $up = $this->found[$id]['device'] ?? null;
        $legs = $this->legs($this->found[$id] ?? null);
        $out = array_filter($this->linksOf[$id] ?? [], function (object $l) use ($id, $legs) {
            $x = $l->far;
            if (array_key_exists($x, $legs) || $x === $this->devices[$id]->parent_id) {
                return true;
            }
            if (! isset($this->devices[$x]) || ! (in_array($this->type($x), ['router', 'ap'], true) || $this->isSwitch($x))) {
                return false;
            }
            if ($this->devices[$x]->parent_id === $id || ($this->found[$x]['device'] ?? null) === $id || isset($this->seen[$x][$id])) {
                return false;
            }

            return ($this->depth[$x] ?? PHP_INT_MAX - 1) < ($this->depth[$id] ?? PHP_INT_MAX);
        });
        usort($out, fn (object $a, object $b) => ($b->far === $up) <=> ($a->far === $up) ?: $a->id <=> $b->id);

        return $out;
    }

    /**
     * The link that matches the network first, since that's the one shown, and which of the others
     * are extra: to the same device, but with no port there. The Dude import leaves those behind
     * when the real link is added later. Two links with real ports can be two cables, so those
     * never count as extra.
     *
     * @param  list<object>  $links
     * @return array{0: list<object>, 1: array<int, true>} the links, and the ids of the extra ones
     */
    private function sortLinks(int $id, array $links): array
    {
        $f = $this->found[$id];
        if ($f === null) {
            return [$links, []];
        }
        $legs = $this->legs($f);
        $toUp = array_filter($links, fn (object $l) => array_key_exists($l->far, $legs));
        $real = array_filter($toUp, fn (object $l) => $this->recordedPort($l->far_port) !== null);
        $match = array_filter($real, fn (object $l) => in_array($this->linkPorts($id, $l, ['device' => $l->far, 'port' => $legs[$l->far]] + $f)[0], ['ok', 'member'], true));
        // A port that can't be ruled out matches too, but the very one it was found on comes first.
        $rank = fn (object $l) => match (true) {
            in_array($l, $match, true) => (int) $l->far_port === $f['port'] ? 0 : 1,
            in_array($l, $real, true) => 2,
            in_array($l, $toUp, true) => 3,
            default => 4,
        };
        usort($links, fn (object $a, object $b) => $rank($a) <=> $rank($b) ?: $a->id <=> $b->id);
        $extra = [];
        $matched = array_column($match, 'far', 'far');
        foreach ($toUp as $l) {
            if (isset($matched[$l->far]) && ! in_array($l, $real, true)) {
                $extra[$l->id] = true;
            }
        }

        return [$links, $extra];
    }

    /**
     * A link to the right device: are its ports right too? `member` is the right trunk, but one of its
     * member ports: the link belongs on the trunk. `unsure` comes with the reason.
     *
     * @param  array<string, mixed>  $f
     * @return array{0: 'ok'|'member'|'missing'|'unsure'|'wrong', 1: ?string}
     */
    private function linkPorts(int $id, object $l, array $f): array
    {
        $far = $l->far_port !== null ? (int) $l->far_port : null;
        $own = $l->own_port !== null ? (int) $l->own_port : null;
        $right = $this->whole($far) === $far && $this->whole($own) === $own ? 'ok' : 'member';
        // Any of the cables between the two will do: a second one (a WAN handoff, a standby) is as real.
        foreach ($this->direct[$id][$l->far]['cables'] ?? [] as $c) {
            if ($c['port'] !== null && $c['own'] !== null && $this->whole($far) === $c['port'] && $this->whole($own) === $c['own']) {
                return [$right, null];
            }
        }
        $states = [];
        foreach ([[$far, $f['port']], [$own, $f['own']]] as [$recorded, $found]) {
            if ($found === null) {
                continue; // nothing to compare with
            }
            $port = $recorded !== null ? ($this->ports[$recorded] ?? null) : null;
            if ($port === null || self::isPlaceholder($port)) {
                $states['missing'] = null;
            } elseif ($this->whole($recorded) !== $found) {
                [$state, $why] = $this->otherPort($port, $found, $f['by']);
                $states[$state] ??= $why;
            } elseif ($recorded !== $found) {
                $states['member'] = null;
            }
        }
        foreach (['wrong', 'unsure', 'missing', 'member'] as $state) {
            if (array_key_exists($state, $states)) {
                return [$state, $states[$state]];
            }
        }

        return ['ok', null];
    }

    /**
     * A link recorded on one port of a device, found on another. Wrong when the recorded port plainly
     * leads somewhere else: it's down, or has MACs of its own. Not when it could be a member of the
     * trunk it was found on, or the other way round, that My Mate doesn't know of.
     *
     * @return array{0: 'ok'|'unsure'|'wrong', 1: ?string}
     */
    private function otherPort(object $recorded, int $found, string $by): array
    {
        $name = (string) $recorded->name;
        if (preg_match(self::BRIDGE_NAME, $name) === 1) {
            return ['ok', null];
        }
        $foundName = $this->portName($found);
        $whole = $this->whole((int) $recorded->id);
        $port = $this->ports[$whole];
        $down = $port->oper_status === 'down';
        $learned = isset($this->table[(int) $recorded->device_id][$whole]);

        // A member's MACs are listed on its trunk, so a port with its own isn't in one.
        $inFound = $this->isTrunk($found) && ! $this->isTrunk($whole) && ! $this->membersKnown($found) && ! $learned;
        // Found by MAC, the port has MACs of its own; LLDP also works on a member.
        $foundIn = $by === 'lldp' && $this->isTrunk($whole) && ! $this->isTrunk($found) && ! $this->membersKnown($whole);
        if ($inFound || $foundIn) {
            [$trunk, $member] = $inFound ? [$foundName, $name] : [$name, $foundName];

            return ['unsure', "The link is recorded on {$name} and it was found on {$foundName}. My Mate doesn't know all of {$trunk}'s member ports, so {$member} may be one of them."];
        }
        if ($down || $learned) {
            return ['wrong', null];
        }

        return ['unsure', "The link is recorded on {$name} and it was found on {$foundName}. {$name} is up but no MACs have been learned on it, so it may be a second cable."];
    }

    /** A port that only stands in for one: made by an import or for a link, not read from the device. */
    public static function isPlaceholder(object $port): bool
    {
        return (int) $port->if_index >= self::STUB_IF_BASE || str_starts_with((string) $port->name, '-> ') || preg_match('/^if-\d+$/', (string) $port->name) === 1;
    }

    // --- Saying it ---------------------------------------------------------------------------

    private function whyNotFound(int $id): string
    {
        $d = $this->devices[$id];
        if ($d->paused) {
            return "It's paused, so it may be switched off or unplugged.";
        }
        if (count($this->nearest($id)) > 1 || (isset($this->seen[$id]) && $this->nearest($id) === [])) {
            $names = implode(' and ', array_map(fn (int $s) => $this->devices[$s]->name, array_slice(array_keys($this->seen[$id]), 0, 3)));

            return "{$names} each show it behind one of their ports, so My Mate can't tell which it's on.";
        }
        if ($d->status === 'down') {
            return "It's down, so no switch has seen it lately.";
        }
        if (! $d->ip && ($this->macs[$id] ?? []) === []) {
            return "It has no address, so My Mate can't look for it.";
        }
        if (($this->macs[$id] ?? []) === []) {
            return "Its MAC address isn't known: nothing My Mate can read has its address in an ARP table.";
        }

        $mine = array_keys($this->macs[$id]);
        if (array_all($mine, fn (string $mac) => $this->owner[$mac] !== $id)) {
            $same = array_filter($this->members(), fn (int $x) => $x !== $id && array_intersect_key($this->macs[$x] ?? [], $this->macs[$id]) !== [], ARRAY_FILTER_USE_KEY);
            $names = implode(' and ', array_slice(array_map(fn (object $x) => $x->name, array_values($same)), 0, 3));

            return "It has the same MAC address as {$names}, so My Mate can't tell them apart. "
                .($this->isVm($id) ? "That's normal for a cluster's address, which one of its machines answers for." : 'They may be one device with several addresses.');
        }

        return 'No switch My Mate can read has its MAC on a port that leads away from the router.';
    }

    /**
     * @param  list<object>  $links
     * @return list<array{title: string, detail: ?string, at: ?string}>
     */
    private function evidence(int $id, ?int $parent, array $links): array
    {
        $out = [];
        foreach ($this->direct[$id] ?? [] as $up => $n) {
            foreach ($n['wires'] as $c) {
                $port = $this->portName($c['port']) ?? $c['port_name'];
                $own = $this->portName($c['own']);
                $in = fn (?int $p) => $p !== null && $this->whole($p) !== $p ? $this->portName($this->whole($p)) : null;
                $trunks = implode(' and ', array_filter([
                    ($t = $in($c['port'])) !== null ? "{$port} is in trunk {$t}" : null,
                    ($t = $in($c['own'])) !== null ? "{$own} is in trunk {$t}" : null,
                ]));
                $out[] = [
                    'title' => "LLDP connects it to {$this->devices[$up]->name}".($port !== null ? " port {$port}" : ''),
                    'detail' => ($own !== null ? "Its own end is {$own}. " : '').($trunks !== '' ? "{$trunks}. " : '')
                        .($this->isVm($id) ? 'A virtual switch can pass LLDP on, so this shows the port, not what it runs on.' : 'LLDP only crosses one cable.'),
                    'at' => $n['at'],
                ];
            }
        }
        $legs = $this->legs($this->found[$id] ?? null);
        if (count($legs) === 2) {
            [$a, $b] = array_map(fn (int $on) => "{$this->devices[$on]->name} {$this->portName($legs[$on])}", array_keys($legs));
            $known = $this->half[reset($legs)]['known'];
            $out[] = [
                'title' => $known ? "{$a} and {$b} are one MLAG trunk" : "{$a} and {$b} look like one MLAG trunk",
                'detail' => $known
                    ? "They have the same MLAG id ({$this->ports[reset($legs)]->mlag_id}), and the two switches are a pair."
                    : 'The two switches are connected to each other and both have it on a trunk. A RouterOS login on both would settle it.',
                'at' => null,
            ];
        }
        foreach ($this->nearest($id) as $s) {
            $port = $this->seen[$id][$s];
            $others = count(array_diff_key($this->table[$s][$port], $this->macs[$id] ?? []));
            $out[] = [
                'title' => "{$this->devices[$s]->name} sees its MAC on port {$this->portName($port)}",
                'detail' => (isset($this->routers[$s]) ? '' : "That isn't the port that leads to the router. ")
                    .($others === 0 ? "It's the only MAC there." : ($others === 1 ? 'One other MAC is there too.' : "{$others} other MACs are there too.")),
                'at' => $this->tableAt[$s],
            ];
        }
        if (($this->uplink[$id] ?? null) !== null) {
            $out[] = ['title' => "Its way to the router is port {$this->portName($this->uplink[$id])}", 'detail' => null, 'at' => $this->tableAt[$id]];
        }
        if ($parent !== null && $this->isVm($id) && $this->isVm($parent) && $this->canRun($parent, $id)) {
            $out[] = [
                'title' => "Its parent, {$this->devices[$parent]->name}, has a virtual machine's MAC too",
                'detail' => "That's right for a cluster's address. If it's an ordinary virtual machine, the parent should be the host instead.",
                'at' => null,
            ];
        }
        // What the network says about the place that's recorded instead.
        foreach ($links as $l) {
            $p = $l->far_port !== null ? ($this->ports[(int) $l->far_port] ?? null) : null;
            if (array_key_exists($l->far, $legs) || $p === null || self::isPlaceholder($p) || ! isset($this->table[$l->far]) || isset($this->table[$l->far][$this->whole((int) $p->id)])) {
                continue;
            }
            $out[] = [
                'title' => "{$this->devices[$l->far]->name} port {$p->name} has learned no MACs",
                'detail' => $p->oper_status === 'down' ? 'The port is down.' : "That's where the link is recorded.",
                'at' => $this->tableAt[$l->far],
            ];
        }

        return $out;
    }

    /** @return list<array{device: ?array<string, mixed>, title: string, detail: string}> what keeps the result from being complete */
    private function limits(): array
    {
        $out = [];
        if ($this->routers === []) {
            $out[] = ['device' => null, 'title' => 'No router here.', 'detail' => "Without one My Mate can't tell which way is up, so MAC tables can't be used."];
        }
        foreach ($this->members() as $id => $d) {
            if (! $this->isSwitch($id)) {
                continue;
            }
            if (! isset($this->table[$id])) {
                $why = match (true) {
                    $d->paused => 'is paused',
                    $d->status === 'down' => 'is down',
                    ! $d->polled => "isn't set up for SNMP or RouterOS polling",
                    default => "hasn't given its MAC table lately",
                };
                $out[] = ['device' => $this->ref($id), 'title' => "{$d->name} {$why}.", 'detail' => "What's behind it can't be fully checked."];
            } elseif ($this->uplink[$id] === null && $this->routers !== []) {
                $out[] = ['device' => $this->ref($id), 'title' => "My Mate can't tell which port of {$d->name} leads to the router.", 'detail' => "Its MAC table isn't used."];
            }
        }
        $lost = count(array_filter($this->members(), fn (object $d) => ! $d->paused && $d->status !== 'down' && $d->ip && ($this->macs[$d->id] ?? []) === [] && ! isset($this->routers[$d->id])));
        if ($lost > 0) {
            $out[] = [
                'device' => null,
                'title' => $lost === 1 ? "One device's MAC address isn't known." : "{$lost} devices' MAC addresses aren't known.",
                'detail' => 'Their gateway may be something My Mate can\'t read.',
            ];
        }

        return $out;
    }

    /**
     * Where each device hangs in the tree: where it was found, else where it's recorded.
     *
     * @return array<int, ?int>
     */
    private function treeParents(): array
    {
        $up = [];
        foreach ($this->members() as $id => $d) {
            $up[$id] = $this->found[$id]['device'] ?? null;
            // Found on the same port as the unreadable switch it's recorded on: show it there.
            $recorded = $d->parent_id !== null && $this->isMember($d->parent_id) ? $d->parent_id : null;
            foreach ($this->upLinks($id) as $l) {
                $recorded ??= $this->isMember($l->far) ? $l->far : null;
            }
            $host = $this->isVm($id) && $recorded !== null && $this->canRun($recorded, $id);
            if ($up[$id] === null || ($recorded !== null && ($host || ! $this->ruledOut($id, $recorded)))) {
                $up[$id] = $recorded ?? $up[$id];
            }
        }
        foreach (array_keys($up) as $id) {
            $path = [$id => true];
            for ($at = $up[$id]; $at !== null; $at = $up[$at] ?? null) {
                if (isset($path[$at])) {
                    $up[$id] = null; // a loop in what's recorded: start the branch here
                    break;
                }
                $path[$at] = true;
            }
        }

        return $up;
    }

    /** @return ?array{id: int, name: string, device_type: string, mgmt_ip: ?string} */
    private function ref(?int $id): ?array
    {
        return $id !== null && isset($this->devices[$id]) ? ['id' => $id, 'name' => $this->devices[$id]->name, 'device_type' => $this->type($id), 'mgmt_ip' => $this->devices[$id]->ip] : null;
    }

    /** @param  array<string, mixed>  $f */
    private function placeName(array $f): string
    {
        $port = $this->portName($f['port']) ?? $f['port_name'];

        return $this->devices[$f['device']]->name.($port !== null ? " port {$port}" : '');
    }

    private function portName(?int $id): ?string
    {
        return $id !== null && isset($this->ports[$id]) ? (string) $this->ports[$id]->name : null;
    }

    /** A recorded port's name; null when none is recorded or it's only a stand-in. */
    private function recordedPort(int|string|null $id): ?string
    {
        $p = $id !== null ? ($this->ports[(int) $id] ?? null) : null;

        return $p === null || self::isPlaceholder($p) ? null : (string) $p->name;
    }
}
