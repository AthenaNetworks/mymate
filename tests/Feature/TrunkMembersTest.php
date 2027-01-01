<?php

namespace Tests\Feature;

use App\Actions\Polling\DiscoverInterfaces;
use App\Actions\Polling\PollInterfaces;
use App\Enums\PollMethod;
use App\Models\Credential;
use App\Models\Device;
use App\Models\NetworkInterface;
use App\Services\Neighbors\NeighborTables;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsClientException;
use App\Services\Snmp\SnmpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeRouterOsClient;
use Tests\Support\FakeSnmpClient;
use Tests\TestCase;

class TrunkMembersTest extends TestCase
{
    use RefreshDatabase;

    private function device(array $attrs = []): Device
    {
        return Device::factory()->create([
            'poll_method' => PollMethod::Snmp,
            'credential_id' => Credential::factory()->create(['snmp_community' => 'public-test'])->id,
            ...$attrs,
        ]);
    }

    /** @param array<string, array<int|string, string>> $walks config oid key (or OID) => rows */
    private function discover(Device $device, array $names, array $types, array $walks = []): FakeSnmpClient
    {
        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->walks[$oids['if_name']] = $names;
        $snmp->walks[$oids['if_type']] = $types;
        foreach ($walks as $key => $rows) {
            $snmp->walks[$oids[$key] ?? $key] = $rows;
        }
        $this->app->instance(SnmpClient::class, $snmp);
        app(DiscoverInterfaces::class)($device);

        return $snmp;
    }

    /** @return array<string, string|null> port => the trunk it's in */
    private function trunks(Device $device): array
    {
        $ports = NetworkInterface::where('device_id', $device->id)->orderBy('if_index')->get();
        $names = $ports->pluck('name', 'id');

        return $ports->where('is_aggregate', false)->mapWithKeys(
            fn ($p) => [$p->name => $p->aggregate_interface_id === null ? null : $names[$p->aggregate_interface_id]],
        )->all();
    }

    private function trunk(Device $device, string $name): NetworkInterface
    {
        return NetworkInterface::where('device_id', $device->id)->where('name', $name)->firstOrFail();
    }

    private const HP = [33 => '1/B1', 225 => '2/B1', 40 => '1/C1', 982 => 'Trk21', 700 => 'VLAN10'];

    private const HP_TYPES = [33 => '6', 225 => '6', 40 => '6', 982 => '161', 700 => '53'];

    public function test_members_come_from_the_interface_stack_table(): void
    {
        $device = $this->device();
        $snmp = $this->discover($device, self::HP, self::HP_TYPES, [
            // 0 is "nothing above/below"; the VLAN on top of the trunk isn't a member of it
            'if_stack_status' => ['982.33' => '1', '982.225' => '1', '0.982' => '1', '33.0' => '1', '700.982' => '1', '982.700' => '1'],
        ]);

        $this->assertSame(['1/B1' => 'Trk21', '1/C1' => null, '2/B1' => 'Trk21', 'VLAN10' => null], $this->trunks($device));
        $this->assertTrue($this->trunk($device, 'Trk21')->members_complete);
        // nothing left to ask the fallbacks for
        $this->assertNotContains(config('mymate.snmp.oids.lag_port_attached'), array_column($snmp->walkCalls, 'oid'));
    }

    public function test_a_member_that_moved_or_left_is_updated(): void
    {
        $device = $this->device();
        $names = self::HP + [983 => 'Trk22'];
        $types = self::HP_TYPES + [983 => '161'];
        $this->discover($device, $names, $types, ['if_stack_status' => ['982.33' => '1', '982.225' => '1']]);
        $this->discover($device, $names, $types, ['if_stack_status' => ['982.33' => '1', '983.40' => '1']]);

        $this->assertSame(['1/B1' => 'Trk21', '1/C1' => 'Trk22', '2/B1' => null, 'VLAN10' => null], $this->trunks($device));
    }

    public function test_a_removed_trunk_frees_its_members(): void
    {
        $device = $this->device();
        $this->discover($device, self::HP, self::HP_TYPES, ['if_stack_status' => ['982.33' => '1', '982.225' => '1']]);
        $this->discover($device, array_diff_key(self::HP, [982 => 1]), array_diff_key(self::HP_TYPES, [982 => 1]));

        $this->assertSame(['1/B1' => null, '1/C1' => null, '2/B1' => null, 'VLAN10' => null], $this->trunks($device));
    }

    public function test_the_lag_mib_is_the_fallback_and_is_not_trusted_for_down_members(): void
    {
        $device = $this->device();
        $this->discover($device, self::HP, self::HP_TYPES, ['lag_port_attached' => [33 => '982', 225 => '982', 40 => '0', 982 => '982']]);

        $this->assertSame(['1/B1' => 'Trk21', '1/C1' => null, '2/B1' => 'Trk21', 'VLAN10' => null], $this->trunks($device));
        $this->assertFalse($this->trunk($device, 'Trk21')->members_complete);
    }

