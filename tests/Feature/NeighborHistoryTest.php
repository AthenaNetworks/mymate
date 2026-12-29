<?php

namespace Tests\Feature;

use App\Actions\Agent\IngestAgentResults;
use App\Actions\Links\ReadNeighbors;
use App\Actions\Links\RecordNeighbors;
use App\Enums\PollMethod;
use App\Models\Agent;
use App\Models\Credential;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Link;
use App\Models\LinkSuggestion;
use App\Models\Map;
use App\Models\NetworkInterface;
use App\Models\User;
use App\Services\Neighbors\NeighborTables as T;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsClientException;
use App\Services\Snmp\SnmpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeRouterOsClient;
use Tests\Support\FakeSnmpClient;
use Tests\TestCase;

/** Neighbour history and the device page's Neighbors tab, on top of #85 / #106. */
class NeighborHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function iface(Device $d, int $ifIndex, string $name): NetworkInterface
    {
        return NetworkInterface::factory()->create(['device_id' => $d->id, 'if_index' => $ifIndex, 'name' => $name]);
    }

    /**
     * LLDP neighbours, one per entry: [local port number, local port name, remote fields].
     *
     * @param  list<array{0: int, 1: string, 2: array<string, string>}>  $rows
     */
    private function lldp(array $rows, array $errors = []): T
    {
        $walks = [];
        foreach ($rows as $i => [$localNum, $localName, $remote]) {
            $row = "0.{$localNum}.".($i + 1);
            $walks[T::LLDP_LOC_PORT_ID][(string) $localNum] = $localName;
            $walks[T::LLDP_REM_PORT_ID_SUBTYPE][$row] = '5';
            foreach (['chassis' => T::LLDP_REM_CHASSIS_ID, 'name' => T::LLDP_REM_SYS_NAME, 'port' => T::LLDP_REM_PORT_ID] as $key => $oid) {
                if (isset($remote[$key])) {
                    $walks[$oid][$row] = $remote[$key];
                }
            }
            if (isset($remote['ip'])) {
                $walks[T::LLDP_REM_MAN_ADDR][$row.'.1.4.'.$remote['ip']] = '2';
            }
        }

        return new T(walks: $walks, errors: $errors);
    }

    private function record(Device $d, T $tables): void
    {
        app(RecordNeighbors::class)($d, $tables);
    }

    private function sightings(Device $d): Collection
    {
        return DB::table('neighbor_sightings')->where('device_id', $d->id)->orderBy('id')->get();
    }

    public function test_every_neighbour_is_kept_including_ones_that_are_not_my_mate_devices(): void
    {
        $sw = Device::factory()->create(['name' => 'sw1']);
        $port1 = $this->iface($sw, 1, 'ether1');
        $this->iface($sw, 2, 'ether2');
        $core = Device::factory()->create(['name' => 'core1', 'mgmt_ip' => '10.0.0.1']);

        $this->record($sw, $this->lldp([
            [1, 'ether1', ['name' => 'core1', 'port' => 'sfp1', 'ip' => '10.0.0.1']],
            [2, 'ether2', ['name' => 'desk-phone-12', 'chassis' => "\x00\x11\x22\x33\x44\x55", 'port' => 'LAN']],
        ]));

        $rows = $this->sightings($sw)->keyBy('remote_name');
        $this->assertCount(2, $rows);
        $this->assertSame($core->id, (int) $rows['core1']->remote_device_id);
        $this->assertSame($port1->id, (int) $rows['core1']->interface_id);
        $phone = $rows['desk-phone-12'];
        $this->assertNull($phone->remote_device_id);
        $this->assertSame('00:11:22:33:44:55', $phone->remote_chassis_id);
        $this->assertSame(['LAN'], json_decode($phone->remote_ports, true));
        // Only the My Mate device became a link suggestion, as before.
        $this->assertSame(1, LinkSuggestion::count());
        $this->assertNotNull($sw->fresh()->neighbors_read_at);
        $this->assertNull($sw->fresh()->neighbor_error);
    }

    public function test_a_neighbour_still_there_moves_its_last_seen_and_a_repatched_one_leaves_history(): void
    {
        $sw = Device::factory()->create();
        $this->iface($sw, 5, 'ether5');
        $this->iface($sw, 7, 'ether7');

        $this->travelTo(now()->subHour());
        $this->record($sw, $this->lldp([[5, 'ether5', ['name' => 'r1', 'port' => 'ether1']]]));
        $first = $this->sightings($sw)->sole();

        $this->travelBack();
        $this->record($sw, $this->lldp([[5, 'ether5', ['name' => 'r1', 'port' => 'ether1']]]));
        $again = $this->sightings($sw)->sole();
        $this->assertSame($first->first_seen_at, $again->first_seen_at);
        $this->assertNotSame($first->last_seen_at, $again->last_seen_at);

        // r1 moves from ether5 to ether7: a new row, and ether5's stops moving.
        $this->travel(10)->minutes();
        $this->record($sw, $this->lldp([[7, 'ether7', ['name' => 'r1', 'port' => 'ether1']]]));
        $rows = $this->sightings($sw);
        $this->assertCount(2, $rows);
        $this->assertSame($again->last_seen_at, $rows[0]->last_seen_at);
        $this->assertSame('ether7', $rows[1]->local_port);
    }

    public function test_a_failed_neighbour_read_keeps_the_history_current_rather_than_gone(): void
    {
        $this->actingAs(User::factory()->create());
        $cred = Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 'public']);
        $sw = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);
        $this->iface($sw, 1, 'ether1');
        $this->record($sw, $this->lldp([[1, 'ether1', ['name' => 'r1', 'port' => 'ether1']]]));
        $readAt = $sw->fresh()->neighbors_read_at;

        $snmp = new FakeSnmpClient;
        $snmp->throwOnWalk = true;
        $this->app->instance(SnmpClient::class, $snmp);
        $this->travel(10)->minutes();
        $this->record($sw->fresh(), app(ReadNeighbors::class)($sw->fresh()));

        // The last full read stands, so r1 is still current; why is #121's neighbor_error.
        $this->assertEquals($readAt, $sw->fresh()->neighbors_read_at);
        $this->assertNotNull($sw->fresh()->neighbor_error);
        $data = $this->getJson("/api/devices/{$sw->id}/neighbors")->assertOk()->json('data');
        $this->assertSame(['r1'], array_column($data['neighbors'], 'remote_name'));
        $this->assertTrue($data['neighbors'][0]['current']);
        $this->assertSame($sw->fresh()->neighbor_error, $data['error']);
    }

    public function test_a_routeros_mac_table_the_user_may_not_read_is_reported_and_the_rest_still_recorded(): void
    {
        $cred = Credential::factory()->create(['type' => 'routeros', 'username' => 'api', 'password' => 'x']);
        $mt = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'credential_id' => $cred->id]);
        $this->iface($mt, 1, 'ether1');
        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([
            '/ip/neighbor/print' => [['interface' => 'ether1', 'identity' => 'cap-1', 'mac-address' => '00:0C:42:00:00:01', 'discovered-by' => 'mndp']],
            '/interface/bridge/host/print' => new RouterOsClientException('not enough permissions'),
        ]));

        $this->record($mt, app(ReadNeighbors::class)($mt));

        $this->assertSame('fdb: not enough permissions', $mt->fresh()->neighbor_error);
        $this->assertNotNull($mt->fresh()->neighbors_read_at); // LLDP / MNDP itself was read
        $row = $this->sightings($mt)->sole();
        $this->assertSame('mndp', $row->protocol);
        $this->assertSame('cap-1', $row->remote_name);
    }

    public function test_agent_devices_keep_history_too(): void
    {
        $agent = Agent::factory()->create();
        $dev = Device::factory()->create(['agent_id' => $agent->id]);

        app(IngestAgentResults::class)($agent, ['discovery' => [[
            'device_id' => $dev->id,
            'interfaces' => [['if_index' => 1, 'name' => 'ether1']],
            'neighbors' => ['walks' => [
                T::LLDP_LOC_PORT_ID => ['1' => 'ether1'],
                T::LLDP_REM_SYS_NAME => ['0.1.1' => 'printer-3'],
            ]],
        ]]]);

        $this->assertSame('printer-3', $this->sightings($dev)->sole()->remote_name);
    }

    public function test_history_older_than_the_setting_is_dropped(): void
    {
        config(['mymate.neighbors.history_days' => 7]);
        $sw = Device::factory()->create();
        $this->iface($sw, 1, 'ether1');
        $this->iface($sw, 2, 'ether2');

        $this->travelTo(now()->subDays(8));
        $this->record($sw, $this->lldp([[1, 'ether1', ['name' => 'old-thing']]]));
        $this->travelBack();
        $this->record($sw, $this->lldp([[2, 'ether2', ['name' => 'new-thing']]]));

        $this->assertSame(['new-thing'], $this->sightings($sw)->pluck('remote_name')->all());
    }

    public function test_the_tab_shows_current_neighbours_with_link_status_and_history_on_request(): void
    {
        $this->actingAs(User::factory()->create());
        $sw = Device::factory()->create(['name' => 'sw1']);
        $p1 = $this->iface($sw, 1, 'ether1');
        $p2 = $this->iface($sw, 2, 'ether2');
        $this->iface($sw, 3, 'ether3');
        $linked = Device::factory()->create(['name' => 'linked-one', 'mgmt_ip' => '10.0.0.1']);
        $linkedIf = $this->iface($linked, 1, 'ether1');
        $suggested = Device::factory()->create(['name' => 'suggested-one', 'mgmt_ip' => '10.0.0.2']);
        Link::create(['a_device_id' => $sw->id, 'a_interface_id' => $p1->id, 'b_device_id' => $linked->id, 'b_interface_id' => $linkedIf->id]);

        $this->travelTo(now()->subHour());
        $this->record($sw, $this->lldp([[3, 'ether3', ['name' => 'gone-phone']]]));
        $this->travelBack();
        $this->record($sw, $this->lldp([
            [1, 'ether1', ['name' => 'linked-one', 'ip' => '10.0.0.1', 'port' => 'ether1']],
            [2, 'ether2', ['name' => 'suggested-one', 'ip' => '10.0.0.2']],
        ]));

        $now = $this->getJson("/api/devices/{$sw->id}/neighbors")->assertOk()->json('data');
        $this->assertNotNull($now['read_at']);
        $this->assertSame(['linked-one', 'suggested-one'], array_column($now['neighbors'], 'remote_name'));
        $this->assertSame(['linked', 'suggested'], array_column($now['neighbors'], 'link'));
        $this->assertSame('ether2', $now['neighbors'][1]['interface']['name']);
        $this->assertSame($p2->id, $now['neighbors'][1]['interface']['id']);
        $this->assertSame(['id' => $suggested->id, 'name' => 'suggested-one'], $now['neighbors'][1]['device']);
        $this->assertTrue($now['neighbors'][0]['current']);

        $all = $this->getJson("/api/devices/{$sw->id}/neighbors?history=1")->assertOk()->json('data');
        $this->assertSame(['linked-one', 'suggested-one', 'gone-phone'], array_column($all['neighbors'], 'remote_name'));
        $this->assertFalse($all['neighbors'][2]['current']);
        $this->assertNull($all['neighbors'][2]['link']);
    }

    public function test_the_tab_resolves_learned_macs_to_ips_and_devices(): void
    {
        $this->actingAs(User::factory()->create());
        $router = Device::factory()->create(['name' => 'router']);
        $sw = Device::factory()->create(['name' => 'sw1']);
        $p5 = $this->iface($sw, 5, 'ether5');
        $ap = Device::factory()->create(['name' => 'ap-lobby', 'mgmt_ip' => '10.1.0.20']);
        $now = now();
        DB::table('fdb_entries')->insert([
            ['device_id' => $sw->id, 'interface_id' => $p5->id, 'mac' => 'aa:aa:aa:00:00:01', 'vlan' => 10, 'seen_at' => $now],
            ['device_id' => $sw->id, 'interface_id' => $p5->id, 'mac' => 'aa:aa:aa:00:00:02', 'vlan' => null, 'seen_at' => $now],
        ]);
        DB::table('arp_entries')->insert([
            ['device_id' => $router->id, 'ip' => '10.1.0.20', 'mac' => 'aa:aa:aa:00:00:01', 'seen_at' => $now],
            ['device_id' => $sw->id, 'ip' => '10.1.0.20', 'mac' => 'aa:aa:aa:00:00:01', 'seen_at' => $now],
        ]);
        $sw->forceFill(['neighbors_read_at' => $now])->save();

        $data = $this->getJson("/api/devices/{$sw->id}/neighbors")->assertOk()->json('data');

        $port = $data['ports'][0];
        $this->assertSame('ether5', $port['interface']['name']);
        $this->assertSame(['ip' => '10.1.0.20', 'device' => ['id' => $ap->id, 'name' => 'ap-lobby']], ['ip' => $port['macs'][0]['ip'], 'device' => $port['macs'][0]['device']]);
        $this->assertSame(10, $port['macs'][0]['vlan']);
        $this->assertNull($port['macs'][1]['ip']);
        $this->assertSame([['ip' => '10.1.0.20', 'mac' => 'aa:aa:aa:00:00:01', 'device' => ['id' => $ap->id, 'name' => 'ap-lobby']]], $data['arp']);
        $this->assertFalse($data['truncated']);
    }

    public function test_a_device_never_read_or_with_nothing_to_read_says_so(): void
    {
        $this->actingAs(User::factory()->create());
        $ping = Device::factory()->create(['poll_method' => PollMethod::None]);

        $data = $this->getJson("/api/devices/{$ping->id}/neighbors")->assertOk()->json('data');

        $this->assertFalse($data['supported']);
        $this->assertNull($data['read_at']);
        $this->assertSame([], $data['neighbors']);
        $this->assertSame([], $data['ports']);
    }

    public function test_restricted_operators_cannot_see_neighbour_data(): void
    {
        // On a map they're granted, so it's the route that's refused, not the device that's hidden.
        $map = Map::factory()->create();
        $sw = Device::factory()->create();
        DeviceMapPosition::create(['device_id' => $sw->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        $user = User::factory()->create(['is_admin' => false, 'restricted' => true]);
        $user->maps()->attach($map->id);

        $this->actingAs($user);
        $this->getJson("/api/devices/{$sw->id}/summary")->assertOk();
        $this->getJson("/api/devices/{$sw->id}/neighbors")->assertForbidden();
    }
}
