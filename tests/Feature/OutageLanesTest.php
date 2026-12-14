<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\MaintenanceWindow;
use App\Models\Map;
use App\Models\Outage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Outages page's Lanes view: per map branch or device type, how many devices were down in
 * each quarter-bar slice of the range, and the list narrowed to outages down during a stretch.
 */
class OutageLanesTest extends TestCase
{
    use RefreshDatabase;

    private const TZ = 'America/Chicago'; // UTC-6 in November

    protected function setUp(): void
    {
        parent::setUp();
        // 12:30 in Chicago. The 24h range is 2026-11-16 19:00Z to 2026-11-17 19:00Z: 24 hourly
        // bars, so 96 slices of 15 minutes, slice i starting at 19:00Z + 15i minutes.
        $this->travelTo(CarbonImmutable::parse('2026-11-17 18:30:00', 'UTC'));
    }

    private function place(Device $device, Map $map): void
    {
        DeviceMapPosition::create(['device_id' => $device->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
    }

    private function down(Device $device, string $startedUtc, ?int $durationS = 600): Outage
    {
        $start = CarbonImmutable::parse($startedUtc, 'UTC');

        return Outage::factory()->for($device)->create([
            'started_at' => $start,
            'ended_at' => $durationS !== null ? $start->addSeconds($durationS) : null,
            'duration_s' => $durationS,
        ]);
    }

    private function lanes(string $query): array
    {
        return $this->getJson('/api/outages/lanes?tz='.urlencode(self::TZ).'&'.$query)->assertOk()->json('data');
    }

    /** @return array<string, array<string, mixed>> lanes by key */
    private function byKey(array $data): array
    {
        return collect($data['lanes'])->keyBy('key')->all();
    }

    public function test_it_counts_devices_down_in_each_slice_with_open_outages_running_to_now(): void
    {
        $this->actingAsUser();
        $a = Device::factory()->create(['name' => 'rtr-b', 'device_type' => DeviceType::Router]);
        $b = Device::factory()->create(['name' => 'rtr-a', 'device_type' => DeviceType::Router]);
        $c = Device::factory()->create(['name' => 'sw-1', 'device_type' => DeviceType::Switch]);
        $quiet = Device::factory()->create(['device_type' => DeviceType::Router]);
        $gone = Device::factory()->create(['device_type' => DeviceType::Switch]);

        $this->down($a, '2026-11-17 10:00:00', 1800);   // slices 60-61
        $this->down($a, '2026-11-17 10:15:00', 1800);   // 61-62, overlapping: A counts once in 61
        $this->down($b, '2026-11-17 10:00:00', 900);    // 60
        $this->down($b, '2026-11-17 18:00:00', null);   // still down: 92-93, up to now (18:30)
        $this->down($c, '2026-11-16 18:00:00', 4800);   // started before the range, ends 19:20Z: 0-1
        $this->down($gone, '2026-11-16 12:00:00', 600); // over before the range

        $data = $this->lanes('range=24h&group_by=type');

        $this->assertCount(97, $data['edges']);
        $this->assertSame('2026-11-16T19:00:00Z', $data['edges'][0]);
        $this->assertSame('2026-11-16T19:15:00Z', $data['edges'][1]);
        $this->assertSame('2026-11-17T19:00:00Z', $data['edges'][96]);
        $this->assertSame('2026-11-17T18:30:00Z', $data['now']);

        $this->assertSame(['type:router', 'type:switch'], array_column($data['lanes'], 'key'));
        $lanes = $this->byKey($data);

        $router = $lanes['type:router'];
        $this->assertSame(2, $router['devices']);
        $this->assertSame(3, $router['size']); // the quiet router counts towards the group's size
        $this->assertSame(2, $router['peak']);
        $this->assertSame([
            [60, 2, [$b->id, $a->id], 0], // sorted by name: rtr-a, rtr-b; none parent down
            [61, 1, [$a->id], 0],
            [62, 1, [$a->id], 0],
            [92, 1, [$b->id], 0],
            [93, 1, [$b->id], 0],
        ], $router['cells']);

        $this->assertSame([[0, 1, [$c->id], 0], [1, 1, [$c->id], 0]], $lanes['type:switch']['cells']);
        $this->assertSame(2, $lanes['type:switch']['size']);

        $this->assertSame(['rtr-a', 'rtr-b', 'sw-1'], collect($data['names'])->sort()->values()->all());
        $this->assertArrayNotHasKey((string) $quiet->id, $data['names']);
    }

    public function test_a_tooltip_names_only_a_few_devices_and_prefers_the_alias(): void
    {
        $this->actingAsUser();
        $aliased = Device::factory()->create(['name' => 'zz-host', 'alias' => 'Aa lobby', 'device_type' => DeviceType::Ap]);
        $this->down($aliased, '2026-11-17 10:00:00');
        foreach (range(1, 5) as $i) {
            $this->down(Device::factory()->create(['name' => "ap-{$i}", 'device_type' => DeviceType::Ap]), '2026-11-17 10:00:00');
        }

        $data = $this->lanes('range=24h&group_by=type');
        [$slice, $count, $ids, $parents] = $data['lanes'][0]['cells'][0];
        $this->assertSame(0, $parents);

        $this->assertSame([60, 6], [$slice, $count]);
        $this->assertCount(4, $ids);
        $this->assertSame($aliased->id, $ids[0]);
        $this->assertSame('Aa lobby', $data['names'][$aliased->id]);
    }

    public function test_by_map_with_the_page_filters_and_sizes_within_them(): void
    {
        $this->actingAsUser();
        $site = Map::factory()->create(['name' => 'Site']);
        $north = Map::factory()->create(['name' => 'North', 'parent_map_id' => $site->id]);
        $office = Map::factory()->create(['name' => 'Office']);
        $r1 = Device::factory()->create(['device_type' => DeviceType::Router]);
        $r2 = Device::factory()->create(['device_type' => DeviceType::Router]);
        $ap = Device::factory()->create(['device_type' => DeviceType::Ap]);
        $far = Device::factory()->create(['device_type' => DeviceType::Router]);
        $this->place($r1, $north);
        $this->place($r2, $north);
        $this->place($ap, $north);
        $this->place($far, $office);
        $this->down($r1, '2026-11-17 10:00:00');
        $this->down($ap, '2026-11-17 10:00:00');
        $this->down($far, '2026-11-17 10:00:00');

        $all = $this->byKey($this->lanes('range=24h&group_by=map'));
        $this->assertEqualsCanonicalizing(["map:{$office->id}", "map:{$site->id}"], array_keys($all));
        $this->assertSame(2, $all["map:{$site->id}"]['devices']);
        $this->assertSame(3, $all["map:{$site->id}"]['size']);

        // Site chosen, routers only: one lane (North), one router down of the two there.
        $data = $this->lanes("range=24h&group_by=map&map_id={$site->id}&device_types[]=router");
        $this->assertSame(["map:{$north->id}"], array_column($data['lanes'], 'key'));
        $this->assertSame(1, $data['lanes'][0]['devices']);
        $this->assertSame(2, $data['lanes'][0]['size']);
    }

    public function test_by_kind_downtime_splits_into_down_parent_down_and_maintenance(): void
    {
        $this->actingAsUser();
        $router = Device::factory()->create(['name' => 'rtr', 'device_type' => DeviceType::Router]);
        $switch = Device::factory()->create(['name' => 'sw', 'device_type' => DeviceType::Router, 'parent_device_id' => $router->id]);
        $ap = Device::factory()->create(['name' => 'ap', 'device_type' => DeviceType::Ap, 'parent_device_id' => $switch->id]);
        $patched = Device::factory()->create(['name' => 'patched', 'device_type' => DeviceType::Router]);
        Device::factory()->create(['device_type' => DeviceType::Router]); // never down: counts in the size only

        $this->down($router, '2026-11-17 10:00:00', 1800);   // 60-61, no parent: down
        $this->down($switch, '2026-11-17 10:00:00', 2700);   // 60-61 parent down (router), 62 down
        $this->down($ap, '2026-11-17 10:00:00', 900);        // 60, parent down (switch)
        $this->down($patched, '2026-11-17 08:15:00', 900);   // 53, inside its maintenance window
        MaintenanceWindow::create(['name' => 'Patch', 'starts_at' => CarbonImmutable::parse('2026-11-17 08:00:00', 'UTC'), 'ends_at' => CarbonImmutable::parse('2026-11-17 09:00:00', 'UTC'), 'scope' => ['type' => 'devices', 'device_ids' => [$patched->id]], 'enabled' => true]);

        $data = $this->lanes('range=24h&group_by=kind');
        $this->assertSame(['kind:down', 'kind:parent', 'kind:maintenance'], array_column($data['lanes'], 'key'));
        $this->assertSame(['Down', 'Parent down', 'Maintenance'], array_column($data['lanes'], 'label'));
        $this->assertSame(['down', 'parent', 'maintenance'], array_column($data['lanes'], 'kind'));
        $lanes = $this->byKey($data);

        $this->assertSame([[60, 1, [$router->id], 0], [61, 1, [$router->id], 0], [62, 1, [$switch->id], 0]], $lanes['kind:down']['cells']);
        $this->assertSame(2, $lanes['kind:down']['devices']);
        $this->assertSame([[60, 2, [$ap->id, $switch->id], 0], [61, 1, [$switch->id], 0]], $lanes['kind:parent']['cells']);
        $this->assertSame([[53, 1, [$patched->id], 0]], $lanes['kind:maintenance']['cells']);
        $this->assertSame(5, $lanes['kind:down']['size']);

        // Grouped by type, each slice says how many of its devices were parent down (the tooltip).
        $byType = $this->byKey($this->lanes('range=24h&group_by=type'));
        $this->assertSame([60, 2, [$router->id, $switch->id], 1], $byType['type:router']['cells'][1]); // [53 patched, 60, ...]
        $this->assertSame([60, 1, [$ap->id], 1], $byType['type:ap']['cells'][0]);
        $this->assertNull($byType['type:router']['kind']);

        // A parent's outage still counts when the page's filters leave the parent out.
        $onlyAps = $this->lanes('range=24h&group_by=kind&device_types[]=ap');
        $this->assertSame(['kind:parent'], array_column($onlyAps['lanes'], 'key'));
        $this->assertSame(1, $onlyAps['lanes'][0]['size']);
    }

    public function test_an_opened_lane_lists_its_devices_with_the_most_downtime_split_by_kind(): void
    {
        $this->actingAsUser();
        $switch = Device::factory()->create(['name' => 'sw', 'device_type' => DeviceType::Switch]);
        $this->down($switch, '2026-11-17 10:00:00', 1800);
        $aps = [];
        foreach (range(1, 10) as $i) {
            // ap-1 down 10 minutes ... ap-10 down 100; ap-10 hangs off the switch
            $aps[$i] = Device::factory()->create(['name' => "ap-{$i}", 'device_type' => DeviceType::Ap, 'parent_device_id' => $i === 10 ? $switch->id : null]);
            $this->down($aps[$i], '2026-11-17 10:00:00', 600 * $i);
        }

        $data = $this->getJson('/api/outages/lanes/devices?tz='.urlencode(self::TZ).'&range=24h&group_by=type&lane=type:ap')->assertOk()->json('data');

        $this->assertSame('type:ap', $data['lane']);
        $this->assertSame(10, $data['total']);
        $this->assertSame(['ap-10', 'ap-9', 'ap-8', 'ap-7', 'ap-6', 'ap-5', 'ap-4', 'ap-3'], array_column($data['devices'], 'name'));
        $this->assertSame(6000, $data['devices'][0]['down_s']);
        $this->assertSame('ap', $data['devices'][0]['device_type']);
        // ap-10 was parent down while the switch was, then down on its own
        $this->assertSame([
            ['2026-11-17T10:00:00Z', '2026-11-17T10:30:00Z', 'parent'],
            ['2026-11-17T10:30:00Z', '2026-11-17T11:40:00Z', 'down'],
        ], $data['devices'][0]['segments']);

        // A Kind lane: its devices, ranked by time in that kind.
        $parent = $this->getJson('/api/outages/lanes/devices?tz='.urlencode(self::TZ).'&range=24h&group_by=kind&lane=kind:parent')->assertOk()->json('data');
        $this->assertSame(1, $parent['total']);
        $this->assertSame([['ap-10', 1800]], array_map(fn ($d) => [$d['name'], $d['down_s']], $parent['devices']));

        // A lane that isn't there is simply empty.
        $none = $this->getJson('/api/outages/lanes/devices?range=24h&group_by=type&lane=type:router')->assertOk()->json('data');
        $this->assertSame([0, []], [$none['total'], $none['devices']]);
        $this->getJson('/api/outages/lanes/devices?range=24h&group_by=type')->assertUnprocessable();
    }

    public function test_the_list_can_show_outages_down_during_a_stretch(): void
    {
        $this->actingAsUser();
        $d = Device::factory()->create();
        $before = $this->down($d, '2026-11-17 09:00:00', 4500); // 09:00-10:15, still down at 10:00
        $inside = $this->down($d, '2026-11-17 10:20:00');
        $open = $this->down($d, '2026-11-17 08:00:00', null);
        $this->down($d, '2026-11-17 09:00:00', 600);               // over by 09:10
        $this->down($d, '2026-11-17 11:00:00');                    // starts at the stretch's end

        $q = 'from='.urlencode('2026-11-17T10:00:00Z').'&to='.urlencode('2026-11-17T11:00:00Z');
        $during = collect($this->getJson("/api/outages?{$q}&overlap=1")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame(collect([$before->id, $inside->id, $open->id])->sort()->values()->all(), $during);

        // Without overlap it's still "started in the window".
        $started = collect($this->getJson("/api/outages?{$q}")->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$inside->id], $started);
    }

    public function test_a_restricted_operator_only_sees_their_devices_and_needs_the_grant(): void
    {
        $mine = Map::factory()->create(['name' => 'Mine']);
        $theirs = Map::factory()->create(['name' => 'Theirs']);
        $visible = Device::factory()->create(['name' => 'visible']);
        $hidden = Device::factory()->create(['name' => 'hidden']);
        $this->place($visible, $mine);
        $this->place($hidden, $theirs);
        $this->down($visible, '2026-11-17 10:00:00');
        $this->down($hidden, '2026-11-17 10:00:00');

        $user = User::factory()->create(['is_admin' => false, 'restricted' => true, 'permissions' => ['outages']]);
        $user->maps()->attach($mine->id);
        $this->actingAs($user);

        $data = $this->lanes('range=24h&group_by=map');
        $this->assertSame(['Mine'], array_column($data['lanes'], 'label'));
        $this->assertSame(1, $data['lanes'][0]['size']);
        $this->assertSame(['visible'], array_values($data['names']));
        $opened = $this->getJson("/api/outages/lanes/devices?range=24h&group_by=map&lane=map:{$mine->id}")->assertOk()->json('data');
        $this->assertSame(['visible'], array_column($opened['devices'], 'name'));

        $user->forceFill(['permissions' => []])->save();
        $this->actingAs($user->fresh());
        $this->getJson('/api/outages/lanes?range=24h')->assertForbidden();
        $this->getJson('/api/outages/lanes/devices?range=24h&lane=other')->assertForbidden();
    }

    public function test_it_needs_a_known_range_and_grouping(): void
    {
        $this->actingAsUser();
        $this->getJson('/api/outages/lanes')->assertUnprocessable();
        $this->getJson('/api/outages/lanes?range=5y')->assertUnprocessable();
        $this->getJson('/api/outages/lanes?range=24h&group_by=state')->assertUnprocessable();
        $this->getJson('/api/outages/histogram?range=24h&group_by=kind')->assertUnprocessable(); // lanes only
        $this->assertSame([], $this->lanes('range=24h')['lanes']);
    }
}
