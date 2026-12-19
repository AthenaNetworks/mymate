<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\MaintenanceWindow;
use App\Models\Map;
use App\Models\Outage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** GET /api/maps/{map}/availability: the availability report for a map's devices. */
class MapAvailabilityApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-09-26 12:00:00', 'UTC'));
    }

    private function device(Map $map, array $attrs = [], string $added = '2026-09-01 00:00:00'): Device
    {
        $d = Device::factory()->create($attrs);
        // Added unmonitored: paused since it was added.
        $d->forceFill(['created_at' => Carbon::parse($added, 'UTC'), 'paused_at' => $d->monitored ? null : Carbon::parse($added, 'UTC')])->saveQuietly();
        DeviceMapPosition::create(['device_id' => $d->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);

        return $d;
    }

    private function outage(Device $d, string $start, ?string $end): Outage
    {
        $s = Carbon::parse($start, 'UTC');
        $e = $end !== null ? Carbon::parse($end, 'UTC') : null;

        return Outage::factory()->create([
            'device_id' => $d->id, 'started_at' => $s, 'ended_at' => $e,
            'duration_s' => $e !== null ? (int) $s->diffInSeconds($e) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private function report(Map $map, string $query = 'range=24h'): array
    {
        return $this->getJson("/api/maps/{$map->id}/availability?{$query}")->assertOk()->json('data');
    }

    private static function row(array $data, Device $d): array
    {
        return collect($data['devices'])->firstWhere('id', $d->id);
    }

    public function test_uptime_counts_overlaps_once_runs_open_outages_to_now_and_measures_from_when_added(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        $a = $this->device($map);
        $b = $this->device($map, [], '2026-09-26 00:00:00');
        $this->outage($a, '2026-09-26 10:00:00', '2026-09-26 11:00:00');
        $this->outage($a, '2026-09-26 10:30:00', '2026-09-26 11:30:00'); // overlaps the first
        $this->outage($a, '2026-09-26 11:50:00', null); // still down
        $this->outage($a, '2026-09-20 10:00:00', '2026-09-20 11:00:00'); // before the range

        $data = $this->report($map);
        $this->assertSame('24h', $data['range']);
        $this->assertSame(144, $data['bucket_count']);

        $ra = self::row($data, $a);
        $this->assertSame(6000, $ra['down_s']); // 10:00-11:30 once, plus 11:50-12:00
        $this->assertEqualsWithDelta(93.06, $ra['uptime_pct'], 0.001);
        $this->assertSame(3, $ra['outage_count']);
        $this->assertTrue($ra['down_now']);
        // 10-minute buckets from 12:00 yesterday: 10:00 today is bucket 132, all down
        $this->assertEquals([132, 1, 0, 0], collect($ra['buckets'])->firstWhere(0, 132));
        $this->assertSame([132, 133, 134, 135, 136, 137, 138, 139, 140, 143], array_column($ra['buckets'], 0));

        $rb = self::row($data, $b);
        $this->assertSame('2026-09-26T00:00:00Z', $rb['measured_from']);
        $this->assertEquals(100, $rb['uptime_pct']);
        $this->assertSame([], $rb['buckets']);

        $this->assertSame(2, $data['summary']['devices']);
        $this->assertSame(1, $data['summary']['with_downtime']);
        $this->assertSame(1, $data['summary']['down_now']);
    }

    public function test_parent_down_is_worked_out_from_the_parent_chain(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        $other = Map::factory()->create();
        $grand = $this->device($other);
        $parent = $this->device($other, ['parent_device_id' => $grand->id]); // not on this map
        $child = $this->device($map, ['parent_device_id' => $parent->id]);
        $solo = $this->device($map);

        $this->outage($grand, '2026-09-26 08:00:00', '2026-09-26 09:00:00'); // two levels up still counts
        $this->outage($child, '2026-09-26 07:59:50', '2026-09-26 09:00:00'); // noticed 10s early
        $this->outage($child, '2026-09-26 05:00:00', '2026-09-26 05:10:00'); // its own
        $this->outage($solo, '2026-09-26 10:00:00', '2026-09-26 10:20:00');

        $data = $this->report($map);
        $rc = self::row($data, $child);
        $this->assertSame(2, $rc['outage_count']);
        $this->assertSame(1, $rc['parent_count']);
        $this->assertSame(600 + 3610, $rc['down_s']); // parent down still counts as downtime
        $this->assertSame([false, true], array_column($rc['outages'], 'parent'));
        // bucket 119 (07:50-08:00) holds the 10 seconds before the parent went down: own, not parent
        $this->assertEquals([119, 0.017, 0, 0], collect($rc['buckets'])->firstWhere(0, 119));
        $this->assertEquals([120, 0, 1, 0], collect($rc['buckets'])->firstWhere(0, 120));

        $this->assertSame(1, $data['summary']['parent_outages']);
        $this->assertSame(3, $data['summary']['outages']);
        // average of the two devices, and the share of time when both were up
        $this->assertEqualsWithDelta(round(((86400 - 4210) / 86400 * 100 + (86400 - 1200) / 86400 * 100) / 2, 2), $data['summary']['avg_uptime_pct'], 0.011);
        $this->assertEqualsWithDelta(round((86400 - 4210 - 1200) / 86400 * 100, 2), $data['summary']['all_up_pct'], 0.001);
        // the parents aren't on this map, so they aren't in the report
        $this->assertSame([$child->id, $solo->id], collect($data['devices'])->pluck('id')->sort()->values()->all());
    }

    public function test_maintenance_is_left_out_of_the_time_measured(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        $d = $this->device($map);
        $other = $this->device($map);
        MaintenanceWindow::create(['name' => 'Patch', 'starts_at' => Carbon::parse('2026-09-26 10:00:00', 'UTC'), 'ends_at' => Carbon::parse('2026-09-26 11:00:00', 'UTC'), 'scope' => ['type' => 'devices', 'device_ids' => [$d->id]], 'enabled' => true]);
        MaintenanceWindow::create(['name' => 'Off', 'starts_at' => Carbon::parse('2026-09-26 00:00:00', 'UTC'), 'ends_at' => Carbon::parse('2026-09-26 06:00:00', 'UTC'), 'scope' => null, 'enabled' => false]);
        $this->outage($d, '2026-09-26 10:30:00', '2026-09-26 11:30:00');

        $data = $this->report($map);
        $row = self::row($data, $d);
        $this->assertSame(1800, $row['down_s']); // only the half hour after the window
        $this->assertEqualsWithDelta(round((82800 - 1800) / 82800 * 100, 2), $row['uptime_pct'], 0.001);
        $this->assertEquals([132, 0, 0, 1], collect($row['buckets'])->firstWhere(0, 132)); // in maintenance
        $this->assertEquals([138, 1, 0, 0], collect($row['buckets'])->firstWhere(0, 138)); // down after it
        // the disabled window and the window's scope leave the other device alone
        $this->assertSame([], self::row($data, $other)['buckets']);
    }

    public function test_unmonitored_devices_have_no_uptime_and_stay_out_of_the_map_figures(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        $on = $this->device($map);
        $off = $this->device($map, ['monitored' => false]);
        $this->outage($off, '2026-09-26 10:00:00', '2026-09-26 11:00:00');

        $data = $this->report($map);
        $row = self::row($data, $off);
        $this->assertFalse($row['monitored']);
        $this->assertNull($row['uptime_pct']);
        $this->assertSame([], $row['buckets']);
        $this->assertSame(0, $row['outage_count']);
        $this->assertSame(1, $data['summary']['monitored']);
        $this->assertEquals(100, $data['summary']['avg_uptime_pct']);
        $this->assertEquals(100, $data['summary']['all_up_pct']);
        $this->assertNotNull(self::row($data, $on));
    }

    public function test_sub_maps_are_left_out_unless_asked_for(): void
    {
        $this->actingAsUser();
        $root = Map::factory()->create(['name' => 'Root']);
        $child = Map::factory()->create(['name' => 'Child', 'parent_map_id' => $root->id]);
        $grandchild = Map::factory()->create(['name' => 'Grandchild', 'parent_map_id' => $child->id]);
        $top = $this->device($root);
        $deep = $this->device($grandchild);

        $only = $this->report($root);
        $this->assertFalse($only['submaps']);
        $this->assertSame([$top->id], array_column($only['devices'], 'id'));

        $all = $this->report($root, 'range=24h&submaps=1');
        $this->assertSame([$root->id, $child->id, $grandchild->id], array_column($all['maps'], 'id'));
        $row = self::row($all, $deep);
        $this->assertSame($grandchild->id, $row['map_id']);
        $this->assertSame($child->id, $row['branch_map_id']); // grouped under the map directly below the root
        $this->assertSame($root->id, self::row($all, $top)['branch_map_id']);
    }

    public function test_the_stretch_before_outage_retention_is_not_measured(): void
    {
        $this->actingAsUser();
        config(['mymate.outages.retention_days' => 3]);
        $map = Map::factory()->create();
        $d = $this->device($map);

        $data = $this->report($map, 'range=7d');
        $this->assertSame('2026-09-23T12:00:00Z', $data['kept_from']);
        $this->assertSame('2026-09-23T12:00:00Z', self::row($data, $d)['measured_from']);
        $this->assertSame(3, $data['retention_days']);

        // a range inside the retention period has nothing cut off
        $this->assertNull($this->report($map)['kept_from']);
    }

    public function test_restricted_operators_need_the_outages_grant_and_the_map(): void
    {
        $granted = Map::factory()->create();
        $hidden = Map::factory()->create();
        $this->device($granted);
        $user = User::factory()->create(['is_admin' => false, 'restricted' => true]);
        $user->maps()->attach($granted->id);
        $this->actingAs($user);

        $this->getJson("/api/maps/{$granted->id}/availability")->assertForbidden();

        $user->forceFill(['permissions' => ['outages']])->save();
        $this->actingAs($user->fresh());
        $this->getJson("/api/maps/{$hidden->id}/availability")->assertNotFound();
        $this->assertCount(1, $this->getJson("/api/maps/{$granted->id}/availability")->assertOk()->json('data.devices'));
    }

    public function test_reboots_carry_a_hint_and_the_last_boot_is_worked_out_from_uptime(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        // the current boot (10:00) is the recorded one, so no estimate is added for it
        $r = $this->device($map, ['uptime_seconds' => 3600, 'uptime_at' => Carbon::parse('2026-09-26 11:00:00', 'UTC')]);
        $e = $this->device($map, ['uptime_seconds' => 7200, 'uptime_at' => Carbon::parse('2026-09-26 11:30:00', 'UTC'), 'os_version' => '7.16']);
        $pinged = $this->device($map, ['uptime_seconds' => null, 'uptime_at' => null]);
        $off = $this->device($map, ['monitored' => false]);
        $this->outage($r, '2026-09-26 08:00:00', '2026-09-26 09:00:00');
        MaintenanceWindow::create(['name' => 'Patch', 'starts_at' => Carbon::parse('2026-09-26 03:00:00', 'UTC'), 'ends_at' => Carbon::parse('2026-09-26 04:00:00', 'UTC'), 'scope' => ['type' => 'devices', 'device_ids' => [$r->id]], 'enabled' => true]);
        foreach ([[$r, '2026-09-26 03:30:00', 900], [$r, '2026-09-26 08:55:00', 86000], [$r, '2026-09-26 10:00:00', 3000], [$r, '2026-09-20 10:00:00', 5], [$off, '2026-09-26 05:00:00', 10]] as [$d, $at, $prev]) {
            DB::table('device_reboots')->insert(['device_id' => $d->id, 'booted_at' => $at, 'previous_uptime_s' => $prev, 'created_at' => now()]);
        }

        $data = $this->report($map);
        $rr = self::row($data, $r);
        $this->assertSame(3, $rr['reboot_count']);
        $this->assertSame(['maintenance', 'outage', 'silent'], array_column($rr['reboots'], 'hint'));
        $this->assertSame(['2026-09-26T03:30:00Z', '2026-09-26T08:55:00Z', '2026-09-26T10:00:00Z'], array_column($rr['reboots'], 'at'));
        $this->assertSame(86000, $rr['reboots'][1]['previous_uptime_s']);
        $this->assertSame([false, false, false], array_column($rr['reboots'], 'estimated'));

        $re = self::row($data, $e);
        $this->assertSame(1, $re['reboot_count']);
        $this->assertSame(['at' => '2026-09-26T09:30:00Z', 'previous_uptime_s' => null, 'estimated' => true, 'os_version' => '7.16', 'hint' => 'silent'], $re['reboots'][0]);

        $this->assertSame([], self::row($data, $pinged)['reboots']);
        $this->assertSame([], self::row($data, $off)['reboots']);
        $this->assertSame(4, $data['summary']['reboots']);
    }

    public function test_an_unknown_range_is_refused(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        $this->getJson("/api/maps/{$map->id}/availability?range=1y")->assertStatus(422);
        $this->assertSame('7d', $this->report($map, '')['range']);
    }

    public function test_six_hours_has_five_minute_buckets(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();
        $d = $this->device($map);
        $this->outage($d, '2026-09-26 10:00:00', '2026-09-26 10:30:00');
        $this->outage($d, '2026-09-26 05:00:00', '2026-09-26 05:30:00'); // before the 6h

        $data = $this->report($map, 'range=6h');
        $this->assertSame('6h', $data['range']);
        $this->assertSame('2026-09-26T06:00:00Z', $data['from']);
        $this->assertSame(72, $data['bucket_count']);

        $row = self::row($data, $d);
        $this->assertSame(1800, $row['down_s']);
        $this->assertSame(1, $row['outage_count']);
        // 5-minute buckets from 06:00: 10:00-10:30 is buckets 48 to 53
        $this->assertSame([48, 49, 50, 51, 52, 53], array_column($row['buckets'], 0));
    }
}
