<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TopologyController;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Link;
use App\Models\Map;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Smokeshow's menu, its devices in topology order, finding a device, and the graph for alike ones. */
class SmokeshowApiTest extends TestCase
{
    use RefreshDatabase;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget(TopologyController::CACHE_KEY);
        $this->site = Site::create(['name' => 'Riverside Warehouse', 'kind' => 'office']);
        $this->actingAs(User::factory()->create(['is_admin' => true]));
    }

    /** @param  array<string, mixed>  $attrs */
    private function device(string $name, string $type = 'switch', array $attrs = []): Device
    {
        static $n = 0;
        $n++;

        return Device::factory()->create($attrs + ['name' => $name, 'device_type' => $type, 'status' => 'up', 'monitored' => true, 'mgmt_ip' => '10.60.'.intdiv($n, 250).'.'.($n % 250 + 1), 'site_id' => $this->site->id]);
    }

    private function place(Map $map, Device ...$devices): void
    {
        foreach ($devices as $d) {
            DeviceMapPosition::create(['device_id' => $d->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        }
    }

    private function restrictTo(Map $map): void
    {
        $user = User::factory()->create(['is_admin' => false, 'restricted' => true]);
        $user->maps()->attach($map->id);
        $this->actingAs($user);
    }

    /** @return array<string, ?string> device name => the name of the one it's under */
    private function tree(string $query): array
    {
        $rows = collect($this->getJson("/api/smokeshow/devices?{$query}")->assertOk()->json('data.devices'));
        $names = $rows->pluck('name', 'id');

        return $rows->mapWithKeys(fn ($r) => [$r['name'] => $r['tree_parent_id'] === null ? null : $names[$r['tree_parent_id']]])->all();
    }

    private function pings(Device $d, array $rows): void
    {
        foreach ($rows as [$minutesAgo, $rtt, $loss]) {
            DB::table('ping_samples')->insert(['device_id' => $d->id, 'ts' => now()->subMinutes($minutesAgo)->format('Y-m-d H:i:s'), 'rtt_ms' => $rtt, 'loss_pct' => $loss, 'jitter_ms' => 1]);
        }
    }

    public function test_the_menu_counts_pinged_devices_and_leaves_empty_sites_out(): void
    {
        $empty = Site::create(['name' => 'Empty', 'kind' => 'office']);
        $tower = Site::create(['name' => 'Hill Tower', 'kind' => 'tower']);
        $r = $this->device('Router', 'router');
        $this->device('Down', 'switch', ['status' => 'down']);
        $this->device('Paused', 'switch', ['status' => 'down', 'monitored' => false]);
        $this->device('Label', 'unknown', ['mgmt_ip' => null]);
        $this->device('ISP', 'internet', ['site_id' => $tower->id]);
        $map = Map::factory()->create(['name' => 'Floor']);
        $this->place($map, $r);
        $campus = Map::factory()->create(['name' => 'Campus']);
        $map->update(['parent_map_id' => $campus->id]);
        Map::factory()->create(['name' => 'Bare']);

        $data = $this->getJson('/api/smokeshow/menu')->assertOk()->json('data');

        $this->assertSame(['worst' => null, 'internet' => 1, 'routers' => 1], $data['quick']);
        $this->assertSame(['id' => $map->id, 'name' => 'Floor', 'parent_map_id' => $campus->id, 'count' => 1, 'down' => 0], collect($data['maps'])->firstWhere('id', $map->id));
        $this->assertSame(1, collect($data['maps'])->firstWhere('name', 'Campus')['count']);
        $this->assertNull(collect($data['maps'])->firstWhere('name', 'Bare'));
        $sites = collect($data['kinds'])->mapWithKeys(fn ($k) => [$k['label'] => $k['sites']]);
        $this->assertSame([['id' => $this->site->id, 'name' => 'Riverside Warehouse', 'count' => 3, 'down' => 1]], $sites['Office']);
        $this->assertSame('Hill Tower', $sites['Tower'][0]['name']);
        $this->assertNotContains($empty->id, collect($data['kinds'])->flatMap(fn ($k) => array_column($k['sites'], 'id'))->all());
    }

    public function test_a_sites_devices_come_with_their_place_by_parent_then_link(): void
    {
        $router = $this->device('Router', 'router');
        $mdf = $this->device('MDF');
        Link::create(['a_device_id' => $mdf->id, 'b_device_id' => $router->id]);
        $this->device('AP', 'ap', ['parent_device_id' => $mdf->id]);
        $this->device('Clock', 'unknown');
        $this->device('Elsewhere', 'switch', ['site_id' => null, 'parent_device_id' => $mdf->id]);

        $this->assertSame(['AP' => 'MDF', 'Clock' => null, 'MDF' => 'Router', 'Router' => null], $this->tree("site={$this->site->id}"));
        $this->getJson("/api/smokeshow/devices?site={$this->site->id}")->assertJsonPath('data.name', 'Riverside Warehouse');
    }

    public function test_the_place_found_by_the_topology_check_is_used(): void
    {
        $mdf = $this->device('MDF');
        $bay = $this->device('Bay');
        $printer = $this->device('Printer', 'unknown', ['parent_device_id' => $mdf->id]);
        Cache::put(TopologyController::CACHE_KEY, [$printer->id => ['parent' => $bay->id, 'port' => '7']]);

        $this->assertSame('Bay', $this->tree("site={$this->site->id}")['Printer']);
        $row = collect($this->getJson("/api/smokeshow/devices?site={$this->site->id}")->json('data.devices'))->firstWhere('name', 'Printer');
        $this->assertSame('7', $row['tree_port']);

        // The scheduled check leaves it in that shape.
        $this->artisan('mymate:topology:check')->assertSuccessful();
        $kept = Cache::get(TopologyController::CACHE_KEY)[$printer->id];
        $this->assertSame([$mdf->id, null], [$kept['parent'], $kept['port']]);
    }

    public function test_a_device_missing_from_a_map_is_skipped_over_and_a_loop_is_cut(): void
    {
        $router = $this->device('Router', 'router');
        $mdf = $this->device('MDF', 'switch', ['parent_device_id' => $router->id]);
        $ap = $this->device('AP', 'ap', ['parent_device_id' => $mdf->id]);
        $map = Map::factory()->create();
        $this->place($map, $router, $ap);
        $this->assertSame(['AP' => 'Router', 'Router' => null], $this->tree("map={$map->id}"));

        $a = $this->device('Loop A', 'switch', ['site_id' => null]);
        $b = $this->device('Loop B', 'switch', ['site_id' => null, 'parent_device_id' => $a->id]);
        DB::table('devices')->where('id', $a->id)->update(['parent_device_id' => $b->id]);
        $loop = Map::factory()->create();
        $this->place($loop, $a, $b);
        $tree = $this->tree("map={$loop->id}");
        $this->assertCount(1, array_filter($tree, fn ($up) => $up === null));
        $this->assertCount(1, array_filter($tree));
    }

    public function test_a_map_of_maps_and_a_device_and_a_filter(): void
    {
        $router = $this->device('Router', 'router');
        $mdf = $this->device('MDF', 'switch', ['parent_device_id' => $router->id]);
        $this->device('AP', 'ap', ['parent_device_id' => $mdf->id, 'site_id' => null]);
        $campus = Map::factory()->create();
        $floor = Map::factory()->create(['parent_map_id' => $campus->id]);
        $this->place($floor, $mdf);

        $this->assertSame(['MDF' => null], $this->tree("map={$campus->id}"));
        $this->assertSame(['AP' => 'MDF', 'MDF' => null], $this->tree("device={$mdf->id}"));
        $this->assertSame(['Router' => null], $this->tree('quick=routers'));
        $this->assertSame(['AP' => null], $this->tree('scope='.urlencode(json_encode(['type' => 'combination', 'include' => ['device_types' => ['ap']]]))));
        $this->getJson('/api/smokeshow/devices')->assertUnprocessable();
        $this->getJson('/api/smokeshow/devices?quick=nope')->assertUnprocessable();
        $this->getJson('/api/smokeshow/devices?site=999999')->assertNotFound();
    }

    public function test_worst_right_now_is_by_recent_loss_then_latency(): void
    {
        $slow = $this->device('Slow');
        $fast = $this->device('Fast');
        $lossy = $this->device('Lossy');
        $down = $this->device('Down', 'switch', ['status' => 'down']);
        $paused = $this->device('Paused', 'switch', ['monitored' => false]);
        $old = $this->device('Old trouble');
        $this->pings($slow, [[5, 90, 0]]);
        $this->pings($fast, [[5, 2, 0]]);
        $this->pings($lossy, [[5, 9, 40], [6, null, 100]]);
        $this->pings($down, [[5, null, 100]]);
        $this->pings($paused, [[5, 9, 80]]);
        $this->pings($old, [[90, 9, 80]]);

        $this->assertSame(['Lossy', 'Slow', 'Fast'], array_keys($this->tree('quick=worst')));
    }

    public function test_worst_right_now_for_some_kinds_of_device(): void
    {
        foreach (['internet', 'router', 'switch', 'ap', 'server', 'unknown'] as $i => $type) {
            $this->pings($this->device($type, $type), [[5, 10, 50 - $i]]);
        }
        $names = fn (string $list) => array_keys($this->tree("quick={$list}"));

        $this->assertSame(['internet', 'router', 'switch', 'ap'], $names('worst-infrastructure'));
        $this->assertSame(['internet', 'router'], $names('worst-routers'));
        $this->assertSame(['switch', 'ap'], $names('worst-access'));
        $this->assertSame(['server', 'unknown'], $names('worst-other'));
        $this->assertSame(['internet', 'router', 'switch', 'ap', 'server', 'unknown'], $names('worst'));
    }

    public function test_each_worst_list_has_its_own_thirty(): void
    {
        for ($i = 1; $i <= 31; $i++) {
            $this->pings($this->device("Camera {$i}", 'unknown'), [[5, 10, 50 + $i]]);
        }
        $this->pings($this->device('Core', 'router'), [[5, 10, 2]]);

        $all = array_keys($this->tree('quick=worst'));
        $this->assertCount(30, $all);
        $this->assertSame('Camera 31', $all[0]);
        $this->assertNotContains('Core', $all);
        $this->assertSame(['Core'], array_keys($this->tree('quick=worst-infrastructure')));
    }

    public function test_finding_a_device_by_name_or_address(): void
    {
        $bay = $this->device('Bay 1 switch', 'switch', ['mgmt_ip' => '10.61.0.9']);
        $loose = $this->device('Bay camera', 'unknown', ['site_id' => null]);
        $this->device('Office');

        $rows = $this->getJson('/api/smokeshow/search?q=bay')->assertOk()->assertJsonPath('meta.more', false)->json('data');
        $this->assertSame([[$bay->id, 'Riverside Warehouse'], [$loose->id, null]], array_map(fn ($r) => [$r['id'], $r['site']['name'] ?? null], $rows));
        $this->assertSame(['Bay 1 switch'], array_column($this->getJson('/api/smokeshow/search?q=10.61.0')->json('data'), 'name'));
        $this->assertSame([], $this->getJson('/api/smokeshow/search?q=%25')->json('data'));
    }

    public function test_a_group_is_typical_latency_with_the_worst_loss(): void
    {
        $this->travelTo(now()->startOfDay()->addMinutes(630)); // today: only current partitions exist
        [$a, $b, $c] = [$this->device('AP 1', 'ap'), $this->device('AP 2', 'ap'), $this->device('AP 3', 'ap')];
        $this->pings($a, [[10, 4, 0], [9, 4, 0]]);
        $this->pings($b, [[10, 6, 0], [9, null, 100]]);
        $this->pings($c, [[10, 80, 20], [9, 8, 0]]);

        $url = "/api/smokeshow/group-history?ids={$a->id},{$b->id},{$c->id}&from=".now()->subMinutes(30)->toIso8601ZuluString().'&to='.now()->toIso8601ZuluString().'&points=30';
        $data = $this->getJson($url)->assertOk()->json('data');
        $series = collect($data['series'])->keyBy('metric');
        $seen = fn (string $m) => array_values(array_filter($series[$m]['avg'], fn ($v) => $v !== null));

        $this->assertSame(60, $data['step']);
        $this->assertEquals([6, 6], $seen('rtt_ms')); // of 4, 6 and 80, then of 4 and 8
        $this->assertEquals([20, 100], $seen('loss_pct'));
        $this->assertEquals(50, $series['loss_pct']['stats']['avg']); // AP 2's own, not 60
        $this->assertEquals(['device_id' => $b->id, 'loss_pct' => 50], $data['worst']);

        $this->getJson('/api/smokeshow/group-history?ids=1;2&from=2026-09-26&to=2026-09-27')->assertUnprocessable();
    }

    public function test_a_restricted_operator_gets_their_maps_devices_and_no_sites(): void
    {
        $router = $this->device('Router', 'router');
        $mdf = $this->device('MDF', 'switch', ['parent_device_id' => $router->id]);
        $ap = $this->device('AP', 'ap', ['parent_device_id' => $mdf->id]);
        $mine = Map::factory()->create(['name' => 'Mine']);
        $other = Map::factory()->create(['name' => 'Other']);
        $this->place($mine, $mdf, $ap);
        $this->place($other, $router);
        Cache::put(TopologyController::CACHE_KEY, [$mdf->id => ['parent' => $router->id, 'port' => 'ether3']]);
        $this->restrictTo($mine);

        $menu = $this->getJson('/api/smokeshow/menu')->assertOk()->json('data');
        $this->assertSame([[], ['Mine'], 0], [$menu['kinds'], array_column($menu['maps'], 'name'), $menu['quick']['routers']]);
        $this->assertSame(['AP' => 'MDF', 'MDF' => null], $this->tree("map={$mine->id}"));
        $rows = $this->getJson("/api/smokeshow/devices?map={$mine->id}")->json('data.devices');
        $this->assertStringNotContainsString('ether3', json_encode($rows));
        $this->assertStringNotContainsString('Router', json_encode($rows));

        $this->getJson("/api/smokeshow/devices?map={$other->id}")->assertNotFound();
        $this->getJson("/api/smokeshow/devices?device={$router->id}")->assertNotFound();
        $this->getJson("/api/smokeshow/devices?site={$this->site->id}")->assertForbidden();
        $this->assertSame([null], array_column($this->getJson('/api/smokeshow/search?q=MDF')->json('data'), 'site'));
        $this->assertSame([], $this->getJson('/api/smokeshow/search?q=Router')->json('data'));
        $this->getJson("/api/smokeshow/group-history?ids={$router->id}&from=".now()->subHour()->toIso8601ZuluString().'&to='.now()->toIso8601ZuluString())->assertNotFound();
    }
}
