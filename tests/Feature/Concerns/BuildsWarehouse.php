<?php

namespace Tests\Feature\Concerns;

use App\Actions\Topology\CheckTopology;
use App\Models\Device;
use App\Models\Link;
use App\Models\NetworkInterface;
use App\Models\Site;
use Illuminate\Support\Facades\DB;

/**
 * The made-up warehouse the topology tests run on: a router, an MDF switch on it, and whatever a test
 * puts behind that. Every name, address and MAC is invented.
 */
trait BuildsWarehouse
{
    private const GATEWAY = '02:00:00:00:00:01';

    private Site $site;

    private int $n = 1;

    /** @var array<int, string> */
    private array $mac = [];

    private Device $router;

    private Device $mdf;

    protected function setUp(): void
    {
        parent::setUp();
        // One switch's reports are of one read: a second ticking over between them would make the first ones old.
        $this->freezeSecond();
        $this->site = Site::create(['name' => 'Riverside Warehouse', 'kind' => 'other']);
        $this->router = $this->device('Router', 'router', ['mgmt_ip' => '10.50.0.1'], self::GATEWAY);
        $this->port($this->router, 'ether1');
        $this->port($this->router, 'ether3');
        $this->mdf = $this->device('MDF', 'switch', ['parent_device_id' => $this->router->id]);
        $this->learns($this->mdf, '24', self::GATEWAY);
        $this->link($this->mdf, '24', $this->router, 'ether3');
    }

    /** @param  array<string, mixed>  $attrs */
    private function device(string $name, string $type, array $attrs = [], ?string $mac = null): Device
    {
        $n = ++$this->n;
        $d = Device::factory()->create($attrs + [
            'name' => $name, 'device_type' => $type, 'mgmt_ip' => "10.50.0.{$n}", 'status' => 'up', 'poll_method' => 'snmp', 'site_id' => $this->site->id,
        ]);
        $this->mac[$d->id] = $mac ?? sprintf('02:00:00:01:%02x:00', $n);
        // The ARP cache is the router's; any device of the site would do.
        DB::table('arp_entries')->insert(['device_id' => ($this->router ?? $d)->id, 'ip' => $d->mgmt_ip, 'mac' => $this->mac[$d->id], 'seen_at' => now()]);

        return $d;
    }

    private function port(Device $d, string $name, string $status = 'up'): int
    {
        return NetworkInterface::where('device_id', $d->id)->where('name', $name)->value('id')
            ?? NetworkInterface::factory()->create(['device_id' => $d->id, 'name' => $name, 'oper_status' => $status])->id;
    }

    /** A switch has learned these MACs (or devices' MACs) on a port. */
    private function learns(Device $switch, string $port, Device|string ...$who): void
    {
        foreach ($who as $w) {
            DB::table('fdb_entries')->insert(['device_id' => $switch->id, 'interface_id' => $this->port($switch, $port), 'mac' => is_string($w) ? $w : $this->mac[$w->id], 'seen_at' => now()]);
        }
    }

    private function link(Device $a, ?string $aPort, Device $b, ?string $bPort): Link
    {
        return Link::create([
            'a_device_id' => $a->id, 'a_interface_id' => $aPort !== null ? $this->port($a, $aPort) : null,
            'b_device_id' => $b->id, 'b_interface_id' => $bPort !== null ? $this->port($b, $bPort) : null,
        ]);
    }

    private function lldp(Device $d, string $port, Device $remote, string $remotePort): void
    {
        $now = now();
        $d->forceFill(['neighbors_read_at' => $now])->save();
        DB::table('neighbor_sightings')->insert([
            'device_id' => $d->id, 'identity' => sha1("{$d->id}|{$port}|{$remote->id}"), 'protocol' => 'lldp', 'interface_id' => $this->port($d, $port),
            'local_port' => $port, 'remote_ports' => json_encode([$remotePort]), 'remote_device_id' => $remote->id, 'first_seen_at' => $now, 'last_seen_at' => $now,
        ]);
    }

    /** A bay switch on an MDF port, with its own uplink on port 50. */
    private function bay(string $name, string $mdfPort, Device ...$behind): Device
    {
        $s = $this->device($name, 'switch');
        $this->learns($this->mdf, $mdfPort, $s, ...$behind);
        $this->learns($s, '50', self::GATEWAY);

        return $s;
    }

    /** The tables are read again, unchanged, and the scheduled check runs after each read. */
    private function twoReads(): void
    {
        $this->artisan('mymate:topology:check')->assertSuccessful();
        $this->travel(10)->minutes();
        foreach (['fdb_entries', 'arp_entries'] as $t) {
            DB::table($t)->update(['seen_at' => now()]);
        }
        DB::table('neighbor_sightings')->update(['last_seen_at' => now()]);
        Device::query()->whereNotNull('neighbors_read_at')->update(['neighbors_read_at' => now()]);
        $this->artisan('mymate:topology:check')->assertSuccessful();
    }

    /** @return array<string, mixed> */
    private function check(Device $d): array
    {
        $rows = app(CheckTopology::class)->forDevices([$d->id])['devices'];
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    /** @param  list<string>  $members */
    private function trunk(Device $d, string $name, array $members, bool $complete = true, string $status = 'up'): int
    {
        $id = $this->port($d, $name, $status);
        NetworkInterface::whereKey($id)->update(['is_aggregate' => true, 'members_complete' => $complete, 'trunk_seen_up_at' => $status === 'up' ? now() : null]);
        foreach ($members as $m) {
            NetworkInterface::whereKey($this->port($d, $m))->update(['aggregate_interface_id' => $id]);
        }

        return $id;
    }

    /** A bay switch on a two-cable trunk: Trk5 (1/B1 + 2/B1) on the MDF, bond1 (sfp1 + sfp2) on the bay. */
    private function trunkedBay(bool $complete = true): Device
    {
        $this->trunk($this->mdf, 'Trk5', ['1/B1', '2/B1'], $complete);
        $bay = $this->device('Bay 1', 'switch');
        $this->trunk($bay, 'bond1', ['sfp1', 'sfp2'], $complete);
        $this->learns($this->mdf, 'Trk5', $bay);
        $this->learns($bay, 'bond1', self::GATEWAY);

        return $bay;
    }

    /**
     * Two switches in an MLAG pair, each with a cable of its own to the MDF and a cable between them
     * (port "peer"). Each has half of trunk 11 (bond1) and trunk 12 (bond2).
     *
     * @return array{0: Device, 1: Device}
     */
    private function pair(bool $login = true): array
    {
        $pair = [];
        foreach (['Peer A' => '31', 'Peer B' => '32'] as $name => $mdfPort) {
            $s = $this->bay($name, $mdfPort);
            foreach (['bond1' => ['sfp1', 11], 'bond2' => ['sfp2', 12]] as $bond => [$member, $mlag]) {
                NetworkInterface::whereKey($this->trunk($s, $bond, [$member]))->update(['mlag_id' => $login ? $mlag : null]);
            }
            NetworkInterface::whereKey($this->port($s, 'peer'))->update(['mlag_peer_port' => $login]);
            $pair[] = $s;
        }
        [$a, $b] = $pair;
        $this->lldp($a, 'peer', $b, 'peer');
        $this->lldp($b, 'peer', $a, 'peer');
        // Each learns the other's own MAC over the cable between them.
        $this->learns($a, 'peer', $b);
        $this->learns($b, 'peer', $a);

        return $pair;
    }
}
