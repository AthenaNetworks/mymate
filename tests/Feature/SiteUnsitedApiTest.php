<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Map;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The Sites page's "Devices without a site" tab: GET /api/sites/unsited. */
class SiteUnsitedApiTest extends TestCase
{
    use RefreshDatabase;

    private function device(string $name, DeviceType $type, string $ip, ?Device $parent = null, array $extra = []): Device
    {
        return Device::factory()->create([
            'name' => $name, 'device_type' => $type, 'mgmt_ip' => $ip, 'parent_device_id' => $parent?->id,
        ] + $extra);
    }

    /** @return array<string, array<string, mixed>> rows by device name */
    private function rows(): array
    {
        return collect($this->getJson('/api/sites/unsited')->assertOk()->json('data'))->keyBy('name')->all();
    }

    public function test_it_lists_devices_at_no_site_with_their_grouping(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create(['name' => 'BMT']);
        $router = $this->device('Lakeside Router', DeviceType::Router, '10.27.0.1');
        $this->device('Lakeside Switch', DeviceType::Switch, '10.27.0.2', $router);
        $this->device('Alone', DeviceType::Unknown, '192.168.88.1');
        $this->device('Placed', DeviceType::Switch, '10.4.0.1', null, ['site_id' => $site->id]);
        $this->device('Printer', DeviceType::Unknown, '10.4.0.9');
        $this->device('Provider', DeviceType::Internet, '8.8.8.8');

        $rows = $this->rows();

        // Devices at a site and internet devices aren't listed.
        $this->assertEqualsCanonicalizing(['Lakeside Router', 'Lakeside Switch', 'Alone', 'Printer'], array_keys($rows));
        $this->assertSame(['key' => "router:{$router->id}", 'kind' => 'router', 'label' => 'Lakeside Router', 'via' => 'topology', 'site_id' => null], $rows['Lakeside Switch']['group']);
        $this->assertSame("router:{$router->id}", $rows['Lakeside Router']['group']['key']);
        $this->assertSame('10.27.x', $rows['Lakeside Switch']['block']);
        // On its own: an address block of one still gets a block grouping; the page shows its size.
        $this->assertSame('block', $rows['Alone']['group']['kind']);
        // Most of 10.4.x is at BMT, so the printer leans to it.
        $this->assertSame(['kind' => 'site', 'via' => 'block', 'site_id' => $site->id], array_intersect_key($rows['Printer']['group'], array_flip(['kind', 'via', 'site_id'])));
    }

    public function test_it_lists_the_maps_each_device_is_on(): void
    {
        $this->actingAsUser();
        $a = Map::factory()->create(['name' => 'Core']);
        $b = Map::factory()->create(['name' => 'Annex']);
        $on = $this->device('On two maps', DeviceType::Switch, '10.1.0.1');
        $this->device('On none', DeviceType::Switch, '10.1.0.2');
        DB::table('device_map_positions')->insert([
            ['device_id' => $on->id, 'map_id' => $a->id, 'x' => 0, 'y' => 0],
            ['device_id' => $on->id, 'map_id' => $b->id, 'x' => 0, 'y' => 0],
        ]);

        $rows = $this->rows();

        $this->assertSame([['id' => $b->id, 'name' => 'Annex'], ['id' => $a->id, 'name' => 'Core']], $rows['On two maps']['maps']);
        $this->assertSame([], $rows['On none']['maps']);
    }

    public function test_devices_taken_off_a_site_by_hand_are_flagged(): void
    {
        $this->actingAsUser();
        $this->device('Removed', DeviceType::Switch, '10.1.0.1', null, ['site_source' => 'manual']);
        $this->device('Never placed', DeviceType::Switch, '10.1.0.2');

        $rows = $this->rows();

        $this->assertTrue($rows['Removed']['manual']);
        $this->assertFalse($rows['Never placed']['manual']);
    }

    public function test_it_is_for_admins_only_and_not_read_as_a_site_id(): void
    {
        $this->actingAs(User::factory()->create());
        $this->getJson('/api/sites/unsited')->assertForbidden();

        $this->actingAsUser();
        $this->getJson('/api/sites/unsited')->assertOk()->assertJsonPath('data', []);
    }
}
