<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Outages page's device filter (`scope`, the include / except shape the Availability pages
 * use) on every outage endpoint, and its range names shared with those pages (7d, 30d, 90d), the
 * old ones (1w, 1mo, 3mo) still accepted.
 */
class OutageScopeTest extends TestCase
{
    use RefreshDatabase;

    private Map $office;

    private Map $north;

    private Map $depot;

    private Device $router;

    private Device $ap;

    private Device $northSwitch;

    private Device $depotRouter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-17 18:30:00', 'UTC'));
    }

    private function device(string $name, DeviceType $type, Map $map): Device
    {
        $d = Device::factory()->create(['name' => $name, 'device_type' => $type]);
        DeviceMapPosition::create(['device_id' => $d->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);

        return $d;
    }

    private function down(Device $d, string $start, ?string $end = null): Outage
    {
        $s = CarbonImmutable::parse($start, 'UTC');
        $e = $end !== null ? CarbonImmutable::parse($end, 'UTC') : null;

        return Outage::factory()->for($d)->create(['started_at' => $s, 'ended_at' => $e, 'duration_s' => $e?->getTimestamp() - $s->getTimestamp()]);
    }

    /** Head office with a North campus sub-map, and a separate Depot. */
    private function fleet(): void
    {
        $this->office = Map::factory()->create(['name' => 'Head office']);
        $this->north = Map::factory()->create(['name' => 'North campus', 'parent_map_id' => $this->office->id]);
        $this->depot = Map::factory()->create(['name' => 'Depot']);
        $this->router = $this->device('ho-gw', DeviceType::Router, $this->office);
        $this->ap = $this->device('ho-ap', DeviceType::Ap, $this->office);
        $this->northSwitch = $this->device('nc-sw', DeviceType::Switch, $this->north);
        $this->depotRouter = $this->device('depot-gw', DeviceType::Router, $this->depot);
        foreach ([$this->router, $this->ap, $this->northSwitch, $this->depotRouter] as $d) {
            $this->down($d, '2026-11-17 16:00:00', '2026-11-17 16:20:00');
        }
    }

    private static function scope(array $scope): string
    {
        return 'scope='.rawurlencode(json_encode($scope));
    }

    /** @return list<string> */
    private function listed(string $query): array
    {
        return collect($this->getJson('/api/outages?range=24h&'.$query)->assertOk()->json('data'))->pluck('device_name')->sort()->values()->all();
    }

    public function test_the_scope_filters_the_list(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $this->assertSame(['depot-gw', 'ho-ap', 'ho-gw', 'nc-sw'], $this->listed(''));
        // every device except access points
        $this->assertSame(['depot-gw', 'ho-gw', 'nc-sw'], $this->listed(self::scope(['exclude' => ['device_types' => ['ap']]])));
        // a map with its sub-maps, then without
        $this->assertSame(['ho-ap', 'ho-gw', 'nc-sw'], $this->listed(self::scope(['include' => ['map_ids' => [$this->office->id], 'submaps' => true]])));
        $this->assertSame(['ho-ap', 'ho-gw'], $this->listed(self::scope(['include' => ['map_ids' => [$this->office->id]]])));
        // routers on Head office
        $this->assertSame(['ho-gw'], $this->listed(self::scope(['include' => ['map_ids' => [$this->office->id], 'device_types' => ['router']]])));
        // it narrows on top of the older filters
        $this->assertSame(['depot-gw'], $this->listed('device_types[]=router&'.self::scope(['exclude' => ['map_ids' => [$this->office->id]]])));
    }

    public function test_one_included_map_groups_the_histogram_by_its_sub_maps(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $all = $this->getJson('/api/outages/histogram?range=24h&group_by=map')->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['Head office', 'Depot'], array_column($all['groups'], 'label'));

        $one = $this->getJson('/api/outages/histogram?range=24h&group_by=map&'.self::scope(['include' => ['map_ids' => [$this->office->id], 'submaps' => true]]))->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(
            ["map:{$this->office->id}" => 'Head office (this map)', "map:{$this->north->id}" => 'North campus'],
            collect($one['groups'])->pluck('label', 'key')->all(),
        );
        $this->assertSame(3, array_sum(array_column($one['groups'], 'devices')));
    }

    public function test_the_lanes_sizes_devices_and_long_down_count_follow_the_scope(): void
    {
        $this->actingAsUser();
        $this->fleet();
        $quiet = $this->device('quiet-ap', DeviceType::Ap, $this->depot);
        $this->down($quiet, '2026-11-01 00:00:00'); // down for weeks

        $noAps = self::scope(['exclude' => ['device_types' => ['ap']]]);
        $lanes = collect($this->getJson('/api/outages/lanes?range=24h&group_by=type&'.$noAps)->assertOk()->json('data.lanes'))->keyBy('key');
        $this->assertEqualsCanonicalizing(['type:router', 'type:switch'], $lanes->keys()->all());
        $this->assertSame(2, $lanes['type:router']['size']);

        $devices = $this->getJson('/api/outages/lanes/devices?range=24h&group_by=type&lane=type:router&'.$noAps)->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['ho-gw', 'depot-gw'], array_column($devices['devices'], 'name'));

        $this->assertSame(1, $this->getJson('/api/outages/long-down?range=24h')->assertOk()->json('data.devices'));
        $this->assertSame(0, $this->getJson('/api/outages/long-down?range=24h&'.$noAps)->assertOk()->json('data.devices'));
    }

    public function test_the_range_names_match_the_availability_pages_and_the_old_ones_still_work(): void
    {
        $this->actingAsUser();
        foreach (['7d' => 21600, '30d' => 86400, '90d' => 259200, '1w' => 21600, '1mo' => 86400, '3mo' => 259200, '6mo' => 604800] as $range => $bar) {
            $h = $this->getJson("/api/outages/histogram?range={$range}")->assertOk()->json('data');
            $this->assertSame($range, $h['range']);
            $this->assertSame($bar, $h['bucket_s'], $range);
        }
        $this->getJson('/api/outages?range=30d')->assertOk();
        $this->getJson('/api/outages/lanes?range=90d')->assertOk();
    }

    public function test_a_bad_scope_is_refused(): void
    {
        $this->actingAsUser();
        $this->getJson('/api/outages?range=24h&scope=nope')->assertUnprocessable();
        $this->getJson('/api/outages/histogram?range=24h&'.self::scope(['include' => ['device_types' => ['toaster']]]))->assertUnprocessable();
    }
}
