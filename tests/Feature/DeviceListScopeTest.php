<?php

namespace Tests\Feature;

use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * `GET /devices?scope=...`: the device list narrowed by an include / exclude targeting scope
 * (App\Support\DeviceScope), which the dashboard uses for its device selection. The resolving
 * itself is covered by DeviceScopeTest; this checks the list applies it, keeps sorting and paging,
 * and still hides what a restricted operator can't see.
 */
class DeviceListScopeTest extends TestCase
{
    use RefreshDatabase;

    private Map $site;

    private Map $tower;

    private Map $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->site = Map::factory()->create(['name' => 'Site']);
        $this->tower = Map::factory()->create(['name' => 'Tower', 'parent_map_id' => $this->site->id]);
        $this->other = Map::factory()->create(['name' => 'Other']);

        $this->device('site-router', 'router', $this->site, DeviceStatus::Up);
        $this->device('site-switch', 'switch', $this->site, DeviceStatus::Up);
        $this->device('tower-router', 'router', $this->tower, DeviceStatus::Down);
        $this->device('tower-ap', 'ap', $this->tower, DeviceStatus::Up);
        $this->device('other-router', 'router', $this->other, DeviceStatus::Unknown);
        $this->device('loose-server', 'server', null, DeviceStatus::Up);
    }

    private function device(string $name, string $type, ?Map $map, DeviceStatus $status): Device
    {
        $device = Device::factory()->create(['name' => $name, 'device_type' => $type, 'status' => $status]);
        if ($map) {
            DeviceMapPosition::create(['device_id' => $device->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        }

        return $device;
    }

    private function id(string $name): int
    {
        // Unscoped: a restricted operator's visibility scope would hide the device being named.
        return Device::withoutGlobalScopes()->where('name', $name)->value('id');
    }

    /** @return list<string> the names the list returns for $scope, in the list's order */
    private function names(array $scope, string $extra = ''): array
    {
        $url = '/api/devices?per_page=200&scope='.urlencode(json_encode($scope)).$extra;

        return collect($this->getJson($url)->assertOk()->json('data'))->pluck('name')->all();
    }

    public function test_an_empty_scope_lists_every_device(): void
    {
        $this->actingAsUser();

        $this->assertCount(6, $this->names([]));
        $this->assertCount(6, $this->names(['type' => 'combination', 'include' => [], 'exclude' => []]));
    }

    public function test_includes_by_type_and_by_map_with_and_without_sub_maps(): void
    {
        $this->actingAsUser();

        $this->assertSame(['other-router', 'site-router', 'tower-router'], $this->names(['include' => ['device_types' => ['router']]]));
        $this->assertSame(['site-router', 'site-switch'], $this->names(['include' => ['map_ids' => [$this->site->id]]]));
        $this->assertSame(
            ['site-router', 'site-switch', 'tower-ap', 'tower-router'],
            $this->names(['include' => ['map_ids' => [$this->site->id], 'submaps' => true]]),
        );
        // Type and map together: a device must match both.
        $this->assertSame(
            ['site-router', 'tower-router'],
            $this->names(['include' => ['device_types' => ['router'], 'map_ids' => [$this->site->id], 'submaps' => true]]),
        );
    }

    public function test_listed_devices_are_added_and_exclusions_win(): void
    {
        $this->actingAsUser();

        $this->assertSame(
            ['loose-server', 'site-router', 'site-switch'],
            $this->names(['include' => ['map_ids' => [$this->site->id], 'device_ids' => [$this->id('loose-server')]]]),
        );
        $this->assertSame(['loose-server'], $this->names(['include' => ['device_ids' => [$this->id('loose-server')]]]));

        // Everything except: access points and one listed router.
        $this->assertSame(
            ['loose-server', 'site-router', 'site-switch', 'tower-router'],
            $this->names(['exclude' => ['device_types' => ['ap'], 'device_ids' => [$this->id('other-router')]]]),
        );
        // A listed device that's also excluded stays out.
        $this->assertSame(
            ['site-router'],
            $this->names([
                'include' => ['map_ids' => [$this->site->id], 'device_ids' => [$this->id('tower-ap')]],
                'exclude' => ['device_types' => ['switch', 'ap']],
            ]),
        );
    }

    public function test_keeps_the_status_sort_paging_and_other_filters(): void
    {
        $this->actingAsUser();
        $routers = ['include' => ['device_types' => ['router']]];

        // Down first, then unknown, then up: the dashboard's order.
        $this->assertSame(['tower-router', 'other-router', 'site-router'], $this->names($routers, '&sort=status'));

        $url = '/api/devices?per_page=2&page=2&sort=status&scope='.urlencode(json_encode($routers));
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('data.0.name', 'site-router');

        // The dashboard's down count: scope plus status.
        $this->getJson('/api/devices?status=down&per_page=1&scope='.urlencode(json_encode($routers)))
            ->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_a_restricted_operator_only_gets_what_they_can_see(): void
    {
        $user = User::factory()->create(['is_admin' => false, 'restricted' => true]);
        $user->maps()->attach($this->other->id);
        $this->actingAs($user);

        // The scope resolves fleet-wide, but the list still hides devices on maps they can't open.
        $this->assertSame(['other-router'], $this->names(['include' => ['device_types' => ['router']]]));
        $this->assertSame([], $this->names(['include' => ['map_ids' => [$this->site->id]]]));
        $this->assertSame([], $this->names(['include' => ['device_ids' => [$this->id('site-router')]]]));
        $this->assertSame(['other-router'], $this->names(['exclude' => ['device_types' => ['ap']]]));
        $this->assertSame([], $this->names(['exclude' => ['device_types' => ['router']]]));
    }

    public function test_rejects_a_scope_that_is_not_json(): void
    {
        $this->actingAsUser();

        $this->getJson('/api/devices?scope=not-json')->assertUnprocessable()->assertJsonValidationErrors('scope');
        $this->getJson('/api/devices?scope[include][device_types][]=router')->assertUnprocessable()->assertJsonValidationErrors('scope');
    }
}
