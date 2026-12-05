<?php

namespace Tests\Feature;

use App\Actions\Agent\IngestAgentResults;
use App\Actions\Links\ReadNeighbors;
use App\Actions\Links\RecordNeighbors;
use App\Actions\Links\SuggestHostLinks;
use App\Enums\PollMethod;
use App\Models\Agent;
use App\Models\Credential;
use App\Models\Device;
use App\Models\Link;
use App\Models\LinkSuggestion;
use App\Models\NetworkInterface;
use App\Services\Neighbors\NeighborTables as T;
use App\Services\Neighbors\Octets;
use App\Services\RouterOs\RouterOsClient;
use App\Services\Snmp\SnmpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeRouterOsClient;
use Tests\Support\FakeSnmpClient;
use Tests\TestCase;

/** Placing hosts without LLDP on their switch port from FDB + ARP (#106). */
class HostLinkSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private function iface(Device $d, int $ifIndex, string $name): NetworkInterface
    {
        return NetworkInterface::factory()->create(['device_id' => $d->id, 'if_index' => $ifIndex, 'name' => $name]);
    }

    /** "00:11:22:33:44:55" => "0.17.34.51.68.85", the way it sits in an FDB index. */
    private static function macIndex(string $mac): string
    {
        return implode('.', array_map('hexdec', explode(':', $mac)));
    }

    /**
     * A switch's Q-BRIDGE table: [ifIndex => [mac, ...]], bridge port = ifIndex + 100.
     *
     * @param  array<int, list<string>>  $ports
     */
    private static function fdb(array $ports): T
    {
        $walks = [T::QBRIDGE_FDB_PORT => [], T::QBRIDGE_FDB_STATUS => [], T::BRIDGE_PORT_IFINDEX => []];
        foreach ($ports as $ifIndex => $macs) {
            $walks[T::BRIDGE_PORT_IFINDEX][(string) ($ifIndex + 100)] = (string) $ifIndex;
            foreach ($macs as $mac) {
                $walks[T::QBRIDGE_FDB_PORT]['1.'.self::macIndex($mac)] = (string) ($ifIndex + 100);
                $walks[T::QBRIDGE_FDB_STATUS]['1.'.self::macIndex($mac)] = '3';
            }
        }

        return new T(walks: $walks);
    }

    /** @param  array<string, string>  $ipToMac */
    private static function arp(array $ipToMac): T
    {
        $rows = [];
        foreach ($ipToMac as $ip => $mac) {
            $rows['2.'.$ip] = strtoupper(str_replace(':', ' ', $mac)).' '; // net-snmp's hex dump
        }

        return new T(walks: [T::ARP_PHYS_ADDRESS => $rows]);
    }

    private function record(Device $d, T $tables): void
    {
        app(RecordNeighbors::class)($d, $tables);
    }

    public function test_octets_mac_takes_every_form_and_drops_non_host_addresses(): void
    {
        $this->assertSame('00:11:22:33:44:55', Octets::mac('00-11-22-33-44-55'));
        $this->assertSame('00:11:22:33:44:55', Octets::mac('00 11 22 33 44 55 '));
        $this->assertSame('00:11:22:33:44:55', Octets::mac('hex:001122334455'));
        $this->assertSame('00:11:22:33:44:55', Octets::mac("\x00\x11\x22\x33\x44\x55"));
        $this->assertSame('42:42:43:44:45:46', Octets::mac('BBCDEF')); // six printable bytes are still a MAC
        $this->assertNull(Octets::mac('00:00:00:00:00:00'));
        $this->assertNull(Octets::mac('ff:ff:ff:ff:ff:ff'));
        $this->assertNull(Octets::mac('01:00:5e:00:00:01')); // multicast
        $this->assertNull(Octets::mac('hex:0011'));
        $this->assertNull(Octets::mac(null));
    }

    public function test_fdb_parses_q_bridge_keeps_only_learned_entries_and_maps_bridge_ports(): void
    {
        $t = new T(walks: [
            T::QBRIDGE_FDB_PORT => ['10.0.17.34.51.68.85' => '3', '10.0.17.34.51.68.86' => '3', '1.1.0.94.0.0.1' => '3', '10.0.17.34.51.68.87' => '0'],
            T::QBRIDGE_FDB_STATUS => ['10.0.17.34.51.68.85' => '3', '10.0.17.34.51.68.86' => '4'],
            T::BRIDGE_PORT_IFINDEX => ['3' => '1003'],
        ]);

        $this->assertSame([['mac' => '00:11:22:33:44:55', 'if_index' => 1003, 'if_name' => null, 'vlan' => 10]], $t->fdb());
    }

    public function test_fdb_reads_a_length_prefixed_mac_in_the_index(): void
    {
        // As a Grandstream GWN7806P sends it: fdbId 1, then "6" and the six MAC octets.
        $t = new T(walks: [
            T::QBRIDGE_FDB_PORT => ['1.6.16.255.224.109.2.133' => '2'],
            T::BRIDGE_PORT_IFINDEX => ['2' => '2'],
        ]);

        $this->assertSame([['mac' => '10:ff:e0:6d:02:85', 'if_index' => 2, 'if_name' => null, 'vlan' => 1]], $t->fdb());
    }

    public function test_fdb_falls_back_to_the_plain_bridge_table_and_bridge_port_numbers(): void
    {
        $t = new T(walks: [T::BRIDGE_FDB_PORT => ['0.17.34.51.68.85' => '7']]);

        $this->assertSame([['mac' => '00:11:22:33:44:55', 'if_index' => 7, 'if_name' => null, 'vlan' => null]], $t->fdb());
    }

    public function test_routeros_bridge_hosts_and_arp_skip_local_and_failed_rows(): void
    {
        $t = T::fromArray([
            'routeros_fdb' => [
                ['mac-address' => '00:11:22:33:44:55', 'on-interface' => 'ether5', 'vid' => '20', 'local' => 'false'],
                ['mac-address' => '00:11:22:33:44:66', 'on-interface' => 'bridge', 'local' => 'true'],
            ],
            'routeros_arp' => [
                ['address' => '10.0.0.9', 'mac-address' => '00:11:22:33:44:55', 'status' => 'reachable'],
                ['address' => '10.0.0.10', 'status' => 'failed'],
            ],
        ]);

        $this->assertSame([['mac' => '00:11:22:33:44:55', 'if_index' => null, 'if_name' => 'ether5', 'vlan' => 20]], $t->fdb());
        $this->assertSame(['10.0.0.9' => '00:11:22:33:44:55'], $t->arp());
    }

    public function test_central_snmp_discovery_reads_the_mac_tables_and_skips_the_plain_bridge_table_when_q_bridge_answers(): void
    {
        $cred = Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 'public']);
        $sw = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);
        $this->iface($sw, 5, 'port5');

        $snmp = new FakeSnmpClient;
        $snmp->walks = [
            T::QBRIDGE_FDB_PORT => ['1.0.17.34.51.68.85' => '105'],
            T::QBRIDGE_FDB_STATUS => ['1.0.17.34.51.68.85' => '3'],
            T::BRIDGE_PORT_IFINDEX => ['105' => '5'],
            T::ARP_PHYS_ADDRESS => ['5.10.0.0.9' => '00 11 22 33 44 55 '],
        ];
        $this->app->instance(SnmpClient::class, $snmp);

        $this->record($sw, app(ReadNeighbors::class)($sw));

        $asked = array_column($snmp->walkCalls, 'oid');
        $this->assertNotContains(T::BRIDGE_FDB_PORT, $asked);
        $this->assertSame(1, count(array_keys($asked, T::BRIDGE_PORT_IFINDEX)));
        $this->assertDatabaseHas('fdb_entries', ['device_id' => $sw->id, 'mac' => '00:11:22:33:44:55', 'vlan' => 1]);
        $this->assertDatabaseHas('arp_entries', ['device_id' => $sw->id, 'ip' => '10.0.0.9', 'mac' => '00:11:22:33:44:55']);
    }

    public function test_central_routeros_discovery_reads_bridge_hosts_and_arp(): void
    {
        $cred = Credential::factory()->create(['type' => 'routeros', 'username' => 'api', 'password' => 'x']);
        $mt = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'credential_id' => $cred->id]);
        $this->iface($mt, 5, 'ether5');
        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([
            '/ip/neighbor/print' => [],
            '/interface/bridge/host/print' => [['mac-address' => '00:11:22:33:44:55', 'on-interface' => 'ether5']],
            '/ip/arp/print' => [['address' => '10.0.0.9', 'mac-address' => '00:11:22:33:44:55']],
        ]));

        $this->record($mt, app(ReadNeighbors::class)($mt));

        $this->assertDatabaseHas('fdb_entries', ['device_id' => $mt->id, 'mac' => '00:11:22:33:44:55']);
        $this->assertDatabaseHas('arp_entries', ['device_id' => $mt->id, 'ip' => '10.0.0.9']);
    }

    public function test_a_device_s_tables_are_replaced_each_pass_and_unknown_ports_are_dropped(): void
    {
        $sw = Device::factory()->create();
        $this->iface($sw, 3, 'port3');

        $this->record($sw, self::fdb([3 => ['00:11:22:33:44:55'], 9 => ['00:11:22:33:44:66']]));
        $this->assertSame(1, DB::table('fdb_entries')->count());

        $this->record($sw, self::fdb([3 => ['00:11:22:33:44:77']]));
        $this->assertSame(['00:11:22:33:44:77'], DB::table('fdb_entries')->pluck('mac')->all());
    }

    public function test_a_host_is_placed_on_the_edge_port_not_the_uplink(): void
    {
        $router = Device::factory()->create(['name' => 'router', 'mgmt_ip' => '10.0.0.1']);
        $core = Device::factory()->create(['name' => 'core', 'mgmt_ip' => '10.0.0.2']);
        $access = Device::factory()->create(['name' => 'access', 'mgmt_ip' => '10.0.0.3']);
        $pc = Device::factory()->create(['name' => 'plc1', 'mgmt_ip' => '10.0.0.50', 'poll_method' => PollMethod::None]);
        $coreUplink = $this->iface($core, 1, 'port1');
        $this->iface($core, 2, 'port2');
        $edge = $this->iface($access, 7, 'port7');
        $this->iface($access, 1, 'port1');

        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50', '10.0.0.3' => '00:aa:00:00:00:03']));
        // The core sees the PLC (and the access switch) through its port 1.
        $this->record($core, self::fdb([1 => ['00:aa:00:00:00:50', '00:aa:00:00:00:03'], 2 => ['00:aa:00:00:00:99']]));
        $this->record($access, self::fdb([7 => ['00:aa:00:00:00:50'], 1 => ['00:aa:00:00:00:99']]));

        // The PLC on the access switch's port 7, and the access switch itself on the core's port 1.
        $this->assertSame(2, app(SuggestHostLinks::class)());

        $s = LinkSuggestion::where('b_device_id', $pc->id)->sole();
        $this->assertSame('fdb', $s->protocol);
        $this->assertSame([$access->id, $edge->id, $pc->id, null], [$s->a_device_id, $s->a_interface_id, $s->b_device_id, $s->b_interface_id]);
        $up = LinkSuggestion::where('b_device_id', $access->id)->sole();
        $this->assertSame([$core->id, $coreUplink->id], [$up->a_device_id, $up->a_interface_id]);
    }

    public function test_the_port_with_fewest_macs_wins_when_no_switch_mac_is_known(): void
    {
        $router = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $sw1 = Device::factory()->create();
        $sw2 = Device::factory()->create();
        $host = Device::factory()->create(['mgmt_ip' => '10.0.0.50']);
        $this->iface($sw1, 1, 'port1');
        $edge = $this->iface($sw2, 4, 'port4');

        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50']));
        $this->record($sw1, self::fdb([1 => ['00:aa:00:00:00:50', '00:aa:00:00:00:51', '00:aa:00:00:00:52']]));
        $this->record($sw2, self::fdb([4 => ['00:aa:00:00:00:50']]));

        app(SuggestHostLinks::class)();

        $this->assertSame($edge->id, LinkSuggestion::sole()->{$sw2->id < $host->id ? 'a_interface_id' : 'b_interface_id'});
    }

    public function test_two_equally_likely_ports_suggest_nothing(): void
    {
        $router = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $sw1 = Device::factory()->create();
        $sw2 = Device::factory()->create();
        Device::factory()->create(['mgmt_ip' => '10.0.0.50']);
        $this->iface($sw1, 1, 'port1');
        $this->iface($sw2, 1, 'port1');

        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50']));
        $this->record($sw1, self::fdb([1 => ['00:aa:00:00:00:50']]));
        $this->record($sw2, self::fdb([1 => ['00:aa:00:00:00:50']]));

        $this->assertSame(0, app(SuggestHostLinks::class)());
        $this->assertSame(0, LinkSuggestion::count());
    }

    public function test_a_port_already_linked_to_another_device_is_not_a_host_port(): void
    {
        $router = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $sw = Device::factory()->create();
        $ap = Device::factory()->create(['name' => 'ap1']);
        Device::factory()->create(['mgmt_ip' => '10.0.0.50']);
        $toAp = $this->iface($sw, 1, 'port1');
        Link::create(['a_device_id' => $sw->id, 'a_interface_id' => $toAp->id, 'b_device_id' => $ap->id, 'b_interface_id' => null]);

        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50']));
        $this->record($sw, self::fdb([1 => ['00:aa:00:00:00:50']]));

        $this->assertSame(0, app(SuggestHostLinks::class)());
    }

    public function test_a_host_already_linked_there_is_not_suggested_again(): void
    {
        $router = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $sw = Device::factory()->create();
        $host = Device::factory()->create(['mgmt_ip' => '10.0.0.50']);
        $port = $this->iface($sw, 1, 'port1');
        Link::create(['a_device_id' => $sw->id, 'a_interface_id' => $port->id, 'b_device_id' => $host->id, 'b_interface_id' => null]);

        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50']));
        $this->record($sw, self::fdb([1 => ['00:aa:00:00:00:50']]));

        $this->assertSame(0, app(SuggestHostLinks::class)());
        $this->assertSame(0, LinkSuggestion::count());
    }

    public function test_old_tables_and_a_mac_two_devices_claim_place_nothing(): void
    {
        $router = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $sw = Device::factory()->create();
        Device::factory()->create(['mgmt_ip' => '10.0.0.50']);
        Device::factory()->create(['mgmt_ip' => '10.0.0.51']);
        $this->iface($sw, 1, 'port1');

        // Both IPs resolve to one MAC (a VIP, or a stale ARP entry).
        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50', '10.0.0.51' => '00:aa:00:00:00:50']));
        $this->record($sw, self::fdb([1 => ['00:aa:00:00:00:50']]));
        $this->assertSame(0, app(SuggestHostLinks::class)());

        DB::table('arp_entries')->where('ip', '10.0.0.51')->delete();
        DB::table('fdb_entries')->update(['seen_at' => now()->subDay()]);
        $this->assertSame(0, app(SuggestHostLinks::class)());
    }

    public function test_an_ignored_host_suggestion_stays_ignored(): void
    {
        $router = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $sw = Device::factory()->create();
        Device::factory()->create(['mgmt_ip' => '10.0.0.50']);
        $this->iface($sw, 1, 'port1');
        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50']));
        $this->record($sw, self::fdb([1 => ['00:aa:00:00:00:50']]));

        app(SuggestHostLinks::class)();
        LinkSuggestion::query()->update(['status' => 'ignored']);
        app(SuggestHostLinks::class)();

        $this->assertSame('ignored', LinkSuggestion::sole()->status);
    }

    /** The suggestion's interface at $d's end. */
    private static function endAt(LinkSuggestion $s, Device $d): ?int
    {
        return $s->a_device_id === $d->id ? $s->a_interface_id : $s->b_interface_id;
    }

    public function test_two_agent_sites_reusing_an_address_each_place_their_own_host(): void
    {
        $sites = [];
        foreach (['00:aa:00:00:00:0a', '00:aa:00:00:00:0b'] as $mac) {
            $agent = Agent::factory()->create();
            $router = Device::factory()->create(['agent_id' => $agent->id, 'mgmt_ip' => '192.168.1.1']);
            $sw = Device::factory()->create(['agent_id' => $agent->id, 'mgmt_ip' => '192.168.1.2']);
            $host = Device::factory()->create(['agent_id' => $agent->id, 'mgmt_ip' => '192.168.1.10', 'poll_method' => PollMethod::None]);
            $port = $this->iface($sw, 4, 'port4');
            $this->record($router, self::arp(['192.168.1.10' => $mac]));
            $this->record($sw, self::fdb([4 => [$mac]]));
            $sites[] = [$sw, $host, $port];
        }

        $this->assertSame(2, app(SuggestHostLinks::class)());

        foreach ($sites as [$sw, $host, $port]) {
            $s = LinkSuggestion::where('a_device_id', min($sw->id, $host->id))->where('b_device_id', max($sw->id, $host->id))->sole();
            $this->assertSame($port->id, self::endAt($s, $sw));
        }
        $this->assertSame(2, LinkSuggestion::count());
    }

    public function test_an_address_only_another_site_reports_places_nothing(): void
    {
        $siteA = Agent::factory()->create();
        $siteB = Agent::factory()->create();
        $router = Device::factory()->create(['agent_id' => $siteA->id, 'mgmt_ip' => '10.0.0.1']);
        $swA = Device::factory()->create(['agent_id' => $siteA->id]);
        $swB = Device::factory()->create(['agent_id' => $siteB->id]);
        // Site B's only 10.0.0.50; site A's 10.0.0.50 isn't a My Mate device.
        Device::factory()->create(['agent_id' => $siteB->id, 'mgmt_ip' => '10.0.0.50']);
        $this->iface($swA, 1, 'port1');
        $this->iface($swB, 1, 'port1');

        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50']));
        $this->record($swA, self::fdb([1 => ['00:aa:00:00:00:50']]));
        $this->record($swB, self::fdb([1 => ['00:aa:00:00:00:50']]));

        $this->assertSame(0, app(SuggestHostLinks::class)());
        $this->assertSame(0, LinkSuggestion::count());
    }

    public function test_a_host_is_not_placed_on_another_site_s_switch(): void
    {
        $siteA = Agent::factory()->create();
        $host = Device::factory()->create(['agent_id' => $siteA->id, 'mgmt_ip' => '10.0.0.50', 'lldp_chassis_id' => '00:aa:00:00:00:50']);
        $elsewhere = Device::factory()->create(['agent_id' => Agent::factory()->create()->id]);
        $central = Device::factory()->create();
        $this->iface($elsewhere, 1, 'port1');
        $this->iface($central, 1, 'port1');

        $this->record($elsewhere, self::fdb([1 => ['00:aa:00:00:00:50']]));
        $this->record($central, self::fdb([1 => ['00:aa:00:00:00:50']]));

        $this->assertSame(0, app(SuggestHostLinks::class)());
        $this->assertSame(0, LinkSuggestion::where('b_device_id', $host->id)->orWhere('a_device_id', $host->id)->count());
    }

    public function test_a_host_that_moves_port_drops_its_pending_suggestion_for_the_old_one(): void
    {
        $router = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $sw = Device::factory()->create();
        $other = Device::factory()->create();
        $printer = Device::factory()->create(['mgmt_ip' => '10.0.0.50']);
        $old = $this->iface($sw, 5, 'port5');
        $new = $this->iface($sw, 8, 'port8');
        $otherPort = $this->iface($other, 2, 'port2');
        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50']));
        $this->record($sw, self::fdb([5 => ['00:aa:00:00:00:50']]));
        app(SuggestHostLinks::class)();
        $this->assertSame($old->id, self::endAt(LinkSuggestion::sole(), $sw));

        // Left alone: an LLDP suggestion, and an ignored forwarding-table one, for the printer.
        $neighbors = app(RecordNeighbors::class);
        $neighbors->suggest($router->id, null, $printer->id, null, 'lldp');
        $neighbors->suggest($other->id, $otherPort->id, $printer->id, null, 'fdb');
        $ignored = LinkSuggestion::where('protocol', 'fdb')->latest('id')->first();
        $ignored->update(['status' => 'ignored']);

        $this->record($sw, self::fdb([8 => ['00:aa:00:00:00:50']]));
        app(SuggestHostLinks::class)();

        $fdb = LinkSuggestion::where('protocol', 'fdb')->where('status', 'new')->sole();
        $this->assertSame($new->id, self::endAt($fdb, $sw));
        $this->assertSame(1, LinkSuggestion::where('protocol', 'lldp')->count());
        $this->assertTrue($ignored->fresh()->exists);
    }

    public function test_a_port_whose_neighbour_suggestion_has_gone_quiet_can_place_a_host(): void
    {
        $router = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $sw = Device::factory()->create();
        $ap = Device::factory()->create(['name' => 'ap1']);
        $printer = Device::factory()->create(['mgmt_ip' => '10.0.0.50']);
        $port = $this->iface($sw, 5, 'port5');
        // An ignored LLDP suggestion for an AP that used to be on port 5, last heard yesterday.
        app(RecordNeighbors::class)->suggest($sw->id, $port->id, $ap->id, null, 'lldp');
        LinkSuggestion::query()->update(['status' => 'ignored', 'last_seen_at' => now()->subDay()]);

        $this->record($router, self::arp(['10.0.0.50' => '00:aa:00:00:00:50']));
        $this->record($sw, self::fdb([5 => ['00:aa:00:00:00:50']]));

        $this->assertSame(1, app(SuggestHostLinks::class)());
        $this->assertSame($port->id, self::endAt(LinkSuggestion::where('protocol', 'fdb')->sole(), $sw));
        $this->assertSame('ignored', LinkSuggestion::where('protocol', 'lldp')->sole()->status);

        // Still being heard, even ignored, it holds the port.
        LinkSuggestion::query()->delete();
        app(RecordNeighbors::class)->suggest($sw->id, $port->id, $ap->id, null, 'lldp');
        LinkSuggestion::query()->update(['status' => 'ignored']);
        $this->assertSame(0, app(SuggestHostLinks::class)());
    }

    public function test_agent_discovery_carries_the_mac_tables_and_older_agents_send_none(): void
    {
        $agent = Agent::factory()->create();
        $sw = Device::factory()->create(['agent_id' => $agent->id]);
        $mt = Device::factory()->create(['agent_id' => $agent->id]);

        app(IngestAgentResults::class)($agent, ['discovery' => [
            [
                'device_id' => $sw->id,
                'interfaces' => [['if_index' => 5, 'name' => 'port5']],
                'neighbors' => ['walks' => [
                    T::QBRIDGE_FDB_PORT => ['1.0.17.34.51.68.85' => '5'],
                    T::ARP_PHYS_ADDRESS => ['5.10.0.0.9' => 'hex:001122334455'],
                ]],
            ],
            [
                'device_id' => $mt->id,
                'interfaces' => [['if_index' => 3, 'name' => 'ether3']],
                'neighbors' => [
                    'routeros_fdb' => [['mac-address' => '00:11:22:33:44:66', 'on-interface' => 'ether3']],
                    'routeros_arp' => [['address' => '10.0.0.10', 'mac-address' => '00:11:22:33:44:66']],
                ],
            ],
        ]]);

        $this->assertDatabaseHas('fdb_entries', ['device_id' => $sw->id, 'mac' => '00:11:22:33:44:55']);
        $this->assertDatabaseHas('arp_entries', ['device_id' => $sw->id, 'ip' => '10.0.0.9']);
        $this->assertDatabaseHas('fdb_entries', ['device_id' => $mt->id, 'mac' => '00:11:22:33:44:66']);
        $this->assertDatabaseHas('arp_entries', ['device_id' => $mt->id, 'ip' => '10.0.0.10']);
    }

    public function test_the_command_runs(): void
    {
        $this->artisan('mymate:links:suggest-hosts')->assertSuccessful();
    }
}
