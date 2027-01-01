<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use App\Models\User;
use App\Support\DeviceScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** GET /api/availability (and /preview): every map's uptime at once, with a device filter. */
class AvailabilityPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-09-26 12:00:00', 'UTC'));
    }

    private function device(array $maps, array $attrs = []): Device
    {
        $d = Device::factory()->create($attrs);
        $d->forceFill(['created_at' => Carbon::parse('2026-09-01 00:00:00', 'UTC')])->saveQuietly();
        foreach ($maps as $map) {
            DeviceMapPosition::create(['device_id' => $d->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        }

        return $d;
    }

    private function outage(Device $d, string $start, ?string $end): void
    {
        $s = Carbon::parse($start, 'UTC');
        $e = $end !== null ? Carbon::parse($end, 'UTC') : null;
        Outage::factory()->create([
            'device_id' => $d->id, 'started_at' => $s, 'ended_at' => $e,
            'duration_s' => $e !== null ? (int) $s->diffInSeconds($e) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function page(string $query = 'range=24h'): array
    {
        return $this->getJson("/api/availability?{$query}")->assertOk()->json('data');
    }

    private static function map(array $data, Map $map): array
    {
        return collect($data['maps'])->firstWhere('id', $map->id);
    }

    private static function scope(array $scope): string
    {
        return 'scope='.rawurlencode(json_encode($scope));
    }

    public function test_every_map_has_its_own_figures_and_a_parent_map_rolls_up_its_sub_maps(): void
    {
        $this->actingAsUser();
        $region = Map::factory()->create(['name' => 'Region']);
        $depot = Map::factory()->create(['name' => 'Depot', 'parent_map_id' => $region->id]);
        $lab = Map::factory()->create(['name' => 'Lab']);

        $router = $this->device([$region]);
        $ap = $this->device([$depot]);
        $shared = $this->device([$depot, $lab]); // on two maps: counts in each, once overall
        $this->outage($router, '2026-09-26 10:00:00', '2026-09-26 11:00:00');
        $this->outage($ap, '2026-09-26 10:30:00', '2026-09-26 10:40:00');
        $this->outage($shared, '2026-09-26 11:50:00', null); // still down

        $data = $this->page();
        $this->assertSame(144, $data['bucket_count']);
        $this->assertSame(3, $data['summary']['devices']);
        $this->assertSame(3, $data['summary']['with_downtime']);
        $this->assertSame(1, $data['summary']['down_now']);
        $this->assertSame(0, $data['summary']['on_no_map']);

        $r = self::map($data, $region);
        $this->assertNull($r['parent_id']);
        $this->assertTrue($r['has_children']);
        $this->assertSame(1, $r['own']['devices']);
        $this->assertSame(3600, $r['own']['down_s']);
        $this->assertSame(3, $r['rolled']['devices']);
        $this->assertSame(3600 + 600 + 600, $r['rolled']['down_s']);
        $this->assertSame(1, $r['rolled']['down_now']);
        $this->assertEqualsWithDelta(round((95.83 + 99.31 + 99.31) / 3, 2), $r['rolled']['uptime_pct'], 0.011);

        // 10-minute slices from 12:00 yesterday: 10:30 is slice 135, when two of the three were down
        $cell = collect($r['rolled']['cells'])->firstWhere(0, 135);
        $this->assertSame(2, $cell[1]);
        $this->assertSame(0, $cell[2]);
        $this->assertEqualsCanonicalizing([$router->id, $ap->id], $cell[3]);
        $this->assertSame($router->name, $data['names'][$router->id]);

        $d = self::map($data, $depot);
        $this->assertSame($region->id, $d['parent_id']);
        $this->assertNull($d['rolled']); // nothing below it: the same as its own figures
        $this->assertSame(2, $d['own']['devices']);
        $this->assertSame(1, self::map($data, $lab)['own']['devices']);
    }

    public function test_lanes_split_parent_down_from_down(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        $parent = $this->device([$map]);
        $child = $this->device([$map], ['parent_device_id' => $parent->id]);
        $this->outage($parent, '2026-09-26 08:00:00', '2026-09-26 08:30:00');
        $this->outage($child, '2026-09-26 08:00:00', '2026-09-26 08:30:00');

        $own = self::map($this->page(), $map)['own'];
        $this->assertSame(2, $own['outages']);
        $this->assertSame(1, $own['parent_outages']);
        $cell = collect($own['cells'])->firstWhere(0, 120); // 08:00
        $this->assertSame([1, 1], [$cell[1], $cell[2]]);
    }

    public function test_reboots_are_counted_per_map_and_slice_with_their_hints(): void
    {
        $this->actingAsUser();
        $region = Map::factory()->create(['name' => 'Region']);
        $depot = Map::factory()->create(['name' => 'Depot', 'parent_map_id' => $region->id]);
        $router = $this->device([$region]);
        $ap = $this->device([$depot]);
        $paused = $this->device([$depot], ['monitored' => false]);
        $this->outage($router, '2026-09-26 08:00:00', '2026-09-26 08:20:00');
        $boot = fn (Device $d, string $at) => \DB::table('device_reboots')->insert(['device_id' => $d->id, 'booted_at' => Carbon::parse($at, 'UTC'), 'previous_uptime_s' => 1000, 'created_at' => now()]);
        $boot($router, '2026-09-26 08:21:00'); // just after its outage: likely power
        $boot($ap, '2026-09-26 08:25:00'); // no outage: silent, same 10-minute slice (122)
        $boot($ap, '2026-09-25 20:00:00'); // slice 48
        $boot($ap, '2026-09-24 20:00:00'); // before the range
        $boot($paused, '2026-09-26 08:22:00'); // not monitored: not counted

        $data = $this->page();
        $this->assertSame(3, $data['summary']['reboots']);
        $this->assertSame(2, $data['summary']['reboots_silent']);

        $rolled = self::map($data, $region)['rolled'];
        $this->assertSame(3, $rolled['reboots']);
        $this->assertSame(2, $rolled['reboots_silent']);
        $this->assertSame([48, 1, 1, 0, [$ap->id]], $rolled['reboot_cells'][0]);
        $cell = $rolled['reboot_cells'][1];
        $this->assertSame([122, 2, 1, 0], array_slice($cell, 0, 4));
        $this->assertEqualsCanonicalizing([$router->id, $ap->id], $cell[4]);
        $this->assertSame($ap->name, $data['names'][$ap->id]);

        $own = self::map($data, $region)['own'];
        $this->assertSame([[122, 1, 0, 0, [$router->id]]], $own['reboot_cells']);
        $this->assertSame(2, self::map($data, $depot)['own']['reboots']);
    }

    public function test_the_filter_decides_which_devices_count(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        $cameras = Map::factory()->create();
        $router = $this->device([$map], ['device_type' => DeviceType::Router]);
        $odd = $this->device([$map], ['device_type' => DeviceType::Unknown]);
        $cam = $this->device([$cameras], ['device_type' => DeviceType::Unknown]);
        $this->outage($odd, '2026-09-26 10:00:00', '2026-09-26 11:00:00');

        $data = $this->page('range=24h&'.self::scope(['exclude' => ['device_types' => ['unknown']]]));
        $this->assertTrue($data['filtered']);
        $this->assertSame(3, $data['visible_devices']);
        $this->assertSame(1, $data['summary']['devices']);
        $this->assertSame(0, $data['summary']['with_downtime']);
        $this->assertSame(1, self::map($data, $map)['own']['devices']);
        $this->assertSame(0, self::map($data, $cameras)['own']['devices']); // the page drops it

        // the same filter on the map report an opened map shows
        $report = $this->getJson("/api/maps/{$map->id}/availability?range=24h&".self::scope(['exclude' => ['device_types' => ['unknown']]]))->assertOk()->json('data');
        $this->assertSame([$router->id], array_column($report['devices'], 'id'));

        $preview = $this->getJson('/api/availability/preview?'.self::scope(['include' => ['map_ids' => [$cameras->id]]]))->assertOk()->json('data');
        $this->assertSame([false, 1, 3], [$preview['all'], $preview['count'], $preview['total']]);
        $this->assertSame([['id' => $cam->id, 'name' => $cam->name]], $preview['sample']);
    }

    public function test_a_bad_filter_or_range_is_refused(): void
    {
        $this->actingAsUser();
        $this->getJson('/api/availability?scope=not-json')->assertUnprocessable()->assertJsonValidationErrors('scope');
        $this->getJson('/api/availability?'.self::scope(['exclude' => ['device_types' => ['toaster']]]))->assertUnprocessable();
        $this->getJson('/api/availability?range=1y')->assertUnprocessable();
    }

    public function test_restricted_operators_need_the_outages_grant_and_see_only_their_maps(): void
    {
        $granted = Map::factory()->create();
        $hidden = Map::factory()->create();
        $mine = $this->device([$granted]);
        $theirs = $this->device([$hidden]);
        $user = User::factory()->create(['is_admin' => false, 'restricted' => true]);
        $user->maps()->attach($granted->id);
        $this->actingAs($user);

        $this->getJson('/api/availability')->assertForbidden();
        $this->getJson('/api/availability/preview')->assertForbidden();

        $user->forceFill(['permissions' => ['outages']])->save();
        $this->actingAs($user->fresh());
        $data = $this->page();
        $this->assertSame([$granted->id], array_column($data['maps'], 'id'));
        $this->assertSame(1, $data['visible_devices']);

        // a filter naming a device they can't see can't widen what they get
        $wide = $this->page('range=24h&'.self::scope(['include' => ['device_ids' => [$mine->id, $theirs->id]]]));
        $this->assertSame(1, $wide['summary']['devices']);
        $preview = $this->getJson('/api/availability/preview?'.self::scope(['include' => ['device_ids' => [$theirs->id]]]))->json('data');
        $this->assertSame([0, 1, []], [$preview['count'], $preview['total'], $preview['sample']]);
    }

    public function test_scope_filter_keeps_only_what_the_scope_covers(): void
    {
        $a = Device::factory()->create(['device_type' => DeviceType::Router]);
        $b = Device::factory()->create(['device_type' => DeviceType::Ap]);
        $ids = [$a->id, $b->id];

        $this->assertSame($ids, DeviceScope::filter($ids, null));
        $this->assertSame([$a->id], DeviceScope::filter($ids, ['exclude' => ['device_types' => ['ap']]]));
        $this->assertSame([$b->id], DeviceScope::filter($ids, ['include' => ['device_types' => ['ap']]]));
        $this->assertSame([$a->id], DeviceScope::filter([$a->id], ['include' => ['device_ids' => [$a->id, 999999]]]));
    }

    public function test_six_hours_has_five_minute_slices(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        $d = $this->device([$map]);
        $this->outage($d, '2026-09-26 10:00:00', '2026-09-26 10:10:00');

        $data = $this->page('range=6h');
        $this->assertSame('6h', $data['range']);
        $this->assertSame(72, $data['bucket_count']);
        // 5-minute slices from 06:00: 10:00-10:10 is slices 48 and 49
        $this->assertSame([48, 49], array_column(self::map($data, $map)['own']['cells'], 0));
    }
}