    public function test_a_static_trunk_is_only_a_trunk_when_it_has_ports_under_it(): void
    {
        $device = $this->device();
        $this->discover($device, [1 => 'A1', 2 => 'A2', 50 => 'Trk1', 51 => 'mux'], [1 => '6', 2 => '117', 50 => '54', 51 => '54'], [
            'if_stack_status' => ['50.1' => '1', '50.2' => '1'],
        ]);

        $this->assertTrue($this->trunk($device, 'Trk1')->is_aggregate);
        $this->assertFalse($this->trunk($device, 'mux')->is_aggregate);
        $this->assertSame(['A1' => 'Trk1', 'A2' => 'Trk1', 'mux' => null], $this->trunks($device));
    }

    private const MT = [1 => 'sfp1', 2 => 'sfp2', 3 => 'ether3', 40 => 'bridge', 44 => 'bond1'];

    private const MT_TYPES = [1 => '6', 2 => '6', 3 => '6', 40 => '209', 44 => '161'];

    public function test_mikrotik_over_snmp_uses_its_lldp_port_paths_and_remembers_a_member_that_goes_down(): void
    {
        $device = $this->device();
        $this->discover($device, self::MT, self::MT_TYPES, [
            NeighborTables::LLDP_LOC_PORT_DESC => [2 => 'bridge/bond1/sfp1', 3 => 'bridge/bond1/sfp2', 4 => 'bridge/ether3'],
        ]);
        $this->assertSame(['sfp1' => 'bond1', 'sfp2' => 'bond1', 'ether3' => null, 'bridge' => null], $this->trunks($device));
        $this->assertFalse($this->trunk($device, 'bond1')->members_complete);

        // sfp2 goes down and drops out of the table: still a member
        $this->discover($device, self::MT, self::MT_TYPES, [NeighborTables::LLDP_LOC_PORT_DESC => [2 => 'bond1/sfp1']]);
        $this->assertSame('bond1', $this->trunks($device)['sfp2']);

        // reported straight under the bridge: it left the bond
        $this->discover($device, self::MT, self::MT_TYPES, [NeighborTables::LLDP_LOC_PORT_DESC => [2 => 'bond1/sfp1', 3 => 'bridge/sfp2']]);
        $this->assertNull($this->trunks($device)['sfp2']);
    }

    public function test_a_port_name_with_a_slash_is_matched_whole(): void
    {
        $device = $this->device();
        $this->discover($device, [1 => '1/B1', 2 => 'bond1'], [1 => '6', 2 => '161'], [NeighborTables::LLDP_LOC_PORT_DESC => [1 => 'br/bond1/1/B1']]);

        $this->assertSame(['1/B1' => 'bond1'], $this->trunks($device));
    }

    private function routerOsLogin(): int
    {
        return Credential::factory()->create(['type' => 'routeros', 'username' => 'view', 'password' => 'test-only'])->id;
    }

    public function test_a_routeros_login_beside_snmp_gives_the_full_member_list(): void
    {
        $device = $this->device(['routeros_credential_id' => $this->routerOsLogin()]);
        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([
            '/interface/bonding/print' => [['.id' => '*2C', 'name' => 'bond1', 'slaves' => 'sfp1,sfp2', 'mode' => '802.3ad']],
        ]));
        $this->discover($device, self::MT, self::MT_TYPES, [NeighborTables::LLDP_LOC_PORT_DESC => [2 => 'bond1/sfp1']]);

