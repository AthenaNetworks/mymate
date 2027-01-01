<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Http\Controllers\Api\TopologyController;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use App\Models\Site;
use App\Models\SiteKind;
use App\Models\User;
use App\Support\DeviceHierarchy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Looking at one site, map or device (`view`, `only`) on the Availability and Outages pages, the
 * Sites list, and the picker's endpoints.
 */
class ViewPlaceTest extends TestCase
{
    use RefreshDatabase;

    private Site $yard;

    private Site $depot;

    private Map $campus;

    private Map $wing;

    /** @var array<string, Device> */
    private array $d = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-09-26 12:00:00', 'UTC'));
    }

    private function device(string $name, ?Site $site, array $maps = [], ?Device $parent = null, array $attrs = []): Device
    {
        $d = Device::factory()->create($attrs + ['name' => $name, 'alias' => null, 'site_id' => $site?->id, 'parent_device_id' => $parent?->id, 'status' => 'up', 'monitored' => true]);
        $d->forceFill(['created_at' => Carbon::parse('2026-09-01 00:00:00', 'UTC')])->saveQuietly();
        foreach ($maps as $map) {
            DeviceMapPosition::create(['device_id' => $d->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        }

        return $this->d[$name] = $d;
    }

    private function outage(string $name, string $start, ?string $end): void
    {
        $s = Carbon::parse($start, 'UTC');
        $e = $end !== null ? Carbon::parse($end, 'UTC') : null;
        Outage::factory()->create(['device_id' => $this->d[$name]->id, 'started_at' => $s, 'ended_at' => $e, 'duration_s' => $e !== null ? (int) $s->diffInSeconds($e) : null]);
        if ($e === null) {
            $this->d[$name]->forceFill(['status' => 'down'])->saveQuietly();
        }
    }

    /** rtr > sw > ap at Yard, a far switch below rtr at Depot, and a loner at no site. */
    private function network(): void
    {
        $this->yard = Site::factory()->create(['name' => 'Yard', 'kind' => 'tower']);
        $this->depot = Site::factory()->create(['name' => 'Depot', 'kind' => 'cabinet']);
        Site::factory()->create(['name' => 'Bare', 'kind' => 'tower']);
        $this->campus = Map::factory()->create(['name' => 'Campus', 'position' => 1]);
        $this->wing = Map::factory()->create(['name' => 'Wing', 'parent_map_id' => $this->campus->id, 'position' => 2]);

        $rtr = $this->device('rtr', $this->yard, [$this->campus], null, ['device_type' => DeviceType::Router, 'mgmt_ip' => '192.0.2.1']);
        $sw = $this->device('sw', $this->yard, [$this->wing], $rtr, ['device_type' => DeviceType::Switch, 'mgmt_ip' => '192.0.2.2']);
        $this->device('ap', $this->yard, [$this->wing], $sw, ['device_type' => DeviceType::Ap, 'mgmt_ip' => '192.0.2.3']);
        $this->device('far', $this->depot, [], $rtr, ['device_type' => DeviceType::Switch, 'mgmt_ip' => '198.51.100.1']);
        $this->device('loner', null, [], null, ['mgmt_ip' => '198.51.100.2']);

        $this->outage('sw', '2026-09-26 11:00:00', null);
        $this->outage('ap', '2026-09-26 11:00:00', null);
        $this->outage('far', '2026-09-26 08:00:00', '2026-09-26 09:00:00');
        $this->outage('loner', '2026-09-26 06:00:00', '2026-09-26 06:30:00');
    }

    /** @return list<string> */
    private function reported(string $query): array
    {
        $data = $this->getJson("/api/availability/report?range=24h&{$query}")->assertOk()->json('data');

        return collect($data['devices'])->pluck('name')->sort()->values()->all();
    }

    /** @return list<string> */
    private function outages(string $query): array
    {
        return collect($this->getJson("/api/outages?range=24h&{$query}")->assertOk()->json('data'))->pluck('device_name')->sort()->values()->all();
    }

    public function test_a_report_of_a_site_a_map_or_a_device_covers_its_devices(): void
    {
        $this->actingAsUser();
        $this->network();
        $rtr = $this->d['rtr']->id;

        $this->assertSame(['ap', 'rtr', 'sw'], $this->reported("view=site:{$this->yard->id}"));
        $this->assertSame(['loner'], $this->reported('view=site:none'));
        $this->assertSame(['ap', 'rtr', 'sw'], $this->reported("view=map:{$this->campus->id}"));
        $this->assertSame(['rtr'], $this->reported("view=map:{$this->campus->id}&submaps=0"));
        $this->assertSame(['ap', 'far', 'rtr', 'sw'], $this->reported("view=device:{$rtr}")); // across sites
        $this->assertSame(['rtr'], $this->reported("view=device:{$rtr}&only=1"));
        $this->assertSame(['ap'], $this->reported("view=site:{$this->yard->id}&scope=".rawurlencode(json_encode(['include' => ['device_types' => ['ap']]]))));
    }

    public function test_a_report_has_the_map_reports_figures_and_names_its_place(): void
    {
        $this->actingAsUser();
        $this->network();

        $site = $this->getJson("/api/availability/report?range=24h&view=site:{$this->yard->id}")->json('data');
        $this->assertSame(['type' => 'site', 'id' => $this->yard->id, 'name' => 'Yard', 'only' => false], $site['place']);
        $this->assertNull($site['map']);
        $this->assertSame([3, 2, 2, 1], [$site['summary']['devices'], $site['summary']['with_downtime'], $site['summary']['down_now'], $site['summary']['parent_outages']]);

        // The same devices as the map: the same figures as the map's own report.
        $map = $this->getJson("/api/maps/{$this->campus->id}/availability?range=24h&submaps=1")->assertOk()->json('data');
        $this->assertSame($map['summary'], $site['summary']);
        $place = $this->getJson("/api/availability/report?range=24h&view=map:{$this->campus->id}")->json('data');
        $this->assertSame($map, array_diff_key($place, ['place' => true]));
    }

    public function test_every_outages_endpoint_keeps_to_the_place(): void
    {
        $this->actingAsUser();
        $this->network();
        $rtr = $this->d['rtr']->id;
        $site = "view=site:{$this->yard->id}";

        $this->assertSame(['ap', 'sw'], $this->outages($site));
        $this->assertSame(['loner'], $this->outages('view=site:none'));
        $this->assertSame(['ap', 'sw'], $this->outages("view=map:{$this->campus->id}"));
        $this->assertSame([], $this->outages("view=map:{$this->campus->id}&submaps=0"));
        $this->assertSame(['ap', 'far', 'sw'], $this->outages("view=device:{$rtr}"));
        $this->assertSame([], $this->outages("view=device:{$rtr}&only=1"));
        $this->assertSame(['ap', 'far', 'loner', 'sw'], $this->outages('view=')); // everything

        $q = "range=24h&{$site}";
        $this->assertSame(2, $this->getJson("/api/outages/summary?{$q}")->assertOk()->json('data.outages'));
        $this->assertSame(2, $this->getJson("/api/outages/devices?{$q}")->assertOk()->json('data.total'));
        $this->assertSame(2, $this->getJson("/api/outages/incidents?{$q}")->assertOk()->json('data.outages'));
        $this->assertSame(2, array_sum(array_column($this->getJson("/api/outages/histogram?{$q}&group_by=type")->assertOk()->json('data.groups'), 'devices')));
        $lanes = $this->getJson("/api/outages/lanes?{$q}&group_by=kind")->assertOk()->json('data.lanes');
        $this->assertSame([3], array_values(array_unique(array_column($lanes, 'size')))); // of the site's devices
        $this->assertSame(1, $this->getJson("/api/outages/lanes/devices?{$q}&group_by=type&lane=type:ap")->assertOk()->json('data.total'));
        $this->assertSame(0, $this->getJson("/api/outages/long-down?{$q}")->assertOk()->json('data.devices'));
        $csv = $this->get("/api/outages/export?{$q}")->assertOk()->streamedContent();
        $this->assertStringContainsString('sw', $csv);
        $this->assertStringNotContainsString('far', $csv);
        $this->assertStringNotContainsString('loner', $csv);
    }

    public function test_a_map_being_viewed_groups_the_chart_by_its_sub_maps(): void
    {
        $this->actingAsUser();
        $this->network();

        $groups = $this->getJson("/api/outages/histogram?range=24h&view=map:{$this->campus->id}")->assertOk()->json('data.groups');
        $this->assertSame([$this->wing->id], array_column($groups, 'map_id'));

        // A lane picked inside it: `submaps` is the lane's map's, not the view's.
        $this->assertSame(['ap', 'sw'], $this->outages("view=map:{$this->campus->id}&map_id={$this->wing->id}&submaps=0"));
    }

    public function test_availability_and_outages_agree(): void
    {
        $this->actingAsUser();
        $this->network();

        foreach (["view=site:{$this->yard->id}", "view=map:{$this->campus->id}", "view=device:{$this->d['rtr']->id}"] as $view) {
            $report = $this->getJson("/api/availability/report?range=24h&{$view}")->json('data.summary');
            $tiles = $this->getJson("/api/outages/summary?range=24h&{$view}")->json('data');
            $this->assertSame([$report['outages'], $report['down_now']], [$tiles['outages'], $tiles['down_now']], $view);
        }
    }

    public function test_sites_list_has_a_lane_per_site_the_siteless_and_each_kinds_figures(): void
    {
        $this->actingAsUser();
        $this->network();
        $this->device('mast', Site::factory()->create(['name' => 'Mast', 'kind' => 'tower']));

        $data = $this->getJson('/api/availability?range=24h&list=sites')->assertOk()->json('data');
        $this->assertSame('sites', $data['list']);
        $this->assertArrayNotHasKey('maps', $data);
        $sites = collect($data['sites'])->keyBy('name');
        $this->assertSame(['Bare', 'Depot', 'Mast', 'Yard'], $sites->keys()->all());
        $this->assertSame(['tower', 'Tower'], [$sites['Yard']['kind'], $sites['Yard']['kind_label']]);
        $this->assertSame([3, 2, 7200], [$sites['Yard']['figures']['devices'], $sites['Yard']['figures']['down_now'], $sites['Yard']['figures']['down_s']]);
        $this->assertSame(0, $sites['Bare']['figures']['devices']);
        $this->assertSame([1, 1800], [$data['no_site']['devices'], $data['no_site']['down_s']]);

        $this->assertSame(['Cabinet', 'Tower'], array_column($data['kinds'], 'label'));
        $tower = $data['kinds'][1]['figures'];
        $this->assertSame([4, 7200], [$tower['devices'], $tower['down_s']]);
        // Over the kind's four devices, not its two sites.
        $this->assertEqualsWithDelta((100 + 95.83 * 2 + 100) / 4, $tower['uptime_pct'], 0.011);
        $this->assertArrayNotHasKey('cells', $tower);

        // The maps list is as it was.
        $maps = $this->getJson('/api/availability?range=24h')->assertOk()->json('data');
        $this->assertSame('maps', $maps['list']);
        $this->assertArrayNotHasKey('sites', $maps);
        $this->assertSame($data['summary']['outages'], $maps['summary']['outages']);
        $this->assertSame(3, $maps['summary']['on_no_map']);
        $this->getJson('/api/availability?list=racks')->assertUnprocessable();
    }

    public function test_sites_list_with_every_device_sited_has_no_siteless_row(): void
    {
        $this->actingAsUser();
        $this->device('a', Site::factory()->create());

        $this->assertNull($this->getJson('/api/availability?list=sites')->assertOk()->json('data.no_site'));
    }

    public function test_the_filter_preview_counts_within_the_place(): void
    {
        $this->actingAsUser();
        $this->network();

        $scope = rawurlencode(json_encode(['include' => ['device_types' => ['switch']]]));
        $p = $this->getJson("/api/availability/preview?scope={$scope}")->assertOk()->json('data');
        $this->assertSame([2, 5], [$p['count'], $p['total']]);
        $p = $this->getJson("/api/availability/preview?scope={$scope}&view=site:{$this->yard->id}")->assertOk()->json('data');
        $this->assertSame([1, 3], [$p['count'], $p['total']]);
    }

    public function test_the_picker_lists_sites_and_maps_with_their_counts(): void
    {
        $this->actingAsUser();
        $this->network();
        $this->device('paused', $this->depot, [], null, ['status' => 'down', 'monitored' => false]);
        Map::factory()->create(['name' => 'Empty']);

        $data = $this->getJson('/api/places')->assertOk()->json('data');
        $this->assertSame(['count' => 6, 'down' => 2], $data['everything']); // a paused device isn't down
        $this->assertSame([['Depot', 2, 0], ['Yard', 3, 2]], array_map(fn ($s) => [$s['name'], $s['count'], $s['down']], $data['sites']));
        $this->assertSame([['Campus', 3, 2], ['Wing', 2, 2]], array_map(fn ($m) => [$m['name'], $m['count'], $m['down']], $data['maps']));
    }

    public function test_the_picker_finds_devices_by_name_alias_or_address(): void
    {
        $this->actingAsUser();
        $this->network();
        $this->d['far']->forceFill(['alias' => 'Gate switch'])->save();

        $r = $this->getJson('/api/places/search?q=192.0.2&limit=2')->assertOk();
        $this->assertSame(['ap', 'rtr'], array_column($r->json('data'), 'name'));
        $this->assertSame(3, $r->json('meta.total'));
        $this->assertSame(['Gate switch'], array_column($this->getJson('/api/places/search?q=GATE')->json('data'), 'name'));
        $this->assertSame([], $this->getJson('/api/places/search?q=%25')->json('data')); // not a wildcard
        $this->getJson('/api/places/search?q=')->assertUnprocessable();
    }

    public function test_a_chosen_device_says_what_is_below_it_and_where_it_is(): void
    {
        $this->actingAsUser();
        $this->network();

        $sw = $this->getJson("/api/places/show?view=device:{$this->d['sw']->id}&only=1")->assertOk()->json('data');
        $this->assertSame(['sw', true], [$sw['name'], $sw['only']]);
        $this->assertSame([1, ['ap'], true], [$sw['device']['below'], $sw['device']['below_names'], $sw['device']['down']]);
        $this->assertSame('Yard', $sw['device']['site']['name']);
        $this->assertSame(['Wing'], array_column($sw['device']['maps'], 'name'));
        $this->assertSame('Yard', $this->getJson("/api/places/show?view=site:{$this->yard->id}")->assertOk()->json('data.name'));
    }

    public function test_parents_in_a_circle_end(): void
    {
        $this->actingAsUser();
        $a = $this->device('a', null);
        $b = $this->device('b', null, [], $a);
        $a->forceFill(['parent_device_id' => $b->id])->saveQuietly();

        $this->assertSame(['a', 'b'], $this->reported("view=device:{$a->id}"));
    }

    public function test_places_that_are_not_there_or_not_places_are_refused(): void
    {
        $this->actingAsUser();

        foreach (['/api/availability/report?', '/api/outages?range=24h&', '/api/places/show?'] as $url) {
            foreach (['site', 'map', 'device'] as $type) {
                $this->getJson("{$url}view={$type}:999999")->assertNotFound();
            }
            foreach (['rack:1', 'site:0', 'site:', 'site:1x', 'map:none', 'incidents', 'site:99999999999999999999'] as $bad) {
                $this->getJson("{$url}view={$bad}")->assertUnprocessable();
            }
        }
        $this->getJson('/api/availability/report')->assertUnprocessable();
        $this->getJson('/api/places/show')->assertUnprocessable();
    }

    public function test_restricted_operators_get_their_maps_and_devices_and_no_sites(): void
    {
        $this->network();
        $user = User::factory()->create(['is_admin' => false, 'restricted' => true]);
        $user->maps()->attach($this->wing->id);
        $this->actingAs($user);
        $this->getJson('/api/places')->assertForbidden();
        $this->getJson("/api/availability/report?view=map:{$this->wing->id}")->assertForbidden();

        $user->forceFill(['permissions' => ['outages']])->save();
        $this->actingAs($user->fresh());

        $data = $this->getJson('/api/places')->assertOk()->json('data');
        $this->assertSame([2, null, ['Wing']], [$data['everything']['count'], $data['sites'], array_column($data['maps'], 'name')]);
        $this->assertSame([], $this->getJson('/api/places/search?q=rtr')->json('data'));
        $this->assertSame(['ap', 'sw'], $this->reported("view=map:{$this->wing->id}"));
        $this->assertSame(['ap', 'sw'], $this->reported("view=device:{$this->d['sw']->id}"));
        $this->assertNull($this->getJson("/api/places/show?view=device:{$this->d['sw']->id}")->assertOk()->json('data.device.site'));

        $this->getJson('/api/availability?list=sites')->assertForbidden();
        foreach (['/api/availability/report?', '/api/outages?range=24h&', '/api/places/show?'] as $url) {
            $this->getJson("{$url}view=site:{$this->yard->id}")->assertForbidden();
            $this->getJson("{$url}view=site:none")->assertForbidden();
            $this->getJson("{$url}view=map:{$this->campus->id}")->assertNotFound();
            $this->getJson("{$url}view=device:{$this->d['rtr']->id}")->assertNotFound();
        }
    }

    public function test_below_a_device_follows_the_topology_where_no_parent_is_recorded(): void
    {
        $top = $this->device('topo-top', null);
        $found = $this->device('topo-found', null);
        $this->device('topo-other', null);
        Cache::put(TopologyController::CACHE_KEY, [$found->id => ['parent' => $top->id, 'port' => '7']]);

        $this->assertEqualsCanonicalizing([$top->id, $found->id], DeviceHierarchy::below($top->id));
        Cache::forget(TopologyController::CACHE_KEY);
        $this->assertSame([$top->id], DeviceHierarchy::below($top->id));
    }

    public function test_sites_use_the_kinds_named_in_settings(): void
    {
        $this->actingAsUser();
        SiteKind::query()->where('key', 'tower')->update(['label' => 'Mast site']);
        $this->device('mast-ap', Site::factory()->create(['name' => 'Mast', 'kind' => 'tower']));

        $sites = collect($this->getJson('/api/places')->assertOk()->json('data.sites'));
        $this->assertSame('Mast site', $sites->firstWhere('name', 'Mast')['kind_label']);
    }
}
