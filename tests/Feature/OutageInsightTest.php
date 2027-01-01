<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Outages page's tiles (summary), By device and Incidents views, the list's paging, sorting
 * and search, and its CSV export.
 */
class OutageInsightTest extends TestCase
{
    use RefreshDatabase;

    private Map $office;

    private Device $core;

    private Device $dist;

    private Device $ap;

    private Device $cam;

    private Device $ups;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-17 18:30:00', 'UTC'));
    }

    private function device(string $name, DeviceType $type, ?Device $parent = null, array $attrs = []): Device
    {
        $d = Device::factory()->create(['name' => $name, 'device_type' => $type, 'parent_device_id' => $parent?->id, 'monitored' => true, 'created_at' => '2026-01-01 00:00:00'] + $attrs);
        DeviceMapPosition::create(['device_id' => $d->id, 'map_id' => $this->office->id, 'x' => 0, 'y' => 0]);

        return $d;
    }

    private function down(Device $d, string $start, ?string $end = null, ?string $cause = 'unreachable'): Outage
    {
        $s = CarbonImmutable::parse('2026-11-17 '.$start, 'UTC');
        $e = $end !== null ? CarbonImmutable::parse('2026-11-17 '.$end, 'UTC') : null;

        return Outage::factory()->for($d)->create(['started_at' => $s, 'ended_at' => $e, 'duration_s' => $e === null ? null : $e->getTimestamp() - $s->getTimestamp(), 'cause' => $cause]);
    }

    /**
     * core-sw (down 08:12, still down) with dist-sw under it and ap under that, which went down
     * with it; cam (no parent) flapping five times; ups down once on its own.
     */
    private function fleet(): void
    {
        $this->office = Map::factory()->create(['name' => 'Head office']);
        $this->core = $this->device('core-sw', DeviceType::Switch, null, ['mgmt_ip' => '10.0.0.2']);
        $this->dist = $this->device('dist-sw', DeviceType::Switch, $this->core, ['mgmt_ip' => '10.0.0.10']);
        $this->ap = $this->device('ap-floor1', DeviceType::Ap, $this->dist, ['mgmt_ip' => '10.0.0.30', 'alias' => 'Floor 1 AP']);
        $this->cam = $this->device('cam-dock', DeviceType::Unknown, null, ['mgmt_ip' => '10.4.1.33']);
        $this->ups = $this->device('ups-mgmt', DeviceType::Server, null, ['mgmt_ip' => '10.0.0.40']);

        $this->down($this->core, '08:12:00');
        $this->down($this->dist, '08:12:20');       // seen down 20s after its parent
        $this->down($this->ap, '08:11:30');         // seen 30s before core: still the same incident
        foreach (['05', '06', '07', '09', '10'] as $h) {
            $this->down($this->cam, "{$h}:00:00", "{$h}:02:00");
        }
        $this->down($this->ups, '12:00:00', '12:41:00', 'Imported cause');
    }

    public function test_the_summary_counts_what_the_tiles_show(): void
    {
        $this->actingAsUser();
        $this->fleet();
        DB::table('device_reboots')->insert(['device_id' => $this->cam->id, 'booted_at' => '2026-11-17 14:00:00', 'previous_uptime_s' => 1000, 'created_at' => now()]);

        $s = $this->getJson('/api/outages/summary?range=24h&tz=UTC')->assertOk()->json('data');

        $this->assertSame(9, $s['outages']);
        $this->assertSame(5, $s['devices']);
        $this->assertSame(3, $s['down_now']);
        $this->assertSame(2, $s['parent_down']); // dist and ap went down under core
        $this->assertSame('Floor 1 AP', $s['longest_down']['name']); // the name the app shows
        $this->assertSame('2026-11-17T08:11:30Z', $s['longest_down']['started_at']);
        // resolved: five 2-minute cam outages and one 41-minute ups one
        $this->assertSame(120, $s['recover_median_s']);
        $this->assertSame(1290, $s['recover_p90_s']); // between 120 and 2460
        $this->assertSame('cam-dock', $s['most']['name']);
        $this->assertSame(5, $s['most']['outages']);
        $this->assertTrue($s['most']['flapping']);
        $this->assertSame(1, $s['flapping']);
        $this->assertSame(1, $s['reboots']);
        $this->assertSame(1, $s['reboots_silent']);
        // core 10h18m + dist 10h17m40s + ap 10h18m30s + cam 10m + ups 41m
        $this->assertSame(37080 + 37060 + 37110 + 600 + 2460, $s['downtime_s']);

        // A higher flapping bar: nobody flaps.
        $this->assertSame(0, $this->getJson('/api/outages/summary?range=24h&flap=6')->assertOk()->json('data.flapping'));
        // The filters apply: only ongoing.
        $this->assertSame(3, $this->getJson('/api/outages/summary?range=24h&state=open')->assertOk()->json('data.outages'));
        $this->getJson('/api/outages/summary')->assertUnprocessable();
    }

    public function test_by_device_counts_an_outage_that_ran_into_the_range_at_its_full_length(): void
    {
        $this->actingAsUser();
        $this->office = Map::factory()->create(['name' => 'Head office']);
        $nvr = $this->device('nvr', DeviceType::Server);
        $old = $this->device('old-printer', DeviceType::Unknown);
        // Began two days back and ran into the range; the downtime beside it is measured over the
        // range, and Outages / Longest / Last down now count it too (they used to leave it out).
        Outage::factory()->for($nvr)->create(['started_at' => '2026-11-15 00:00:00', 'ended_at' => '2026-11-17 01:00:00', 'duration_s' => 176400, 'cause' => 'unreachable']);
        $this->down($nvr, '12:00:00', '12:00:59');
        // Over before the range began: not in By device at all.
        Outage::factory()->for($old)->create(['started_at' => '2026-11-14 00:00:00', 'ended_at' => '2026-11-14 01:00:00', 'duration_s' => 3600, 'cause' => 'unreachable']);

        $data = $this->getJson('/api/outages/devices?range=24h&tz=UTC')->assertOk()->json('data');
        $this->assertSame(1, $data['total']);
        $row = $data['devices'][0];
        $this->assertSame('nvr', $row['name']);
        $this->assertSame(2, $row['view_outages']);
        $this->assertSame(176400, $row['longest_s']);
        $this->assertSame('2026-11-17T12:00:00Z', $row['last_started_at']);
        $this->assertGreaterThan(59, $row['down_s']);
    }

    public function test_by_device_lists_each_device_with_its_figures_and_strip(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $data = $this->getJson('/api/outages/devices?range=24h&tz=UTC')->assertOk()->json('data');
        $this->assertSame(5, $data['total']);
        $this->assertSame(144, $data['bucket_count']);
        $rows = collect($data['devices']);
        $this->assertSame('cam-dock', $rows[0]['name']); // most outages first
        $cam = $rows->firstWhere('name', 'cam-dock');
        $this->assertSame(5, $cam['view_outages']);
        $this->assertTrue($cam['flapping']);
        $this->assertSame(120, $cam['longest_s']);
        $this->assertSame('2026-11-17T10:00:00Z', $cam['last_started_at']);
        $this->assertSame(600, $cam['down_s']);
        $this->assertNotEmpty($cam['buckets']);
        $this->assertSame([['id' => $this->office->id, 'name' => 'Head office']], $cam['maps']);

        $dist = $rows->firstWhere('name', 'dist-sw');
        $this->assertSame(['id' => $this->core->id, 'name' => 'core-sw'], $dist['parent']);
        $this->assertTrue($dist['down_now']);
        $this->assertNull($rows->firstWhere('name', 'core-sw')['parent']);

        // Sorts, and pages.
        $names = fn (string $q) => collect($this->getJson('/api/outages/devices?range=24h&'.$q)->assertOk()->json('data.devices'))->pluck('name')->all();
        // by the name the app shows: ap-floor1 is "Floor 1 AP"
        $this->assertSame(['cam-dock', 'core-sw', 'dist-sw', 'ap-floor1', 'ups-mgmt'], $names('sort=name'));
        $this->assertSame(['ap-floor1', 'core-sw', 'dist-sw', 'ups-mgmt', 'cam-dock'], $names('sort=longest'));
        $this->assertSame(['ap-floor1', 'core-sw', 'dist-sw', 'ups-mgmt', 'cam-dock'], $names('sort=downtime'));
        $this->assertSame(['ap-floor1', 'core-sw'], $names('sort=uptime&per_page=2'));
        $this->assertSame(['ap-floor1'], $names('sort=name&per_page=1&offset=3'));

        // One device, for the device panel.
        $one = $this->getJson("/api/outages/devices?range=24h&device_id={$this->ups->id}")->assertOk()->json('data');
        $this->assertSame(1, $one['total']);
        $this->assertSame('ups-mgmt', $one['devices'][0]['name']);
        $this->assertSame('Imported cause', $one['devices'][0]['outages'][0]['cause']);
    }

    public function test_incidents_group_a_cascade_and_fold_a_flapping_device(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $data = $this->getJson('/api/outages/incidents?range=24h&tz=UTC')->assertOk()->json('data');
        $this->assertSame(3, $data['total']);
        $this->assertSame(9, $data['outages']);
        [$first, $second, $third] = $data['incidents'];

        // The ongoing cascade first, headed by core even though ap was seen 30s before it.
        $this->assertSame('cascade', $first['kind']);
        $this->assertSame('core-sw', $first['device']['name']);
        $this->assertTrue($first['ongoing']);
        $this->assertSame(3, $first['devices']);
        $this->assertSame(3, $first['outages']);
        $this->assertSame('2026-11-17T08:11:30Z', $first['started_at']);
        $this->assertSame(['ap-floor1', 'dist-sw'], array_column($first['members'], 'name'));

        // Then newest first: ups on its own, the cam's five folded.
        $this->assertSame(['single', 'ups-mgmt'], [$second['kind'], $second['device']['name']]);
        $this->assertSame(['flapping', 'cam-dock', 5], [$third['kind'], $third['device']['name'], $third['outages']]);
        $this->assertSame('2026-11-17T05:00:00Z', $third['started_at']);
        $this->assertSame('2026-11-17T10:02:00Z', $third['ended_at']);
        $this->assertCount(5, $third['members']);

        // Under the flapping bar the cam's outages stay apart.
        $this->assertSame(7, $this->getJson('/api/outages/incidents?range=24h&flap=6')->assertOk()->json('data.total'));
        // A child that went down well before its parent is its own incident.
        Outage::query()->where('device_id', $this->ap->id)->update(['started_at' => '2026-11-17 08:05:00']);
        $this->assertSame(4, $this->getJson('/api/outages/incidents?range=24h')->assertOk()->json('data.total'));
        // Paged.
        $this->assertCount(1, $this->getJson('/api/outages/incidents?range=24h&per_page=1&offset=1')->assertOk()->json('data.incidents'));
    }

    public function test_the_list_pages_sorts_and_searches(): void
    {
        $this->actingAsUser();
        $this->fleet();

        $page = $this->getJson('/api/outages?range=24h&per_page=4&sort=started&dir=desc')->assertOk();
        $this->assertSame(9, $page->json('meta.total'));
        $this->assertCount(4, $page->json('data'));
        $this->assertSame('2026-11-17T12:00:00.000000Z', $page->json('data.0.started_at'));
        $this->assertCount(1, $this->getJson('/api/outages?range=24h&per_page=4&offset=8')->assertOk()->json('data'));

        $names = fn (string $q) => collect($this->getJson('/api/outages?range=24h&per_page=50&'.$q)->assertOk()->json('data'))->pluck('device_name')->unique()->values()->all();
        $this->assertSame(['ups-mgmt', 'cam-dock'], $names('sort=duration&dir=desc&state=closed'));
        $this->assertSame(['core-sw', 'dist-sw', 'ap-floor1', 'ups-mgmt', 'cam-dock'], $names('sort=ip&dir=asc'));
        $this->assertSame(['cam-dock', 'core-sw', 'dist-sw', 'ap-floor1', 'ups-mgmt'], $names('sort=device&dir=asc'));
        $this->assertEqualsCanonicalizing(['core-sw', 'dist-sw', 'ap-floor1'], array_slice($names('sort=ended&dir=desc'), 0, 3)); // ongoing first

        // Search: name, alias, IP, cause.
        $this->assertSame(['cam-dock'], $names('q=CAM'));
        $this->assertSame(['ap-floor1'], $names('q=floor 1'));
        $this->assertSame(['ups-mgmt'], $names('q=10.0.0.40'));
        $this->assertSame(['ups-mgmt'], $names('q=imported'));
        $this->assertSame([], $names('q=%25'));

        // Without per_page the list is as before: no meta, ongoing kept.
        $this->assertNull($this->getJson('/api/outages?range=24h')->assertOk()->json('meta.total'));
        $this->getJson('/api/outages?per_page=1&sort=nonsense')->assertUnprocessable();
    }

    public function test_the_csv_export_has_every_matching_outage_on_the_viewers_clock(): void
    {
        $this->actingAsUser();
        $this->fleet();
        $this->down($this->ups, '13:00:00', '13:01:00', '=HYPERLINK("x")');

        $res = $this->get('/api/outages/export?range=24h&tz=Australia/Brisbane&sort=started&dir=asc&q=ups')->assertOk();
        $this->assertStringContainsString('text/csv', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment; filename=outages-', $res->headers->get('Content-Disposition'));
        $lines = array_values(array_filter(explode("\n", $res->streamedContent())));
        $this->assertSame('Device,"IP address",Type,"Started (Australia/Brisbane)","Ended (Australia/Brisbane)","Duration (s)",State,Cause,Maps', $lines[0]);
        $this->assertCount(3, $lines);
        $this->assertSame('ups-mgmt,10.0.0.40,server,"2026-11-17 22:00:00","2026-11-17 22:41:00",2460,Resolved,"Imported cause","Head office"', $lines[1]);
        $this->assertStringContainsString('"\'=HYPERLINK(""x"")"', $lines[2]); // not a formula
    }

    public function test_a_restricted_operator_only_counts_what_they_can_see(): void
    {
        $this->fleet();
        $other = Map::factory()->create(['name' => 'Theirs']);
        $hidden = Device::factory()->create(['name' => 'hidden-sw', 'parent_device_id' => null]);
        DeviceMapPosition::create(['device_id' => $hidden->id, 'map_id' => $other->id, 'x' => 0, 'y' => 0]);
        $this->down($hidden, '11:00:00');

        $user = User::factory()->create(['is_admin' => false, 'restricted' => true, 'permissions' => ['outages']]);
        $user->maps()->attach($this->office->id);
        $this->actingAs($user);

        $this->assertSame(9, $this->getJson('/api/outages/summary?range=24h')->assertOk()->json('data.outages'));
        $this->assertSame(5, $this->getJson('/api/outages/devices?range=24h')->assertOk()->json('data.total'));
        $this->assertSame(0, $this->getJson("/api/outages/devices?range=24h&device_id={$hidden->id}")->assertOk()->json('data.total'));
        $this->assertSame(3, $this->getJson('/api/outages/incidents?range=24h')->assertOk()->json('data.total'));
        $this->assertStringNotContainsString('hidden-sw', $this->get('/api/outages/export?range=24h')->assertOk()->streamedContent());

        // Without the Outages grant, none of it.
        $this->actingAs(User::factory()->create(['is_admin' => false, 'restricted' => true, 'permissions' => []]));
        $this->getJson('/api/outages/summary?range=24h')->assertForbidden();
        $this->getJson('/api/outages/incidents?range=24h')->assertForbidden();
        $this->get('/api/outages/export?range=24h')->assertForbidden();
    }
}