        $this->assertSame(['sfp1' => 'bond1', 'sfp2' => 'bond1', 'ether3' => null, 'bridge' => null], $this->trunks($device));
        $this->assertTrue($this->trunk($device, 'bond1')->members_complete);
    }

    public function test_mlag_is_read_with_a_routeros_login_and_kept_when_a_read_falls_back(): void
    {
        $device = $this->device(['routeros_credential_id' => $this->routerOsLogin()]);
        $bond = ['name' => 'bond1', 'slaves' => 'sfp1', 'mode' => '802.3ad', 'mlag-id' => '11'];
        $bridge = ['name' => 'bridge', 'mlag-peer-port' => 'sfp2', 'mlag-priority' => '64'];
        $read = function (array $bond, array $bridge) use ($device): array {
            $this->app->instance(RouterOsClient::class, new FakeRouterOsClient(['/interface/bonding/print' => [$bond], '/interface/bridge/print' => [$bridge]]));
            $this->discover($device, self::MT, self::MT_TYPES);

            return [$this->trunk($device, 'bond1')->mlag_id, NetworkInterface::where('device_id', $device->id)->where('mlag_peer_port', true)->pluck('name')->all()];
        };
        $this->assertSame([11, ['sfp2']], $read($bond, $bridge));

        // The login stops working, or can't read bridges: what was known stays.
        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([], new RouterOsClientException('refused')));
        $this->discover($device, self::MT, self::MT_TYPES, [NeighborTables::LLDP_LOC_PORT_DESC => [2 => 'bond1/sfp1']]);
        $this->assertSame(11, $this->trunk($device, 'bond1')->mlag_id);
        $this->assertSame([11, ['sfp2']], $read($bond, ['message' => 'not enough permissions (9)']));

        // Turned off on the switch.
        $this->assertSame([null, []], $read(['mlag-id' => ''] + $bond, ['mlag-peer-port' => 'none'] + $bridge));
        $this->assertTrue($this->trunk($device, 'bond1')->members_complete);
    }

    public function test_a_refused_routeros_login_falls_back_to_snmp(): void
    {
        $device = $this->device(['routeros_credential_id' => $this->routerOsLogin()]);
        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([], new RouterOsClientException('refused')));
        $this->discover($device, self::MT, self::MT_TYPES, [NeighborTables::LLDP_LOC_PORT_DESC => [2 => 'bond1/sfp1']]);

        $this->assertSame('bond1', $this->trunks($device)['sfp1']);
        $this->assertFalse($this->trunk($device, 'bond1')->members_complete);
        $this->assertNull($device->fresh()->discovery_error);
    }

    public function test_a_failed_read_keeps_what_was_known_and_does_not_fail_discovery(): void
    {
        $device = $this->device();
        $this->discover($device, self::HP, self::HP_TYPES, ['if_stack_status' => ['982.33' => '1', '982.225' => '1']]);

        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->walks = [$oids['if_name'] => self::HP, $oids['if_type'] => self::HP_TYPES];
        $snmp->throwOnWalkOf = [$oids['if_stack_status'] => true];
        $this->app->instance(SnmpClient::class, $snmp);

        $this->assertSame(5, app(DiscoverInterfaces::class)($device));
        $this->assertNull($device->fresh()->discovery_error);
        $this->assertSame('Trk21', $this->trunks($device)['2/B1']);
    }

    public function test_the_api_gives_the_ports_their_trunk(): void
    {
        $device = $this->device();
        $this->discover($device, self::HP, self::HP_TYPES, ['if_stack_status' => ['982.33' => '1', '982.225' => '1']]);
        $trunk = $this->trunk($device, 'Trk21');

        $this->actingAsUser();
        $rows = collect($this->getJson("/api/devices/{$device->id}/interfaces")->assertOk()->json('data'))->keyBy('name');

        $this->assertTrue($rows['Trk21']['is_aggregate']);
        $this->assertTrue($rows['Trk21']['members_complete']);
        $this->assertSame($trunk->id, $rows['1/B1']['aggregate_interface_id']);
        $this->assertNull($rows['1/C1']['aggregate_interface_id']);
        $this->assertFalse($rows['1/C1']['is_aggregate']);
    }

    /** One interface poll, with every port of self::MT at the given ifOperStatus. */
    private function poll(Device $device, array $oper): void
    {
        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->walks[$oids['if_hc_in_octets']] = array_fill_keys(array_keys(self::MT), '1000');
        $snmp->walks[$oids['if_hc_out_octets']] = array_fill_keys(array_keys(self::MT), '1000');
        $snmp->walks[$oids['if_oper_status']] = $oper;
        $this->app->instance(SnmpClient::class, $snmp);
        app(PollInterfaces::class)([$device->id]);
    }

    public function test_a_trunk_is_in_use_from_the_first_time_it_is_seen_up_and_stays_so(): void
    {
        $device = $this->device();
        $this->discover($device, self::MT, self::MT_TYPES);
        $down = [1 => '1', 2 => '2', 3 => '1', 40 => '1', 44 => '2'];

        $this->poll($device, $down);
        $this->assertSame('down', $this->trunk($device, 'bond1')->oper_status);
        $this->assertNull($this->trunk($device, 'bond1')->trunk_seen_up_at);

        $this->travel(1)->minutes();
        $this->poll($device, [44 => '1'] + $down);
        $seen = $this->trunk($device, 'bond1')->trunk_seen_up_at;
        $this->assertNotNull($seen);
        $this->assertNull($this->trunk($device, 'sfp1')->trunk_seen_up_at); // up, but not a trunk

        $this->travel(5)->minutes();
        $this->poll($device, $down);
        $this->discover($device, self::MT, self::MT_TYPES);
        $this->assertSame('down', $this->trunk($device, 'bond1')->oper_status);
        $this->assertTrue($seen->equalTo($this->trunk($device, 'bond1')->trunk_seen_up_at));
    }

    public function test_a_trunk_already_up_when_it_is_learned_counts_as_seen(): void
    {
        $device = $this->device();
        NetworkInterface::create(['device_id' => $device->id, 'if_index' => 44, 'name' => 'bond1', 'oper_status' => 'up']);
        $this->discover($device, self::MT, self::MT_TYPES);

        $this->assertNotNull($this->trunk($device, 'bond1')->trunk_seen_up_at);
    }
}
