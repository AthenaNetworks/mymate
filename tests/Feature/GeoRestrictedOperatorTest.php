<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\NetworkInterface;
use App\Models\Site;
use App\Models\SiteLink;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Geo page's feeds for restricted operators (GitHub #28): they may call them, see only their
 * own devices (still positioned through uplinks they can't see), only the backhauls between
 * sites holding their devices, and can look up addresses for the Geo search.
 */
class GeoRestrictedOperatorTest extends TestCase
{
    use RefreshDatabase;

    private Map $north;

    private Map $south;

    protected function setUp(): void
    {
        parent::setUp();
        $this->north = Map::factory()->create(['name' => 'North']);
        $this->south = Map::factory()->create(['name' => 'South']);
    }

    private function on(Map $map, Device $device): Device
    {
        DeviceMapPosition::create(['device_id' => $device->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);

        return $device;
    }

    private function restrictedTo(Map $map): User
    {
        $user = User::factory()->create(['is_admin' => false, 'restricted' => true]);
        $user->maps()->attach($map->id);

        return $user;
    }

    private function groupRestrictedTo(Map $map): User
    {
        $group = new UserGroup(['name' => 'North team']);
        $group->restricted = true;
        $group->save();
        $group->maps()->attach($map->id);
        $user = User::factory()->create(['is_admin' => false, 'restricted' => false]);
        $user->groups()->attach($group->id);

        return $user;
    }

    /** @return array<int> */
    private function feedIds(): array
    {
        return collect($this->getJson('/api/geo/devices')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    }

    public function test_a_restricted_operator_sees_only_their_own_devices_on_the_geo_feed(): void
    {
        $mine = $this->on($this->north, Device::factory()->create(['latitude' => 1.0, 'longitude' => 2.0]));
        $this->on($this->south, Device::factory()->create(['latitude' => 3.0, 'longitude' => 4.0]));

        $this->actingAs($this->restrictedTo($this->north));

        $this->assertSame([$mine->id], $this->feedIds());
    }

    public function test_a_device_is_positioned_through_an_uplink_the_operator_cant_see(): void
    {
        $tower = $this->on($this->south, Device::factory()->create(['latitude' => -27.4, 'longitude' => 153.1]));
        $cpe = $this->on($this->north, Device::factory()->create([
            'latitude' => null, 'longitude' => null, 'parent_device_id' => $tower->id,
        ]));

        $this->actingAs($this->restrictedTo($this->north));

        $rows = $this->getJson('/api/geo/devices')->assertOk()->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame($cpe->id, $rows[0]['id']);
        $this->assertSame(-27.4, $rows[0]['lat']);
        $this->assertSame(153.1, $rows[0]['lng']);
    }

    public function test_group_restriction_scopes_the_geo_feed_the_same_way(): void
    {
        $tower = $this->on($this->south, Device::factory()->create(['latitude' => 5.0, 'longitude' => 6.0]));
        $cpe = $this->on($this->north, Device::factory()->create([
            'latitude' => null, 'longitude' => null, 'parent_device_id' => $tower->id,
        ]));

        $this->actingAs($this->groupRestrictedTo($this->north));

        $this->assertSame([$cpe->id], $this->feedIds());
        $this->getJson('/api/geo/backhauls')->assertOk();
    }

    public function test_backhauls_are_limited_to_sites_holding_the_operators_devices(): void
    {
        $a = Site::factory()->at(40.0, -100.0)->create();
        $b = Site::factory()->at(41.0, -101.0)->create();
        $c = Site::factory()->at(42.0, -102.0)->create();
        $this->on($this->north, Device::factory()->create(['site_id' => $a->id]));
        $this->on($this->north, Device::factory()->create(['site_id' => $b->id]));
        $this->on($this->south, Device::factory()->create(['site_id' => $c->id]));
        $ab = SiteLink::create(['site_a_id' => $a->id, 'site_b_id' => $b->id, 'media_type' => 'wireless']);
        SiteLink::create(['site_a_id' => $b->id, 'site_b_id' => $c->id, 'media_type' => 'fiber']);

        $this->actingAs($this->restrictedTo($this->north));

        $ids = collect($this->getJson('/api/geo/backhauls')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$ab->id], $ids);
    }

    public function test_a_restricted_operator_with_no_devices_gets_empty_feeds(): void
    {
        $a = Site::factory()->at(40.0, -100.0)->create();
        $b = Site::factory()->at(41.0, -101.0)->create();
        $this->on($this->south, Device::factory()->create(['site_id' => $a->id]));
        SiteLink::create(['site_a_id' => $a->id, 'site_b_id' => $b->id, 'media_type' => 'fiber']);

        $this->actingAs($this->restrictedTo($this->north));

        $this->assertSame([], $this->feedIds());
        $this->assertSame([], $this->getJson('/api/geo/backhauls')->assertOk()->json('data'));
    }

    public function test_a_restricted_operator_can_look_up_an_address(): void
    {
        config(['mymate.map.geocoder_url' => 'https://geo.example/search']);
        Http::fake(['geo.example/*' => Http::response([['lat' => '39.6', 'lon' => '-119.25', 'display_name' => 'Fernley']])]);

        $this->actingAs($this->restrictedTo($this->north));

        $this->getJson('/api/geocode?q=Fernley')
            ->assertOk()
            ->assertJsonPath('data.lat', 39.6)
            ->assertJsonPath('data.label', 'Fernley');
    }

    public function test_the_geo_menus_and_search_only_reach_what_a_restricted_operator_may_see(): void
    {
        $mine = $this->on($this->north, Device::factory()->create(['name' => 'north-ap', 'latitude' => 1.0, 'longitude' => 2.0]));
        $this->on($this->south, $mine); // also on a map they can't see
        $theirs = $this->on($this->south, Device::factory()->create(['name' => 'south-ap', 'latitude' => 3.0, 'longitude' => 4.0]));
        $this->on($this->north, Device::factory()->create(['name' => 'north-cpe', 'latitude' => null, 'longitude' => null]));
        $this->on($this->south, Device::factory()->create(['name' => 'south-cpe', 'latitude' => null, 'longitude' => null]));

        $this->actingAs($this->restrictedTo($this->north));

        // The page's settings come through the map config, which they may read.
        $this->getJson('/api/map-config')->assertOk()->assertJsonStructure(['data' => ['geo_refresh_seconds', 'geo_pulse_ms', 'geo_auto_zoom_max']]);

        // The device menu: its summary lists only the maps they can see, and another's device is a 404.
        $maps = collect($this->getJson("/api/devices/{$mine->id}/summary")->assertOk()->json('data.maps'))->pluck('name')->all();
        $this->assertSame(['North'], $maps);
        $this->getJson("/api/devices/{$theirs->id}/summary")->assertNotFound();

        // The search's "Not placed" rows only hold their own devices.
        $names = collect($this->getJson('/api/devices?geo=unplaced&q=cpe&fields=summary')->assertOk()->json('data'))->pluck('name')->all();
        $this->assertSame(['north-cpe'], $names);

        // The Geo refresh setting itself stays with admins.
        $this->getJson('/api/settings')->assertForbidden();
        $this->putJson('/api/settings', ['settings' => [['key' => 'geomap.refresh_interval', 'value' => 0]]])->assertForbidden();
    }

    public function test_admins_and_unrestricted_operators_still_get_everything(): void
    {
        $a = Site::factory()->at(40.0, -100.0)->create();
        $b = Site::factory()->at(41.0, -101.0)->create();
        $one = $this->on($this->north, Device::factory()->create(['site_id' => $a->id]));
        $two = $this->on($this->south, Device::factory()->create(['site_id' => $b->id]));
        $link = SiteLink::create(['site_a_id' => $a->id, 'site_b_id' => $b->id, 'media_type' => 'fiber']);
        $expected = collect([$one->id, $two->id])->sort()->values()->all();

        foreach ([User::factory()->admin()->create(), User::factory()->create(['is_admin' => false, 'restricted' => false])] as $user) {
            $this->actingAs($user);
            $this->assertSame($expected, $this->feedIds());
            $this->assertSame([$link->id], collect($this->getJson('/api/geo/backhauls')->assertOk()->json('data'))->pluck('id')->all());
        }
    }

    private function port(Device $device): NetworkInterface
    {
        return NetworkInterface::factory()->create([
            'device_id' => $device->id, 'oper_status' => 'up', 'speed_mbps' => 1000,
            'bps_in' => 1_000_000, 'bps_out' => 2_000_000, 'last_ts' => now(),
        ]);
    }

    public function test_backhaul_live_fields_are_only_filled_when_both_bound_devices_are_visible(): void
    {
        $a = Site::factory()->at(40.0, -100.0)->create();
        $b = Site::factory()->at(41.0, -101.0)->create();
        $c = Site::factory()->at(42.0, -102.0)->create();
        $mineAtA = $this->on($this->north, Device::factory()->create(['site_id' => $a->id]));
        $mineAtB = $this->on($this->north, Device::factory()->create(['site_id' => $b->id]));
        $this->on($this->north, Device::factory()->create(['site_id' => $c->id]));
        // A hidden router at site c carries the b-c circuit, alongside the operator's own device there.
        $hiddenAtC = $this->on($this->south, Device::factory()->create(['site_id' => $c->id]));

        $ab = SiteLink::create([
            'site_a_id' => $a->id, 'site_b_id' => $b->id,
            'a_interface_id' => $this->port($mineAtA)->id, 'b_interface_id' => $this->port($mineAtB)->id,
        ]);
        $bc = SiteLink::create([
            'site_a_id' => $b->id, 'site_b_id' => $c->id,
            'a_interface_id' => $this->port($mineAtB)->id, 'b_interface_id' => $this->port($hiddenAtC)->id,
            'role' => 'backup',
        ]);

        $this->actingAs($this->restrictedTo($this->north));

        $rows = collect($this->getJson('/api/geo/backhauls')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame([$ab->id, $bc->id], $rows->keys()->sort()->values()->all());

        $this->assertSame('up', $rows[$ab->id]['state']);
        $this->assertSame($ab->a_interface_id, $rows[$ab->id]['a_interface_id']);
        $this->assertNotNull($rows[$ab->id]['bps_ab']);

        // Still drawn, with what the operator may know (role, coordinates), but nothing from the ports.
        $hidden = $rows[$bc->id];
        $this->assertSame('backup', $hidden['role']);
        foreach (['state', 'reason', 'a_interface_id', 'b_interface_id', 'bps_ab', 'bps_ba', 'util', 'capacity_ab_mbps', 'sampled_at'] as $key) {
            $this->assertNull($hidden[$key], $key);
        }
    }
}
