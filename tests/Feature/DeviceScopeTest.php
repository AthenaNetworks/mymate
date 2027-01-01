<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Enums\AlertCondition;
use App\Enums\BackupStatus;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\MaintenanceWindow;
use App\Models\Map;
use App\Models\Sensor;
use App\Models\Site;
use App\Models\User;
use App\Support\DeviceScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Targeting scopes (alert policies, maintenance windows, custom sensors): the original single
 * choice, and combinations of device types, maps and devices with exclusions.
 */
class DeviceScopeTest extends TestCase
{
    use RefreshDatabase;

    private Map $site;

    private Map $building;

    private Map $lab;

    /** @var array<string, Device> */
    private array $d = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Site > Building (a sub-map); Lab is separate.
        $this->site = Map::factory()->create(['name' => 'Site']);
        $this->building = Map::factory()->create(['name' => 'Building', 'parent_map_id' => $this->site->id]);
        $this->lab = Map::factory()->create(['name' => 'Lab']);

        $make = function (string $name, DeviceType $type, array $maps): Device {
            $device = Device::factory()->create(['name' => $name, 'device_type' => $type]);
            foreach ($maps as $map) {
                DeviceMapPosition::create(['device_id' => $device->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
            }

            return $this->d[$name] = $device;
        };

        $make('site-router', DeviceType::Router, [$this->site]);
        $make('site-switch', DeviceType::Switch, [$this->site]);
        $make('bldg-switch', DeviceType::Switch, [$this->building]);
        $make('bldg-ap', DeviceType::Ap, [$this->building]);
        $make('lab-router', DeviceType::Router, [$this->lab]);
        $make('loose-server', DeviceType::Server, []);
    }

    /** @param  list<string>  $names */
    private function ids(array $names): array
    {
        $ids = array_map(fn (string $n) => $this->d[$n]->id, $names);
        sort($ids);

        return $ids;
    }

    private function resolved(?array $scope): ?array
    {
        $ids = DeviceScope::resolve($scope);
        if ($ids !== null) {
            sort($ids);
        }

        return $ids;
    }

    public function test_the_original_single_choice_scopes_resolve_as_before(): void
    {
        $this->assertNull($this->resolved(null));
        $this->assertNull($this->resolved(['type' => 'all']));
        $this->assertSame($this->ids(['lab-router', 'site-router']), $this->resolved(['type' => 'device_type', 'device_type' => 'router']));
        // A single map: only devices placed directly on it, never its sub-maps.
        $this->assertSame($this->ids(['site-router', 'site-switch']), $this->resolved(['type' => 'map', 'map_id' => $this->site->id]));
        $this->assertSame($this->ids(['bldg-ap']), $this->resolved(['type' => 'devices', 'device_ids' => [$this->d['bldg-ap']->id]]));
    }

    public function test_types_are_or_ed_and_types_and_maps_are_and_ed(): void
    {
        // Routers OR switches, anywhere.
        $this->assertSame(
            $this->ids(['bldg-switch', 'lab-router', 'site-router', 'site-switch']),
            $this->resolved(['include' => ['device_types' => ['router', 'switch']]]),
        );
        // Site OR Lab, any type.
        $this->assertSame(
            $this->ids(['lab-router', 'site-router', 'site-switch']),
            $this->resolved(['include' => ['map_ids' => [$this->site->id, $this->lab->id]]]),
        );
        // Routers AND on Site or Lab.
        $this->assertSame(
            $this->ids(['lab-router', 'site-router']),
            $this->resolved(['include' => ['device_types' => ['router'], 'map_ids' => [$this->site->id, $this->lab->id]]]),
        );
    }

    public function test_sub_maps_are_off_unless_asked_for(): void
    {
        $off = ['include' => ['map_ids' => [$this->site->id]]];
        $on = ['include' => ['map_ids' => [$this->site->id], 'submaps' => true]];

        $this->assertSame($this->ids(['site-router', 'site-switch']), $this->resolved($off));
        $this->assertSame($this->ids(['bldg-ap', 'bldg-switch', 'site-router', 'site-switch']), $this->resolved($on));
    }

    public function test_listed_devices_are_added_whatever_the_rules_say(): void
    {
        $this->assertSame(
            $this->ids(['lab-router', 'loose-server', 'site-router']),
            $this->resolved(['include' => ['device_types' => ['router'], 'device_ids' => [$this->d['loose-server']->id]]]),
        );
        // Only listed devices: just those.
        $this->assertSame(
            $this->ids(['loose-server']),
            $this->resolved(['include' => ['device_ids' => [$this->d['loose-server']->id]]]),
        );
    }

    /** Puts these devices at a new site. @param  list<string>  $names */
    private function siteWith(array $names): Site
    {
        $site = Site::factory()->create();
        Device::whereIn('id', $this->ids($names))->update(['site_id' => $site->id]);

        return $site;
    }

    public function test_sites_and_maps_are_either_or_and_types_narrow_both(): void
    {
        $yard = $this->siteWith(['loose-server', 'lab-router']);
        $office = $this->siteWith(['bldg-ap']);

        $this->assertSame($this->ids(['lab-router', 'loose-server']), $this->resolved(['include' => ['site_ids' => [$yard->id]]]));
        $this->assertSame($this->ids(['bldg-ap', 'lab-router', 'loose-server']), $this->resolved(['include' => ['site_ids' => [$yard->id, $office->id]]]));
        // At the site or on the map: neither device needs both.
        $this->assertSame(
            $this->ids(['lab-router', 'loose-server', 'site-router', 'site-switch']),
            $this->resolved(['include' => ['site_ids' => [$yard->id], 'map_ids' => [$this->site->id]]]),
        );
        $this->assertSame(
            $this->ids(['lab-router', 'site-router']),
            $this->resolved(['include' => ['device_types' => ['router'], 'site_ids' => [$yard->id], 'map_ids' => [$this->site->id]]]),
        );
        $this->assertSame(
            $this->ids(['bldg-switch', 'lab-router', 'loose-server']),
            $this->resolved(['include' => ['site_ids' => [$yard->id], 'device_ids' => [$this->d['bldg-switch']->id]]]),
        );
    }

    public function test_a_site_can_be_excluded(): void
    {
        $yard = $this->siteWith(['loose-server', 'lab-router']);

        $this->assertSame(
            $this->ids(['bldg-ap', 'bldg-switch', 'site-router', 'site-switch']),
            $this->resolved(['exclude' => ['site_ids' => [$yard->id]]]),
        );
        $this->assertSame($this->ids(['site-router']), $this->resolved([
            'include' => ['device_types' => ['router']], 'exclude' => ['site_ids' => [$yard->id]],
        ]));
        $this->assertSame($this->ids(['lab-router', 'loose-server']), DeviceScope::resolveParts(['exclude' => ['site_ids' => [$yard->id]]])['except']);
    }

    public function test_a_site_that_is_empty_or_deleted_matches_no_devices_never_all(): void
    {
        $site = Site::factory()->create();
        $scope = ['type' => 'combination', 'include' => ['site_ids' => [$site->id]]];
        $policy = $this->policy(AlertCondition::DeviceDown, $scope);

        $this->assertSame([], $this->resolved($policy->fresh()->scope));
        $site->delete();
        $this->assertSame([], $this->resolved($policy->fresh()->scope));
        $this->assertTrue($policy->fresh()->claimsDevices());
    }

    public function test_a_scope_with_sites_is_saved_with_its_devices_for_older_releases(): void
    {
        $this->actingAsUser();
        $yard = $this->siteWith(['loose-server', 'lab-router']);
        $scope = ['include' => ['site_ids' => [$yard->id]], 'exclude' => ['device_types' => ['server']]];
        $window = ['starts_at' => now()->subMinute()->toIso8601String(), 'ends_at' => now()->addHour()->toIso8601String()];

        $saved = [
            ['alert-policies', 'alert_policies', ['name' => 'P', 'condition' => 'device_down']],
            ['maintenance-windows', 'maintenance_windows', ['name' => 'W'] + $window],
            ['sensors', 'sensors', ['name' => 'S', 'oid' => '1.3.6.1.2.1.1.3.0']],
        ];
        foreach ($saved as [$path, $table, $body]) {
            $made = $this->postJson("/api/{$path}", $body + ['scope' => $scope])->assertCreated()
                ->assertJsonPath('data.scope.type', 'combination')
                ->assertJsonPath('data.scope.include.site_ids', [$yard->id])
                ->assertJsonMissingPath('data.scope.rules')
                ->assertJsonMissingPath('data.scope.exclude.site_ids');

            // What's in the column, as a release without sites reads it: the devices it matched.
            $raw = json_decode(DB::table($table)->where('id', $made->json('data.id'))->value('scope'), true);
            $this->assertSame('devices', $raw['type'], $path);
            $this->assertSame($this->ids(['lab-router']), $raw['device_ids'], $path);
            $this->assertArrayNotHasKey('include', $raw, $path);
            $this->getJson("/api/{$path}")->assertOk()->assertJsonPath('data.0.scope.include.site_ids', [$yard->id]);
        }

        // This release follows the site, not that list.
        $this->d['site-router']->update(['site_id' => $yard->id]);
        $this->assertSame($this->ids(['lab-router', 'site-router']), $this->resolved(AlertPolicy::latest('id')->first()->scope));
    }

    public function test_sites_are_validated_and_counted_in_the_preview(): void
    {
        $this->actingAsUser();
        $yard = $this->siteWith(['loose-server', 'lab-router']);

        $this->postJson('/api/scopes/preview', ['scope' => ['include' => ['site_ids' => [$yard->id]]]])
            ->assertOk()->assertJsonPath('data.all', false)->assertJsonPath('data.count', 2);
        $this->postJson('/api/scopes/preview', ['scope' => ['include' => ['site_ids' => [999999]]]])
            ->assertStatus(422)->assertJsonValidationErrors('scope.include.site_ids.0');
    }

    public function test_a_policy_and_a_maintenance_window_for_a_site_cover_only_its_devices(): void
    {
        Http::fake();
        $yard = $this->siteWith(['lab-router', 'bldg-switch']);
        $policy = $this->policy(AlertCondition::DeviceDown, ['type' => 'combination', 'include' => ['site_ids' => [$yard->id]]]);
        MaintenanceWindow::create([
            'name' => 'Router work', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(), 'enabled' => true,
            'scope' => ['type' => 'combination', 'include' => ['device_types' => ['router'], 'site_ids' => [$yard->id]]],
        ]);
        foreach (['lab-router', 'bldg-switch', 'site-router'] as $name) {
            $this->d[$name]->update(['status' => DeviceStatus::Down]);
        }
        app(EvaluateAlerts::class)();

        // The window holds the router at the site; the site router is at another one.
        $this->assertEqualsCanonicalizing([$this->key('bldg-switch')], $this->keysOf($policy));
    }

    public function test_exclusions_by_type_map_and_device_always_win(): void
    {
        $all = Device::count();

        // Everything except APs.
        $this->assertCount($all - 1, $this->resolved(['exclude' => ['device_types' => ['ap']]]));
        // Everything except Lab, and except Site with its sub-maps.
        $this->assertSame($this->ids(['bldg-ap', 'bldg-switch', 'loose-server', 'site-router', 'site-switch']), $this->resolved(['exclude' => ['map_ids' => [$this->lab->id]]]));
        $this->assertSame($this->ids(['lab-router', 'loose-server']), $this->resolved(['exclude' => ['map_ids' => [$this->site->id], 'submaps' => true]]));
        // Switches on Site with its sub-maps, except one listed device and except the Building map.
        $this->assertSame(
            $this->ids(['site-switch']),
            $this->resolved([
                'include' => ['device_types' => ['switch'], 'map_ids' => [$this->site->id], 'submaps' => true],
                'exclude' => ['map_ids' => [$this->building->id]],
            ]),
        );
        // An exclusion beats a device listed for inclusion.
        $this->assertSame([], $this->resolved([
            'include' => ['device_ids' => [$this->d['lab-router']->id]],
            'exclude' => ['device_types' => ['router']],
        ]));
        // Several types, maps and devices in one exclusion: any of them takes a device out.
        $this->assertSame($this->ids(['bldg-ap']), $this->resolved([
            'exclude' => [
                'device_types' => ['router', 'server'],
                'map_ids' => [$this->site->id, $this->lab->id],
                'device_ids' => [$this->d['bldg-switch']->id],
            ],
        ]));
    }

    public function test_an_empty_combination_is_fleet_wide(): void
    {
        $this->assertNull($this->resolved(['include' => [], 'exclude' => []]));
        $this->assertNull(DeviceScope::normalize(['include' => ['device_types' => [], 'map_ids' => []], 'exclude' => []]));
    }

    public function test_normalize_keeps_known_fields_only(): void
    {
        $this->assertNull(DeviceScope::normalize(null));
        $this->assertNull(DeviceScope::normalize(['type' => 'all', 'junk' => 1]));
        $this->assertSame(['type' => 'map', 'map_id' => 7], DeviceScope::normalize(['type' => 'map', 'map_id' => '7', 'extra' => 'x']));
        $this->assertSame(
            [
                'type' => 'combination',
                'include' => ['device_types' => ['router', 'switch'], 'map_ids' => [3, 9], 'submaps' => true, 'device_ids' => []],
                'exclude' => ['device_types' => [], 'map_ids' => [], 'submaps' => false, 'device_ids' => [4]],
            ],
            DeviceScope::normalize([
                'include' => ['device_types' => ['switch', 'router', 'switch', 'toaster'], 'map_ids' => [9, '3', 9], 'submaps' => '1', 'other' => 1],
                'exclude' => ['device_ids' => [4, 4, 0, -2]],
            ]),
        );
    }

    public function test_alert_policies_save_and_return_a_combination_scope(): void
    {
        $this->actingAsUser();
        $scope = [
            'type' => 'combination',
            'include' => ['device_types' => ['router', 'switch'], 'map_ids' => [$this->site->id], 'submaps' => false, 'device_ids' => []],
            'exclude' => ['device_types' => ['ap'], 'map_ids' => [$this->lab->id], 'submaps' => true, 'device_ids' => [$this->d['loose-server']->id]],
        ];

        $id = $this->postJson('/api/alert-policies', ['name' => 'Core down', 'condition' => 'device_down', 'scope' => $scope])
            ->assertCreated()
            ->assertJsonPath('data.scope.include.device_types', ['router', 'switch'])
            ->assertJsonPath('data.scope.exclude.map_ids', [$this->lab->id])
            ->json('data.id');
        $this->assertSame($scope, AlertPolicy::find($id)->scope);

        // Back to fleet-wide.
        $this->putJson("/api/alert-policies/{$id}", ['scope' => ['include' => [], 'exclude' => []]])->assertOk();
        $this->assertNull(AlertPolicy::find($id)->scope);
    }

    public function test_combination_scopes_are_validated(): void
    {
        $this->actingAsUser();
        $post = fn (array $scope) => $this->postJson('/api/alert-policies', ['name' => 'P', 'condition' => 'device_down', 'scope' => $scope]);

        $post(['include' => ['device_types' => ['toaster']]])->assertStatus(422)->assertJsonValidationErrors('scope.include.device_types.0');
        $post(['exclude' => ['map_ids' => [999999]]])->assertStatus(422)->assertJsonValidationErrors('scope.exclude.map_ids.0');
        $post(['include' => ['device_ids' => [999999]]])->assertStatus(422)->assertJsonValidationErrors('scope.include.device_ids.0');
        $post(['include' => ['submaps' => 'sometimes']])->assertStatus(422)->assertJsonValidationErrors('scope.include.submaps');
        // The two shapes can't be mixed.
        $post(['type' => 'map', 'map_id' => $this->site->id, 'include' => ['device_types' => ['router']]])
            ->assertStatus(422)->assertJsonValidationErrors('scope.include');
        // The original shape still validates as before.
        $post(['type' => 'device_type', 'device_type' => 'toaster'])->assertStatus(422)->assertJsonValidationErrors('scope.device_type');
    }

    public function test_maintenance_windows_and_sensors_take_combination_scopes_too(): void
    {
        $this->actingAsUser();
        $scope = ['include' => ['map_ids' => [$this->site->id], 'submaps' => true], 'exclude' => ['device_types' => ['ap']]];

        $w = $this->postJson('/api/maintenance-windows', [
            'name' => 'Site work', 'starts_at' => now()->subMinute()->toIso8601String(), 'ends_at' => now()->addHour()->toIso8601String(), 'scope' => $scope,
        ])->assertCreated()->json('data.id');
        $this->assertSame($this->ids(['bldg-switch', 'site-router', 'site-switch']), $this->resolved(MaintenanceWindow::find($w)->scope));

        $s = $this->postJson('/api/sensors', ['name' => 'Uptime', 'oid' => '1.3.6.1.2.1.1.3.0', 'scope' => $scope])
            ->assertCreated()->json('data.id');
        $this->assertSame($this->ids(['bldg-switch', 'site-router', 'site-switch']), $this->resolved(Sensor::find($s)->scope));
    }

    public function test_the_preview_counts_the_devices_a_scope_covers(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/scopes/preview', ['scope' => ['include' => ['device_types' => ['router']], 'exclude' => ['map_ids' => [$this->lab->id]]]])
            ->assertOk()
            ->assertJsonPath('data.all', false)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.total', 6)
            ->assertJsonPath('data.sample.0.name', 'site-router');

        $this->postJson('/api/scopes/preview', ['scope' => null])
            ->assertOk()->assertJsonPath('data.all', true)->assertJsonPath('data.count', 6);

        $this->postJson('/api/scopes/preview', ['scope' => ['include' => ['device_types' => ['toaster']]]])->assertStatus(422);
    }

    public function test_the_preview_is_for_admins_only(): void
    {
        $this->actingAs(User::factory()->create()); // an ordinary operator
        $this->postJson('/api/scopes/preview', ['scope' => null])->assertForbidden();
    }

    public function test_an_excluded_device_doesnt_alert(): void
    {
        Http::fake();
        $policy = AlertPolicy::factory()->create([
            'condition' => AlertCondition::DeviceDown,
            'scope' => ['include' => ['map_ids' => [$this->site->id], 'submaps' => true], 'exclude' => ['device_types' => ['ap']]],
        ]);
        $policy->transports()->attach(AlertTransport::factory()->create());

        foreach (['bldg-ap', 'bldg-switch', 'lab-router'] as $name) {
            $this->d[$name]->update(['status' => DeviceStatus::Down]);
        }
        app(EvaluateAlerts::class)();

        // Only the Building switch: the AP is excluded and the Lab router is out of scope.
        $this->assertSame(["device:{$this->d['bldg-switch']->id}"], AlertEvent::where('alert_policy_id', $policy->id)->pluck('dedupe_key')->all());
    }

    /** A device_down-style policy with its own transport. */
    private function policy(AlertCondition $condition, ?array $scope, ?bool $overrides = null): AlertPolicy
    {
        $policy = AlertPolicy::factory()->create(['condition' => $condition, 'scope' => $scope, 'overrides_fleet_wide' => $overrides]);
        $policy->transports()->attach(AlertTransport::factory()->create());

        return $policy;
    }

    /** @return list<string> the dedupe keys a policy has open, sorted */
    private function keysOf(AlertPolicy $policy): array
    {
        $keys = AlertEvent::where('alert_policy_id', $policy->id)->pluck('dedupe_key')->all();
        sort($keys);

        return $keys;
    }

    private function key(string $name): string
    {
        return "device:{$this->d[$name]->id}";
    }

    /** "Everything except access points" beside a fleet-wide policy, with a router and an AP down. */
    private function fleetAndAllButAps(?bool $overrides): array
    {
        Http::fake();
        $fleet = $this->policy(AlertCondition::DeviceDown, null);
        $allButAps = $this->policy(AlertCondition::DeviceDown, ['type' => 'combination', 'exclude' => ['device_types' => ['ap']]], $overrides);
        foreach (['site-router', 'bldg-ap'] as $name) {
            $this->d[$name]->update(['status' => DeviceStatus::Down]);
        }
        app(EvaluateAlerts::class)();

        return [$fleet, $allButAps];
    }

    public function test_an_exclude_only_scope_does_not_take_devices_from_the_fleet_wide_policy_by_default(): void
    {
        [$fleet, $allButAps] = $this->fleetAndAllButAps(null);

        // The fleet-wide policy still alerts on both; the other leaves its excluded AP out.
        $this->assertEqualsCanonicalizing([$this->key('site-router'), $this->key('bldg-ap')], $this->keysOf($fleet));
        $this->assertSame([$this->key('site-router')], $this->keysOf($allButAps));
    }

    public function test_an_exclude_only_scope_set_to_override_takes_its_devices_over(): void
    {
        [$fleet, $allButAps] = $this->fleetAndAllButAps(true);

        $this->assertSame([$this->key('bldg-ap')], $this->keysOf($fleet));
        $this->assertSame([$this->key('site-router')], $this->keysOf($allButAps));
    }

    public function test_a_scope_with_include_rules_set_not_to_override_leaves_the_fleet_wide_policy_alone(): void
    {
        Http::fake();
        $fleet = $this->policy(AlertCondition::DeviceDown, null);
        $routers = $this->policy(AlertCondition::DeviceDown, ['type' => 'combination', 'include' => ['device_types' => ['router']]], false);
        $this->d['site-router']->update(['status' => DeviceStatus::Down]);
        app(EvaluateAlerts::class)();

        $this->assertSame([$this->key('site-router')], $this->keysOf($fleet));
        $this->assertSame([$this->key('site-router')], $this->keysOf($routers));
    }

    public function test_include_rules_and_old_shape_scopes_still_take_devices_over_by_default(): void
    {
        Http::fake();
        $fleet = $this->policy(AlertCondition::DeviceDown, null);
        $oldShape = $this->policy(AlertCondition::DeviceDown, ['type' => 'device_type', 'device_type' => 'router']);
        $combined = $this->policy(AlertCondition::DeviceDown, ['type' => 'combination', 'include' => ['device_ids' => [$this->d['bldg-switch']->id]]]);
        foreach (['site-router', 'bldg-switch', 'bldg-ap'] as $name) {
            $this->d[$name]->update(['status' => DeviceStatus::Down]);
        }
        app(EvaluateAlerts::class)();

        // The router and the listed switch belong to the narrower policies; only the AP is left.
        $this->assertSame([$this->key('bldg-ap')], $this->keysOf($fleet));
        $this->assertSame([$this->key('site-router')], $this->keysOf($oldShape));
        $this->assertSame([$this->key('bldg-switch')], $this->keysOf($combined));
    }

    public function test_an_exclude_only_scope_alerts_the_same_as_listing_the_rest(): void
    {
        // backup_failed filters in the database, where "all except" uses the excluded ids.
        Http::fake();
        foreach (['site-router', 'bldg-ap', 'lab-router'] as $name) {
            $this->d[$name]->update(['backup_status' => BackupStatus::Failed, 'backup_message' => 'timeout']);
        }
        $allButAps = $this->policy(AlertCondition::BackupFailed, ['type' => 'combination', 'exclude' => ['device_types' => ['ap']]], false);
        $listed = $this->policy(AlertCondition::BackupFailed, ['type' => 'devices', 'device_ids' => $this->ids(['site-router', 'site-switch', 'bldg-switch', 'lab-router', 'loose-server'])], false);
        app(EvaluateAlerts::class)();

        $expected = ["{$this->key('lab-router')}:backup", "{$this->key('site-router')}:backup"];
        sort($expected);
        $this->assertSame($expected, $this->keysOf($allButAps));
        $this->assertSame($expected, $this->keysOf($listed));
    }

    public function test_resolve_parts_gives_the_excluded_ids_for_an_exclude_only_scope(): void
    {
        $parts = DeviceScope::resolveParts(['type' => 'combination', 'exclude' => ['device_types' => ['ap']]]);
        $this->assertSame($this->ids(['bldg-ap']), $parts['except']);
        $this->assertSame($this->ids(['site-router', 'site-switch', 'bldg-switch', 'lab-router', 'loose-server']), $parts['ids']);

        // With include rules the ids are the whole answer.
        $this->assertNull(DeviceScope::resolveParts(['include' => ['device_types' => ['router']], 'exclude' => ['map_ids' => [$this->lab->id]]])['except']);
        $this->assertSame(['ids' => null, 'except' => null], DeviceScope::resolveParts(null));
    }

    public function test_has_include_rules(): void
    {
        $this->assertFalse(DeviceScope::hasIncludeRules(null));
        $this->assertFalse(DeviceScope::hasIncludeRules(['type' => 'all']));
        $this->assertTrue(DeviceScope::hasIncludeRules(['type' => 'map', 'map_id' => $this->site->id]));
        $this->assertTrue(DeviceScope::hasIncludeRules(['type' => 'devices', 'device_ids' => [1]]));
        $this->assertFalse(DeviceScope::hasIncludeRules(['type' => 'combination', 'exclude' => ['device_types' => ['ap']]]));
        $this->assertTrue(DeviceScope::hasIncludeRules(['include' => ['device_ids' => [1]]]));
    }

    public function test_a_maintenance_window_with_a_combination_scope_suppresses_its_devices(): void
    {
        Http::fake();
        MaintenanceWindow::create([
            'name' => 'Site work', 'starts_at' => now()->subMinute(), 'ends_at' => now()->addHour(), 'enabled' => true,
            'scope' => ['type' => 'combination', 'include' => ['map_ids' => [$this->site->id], 'submaps' => true], 'exclude' => ['device_types' => ['ap']]],
        ]);
        $fleet = $this->policy(AlertCondition::DeviceDown, null);
        foreach (['bldg-switch', 'bldg-ap', 'lab-router'] as $name) {
            $this->d[$name]->update(['status' => DeviceStatus::Down]);
        }
        app(EvaluateAlerts::class)();

        // The Building switch is under the window; the AP is excepted from it and the Lab router outside it.
        $this->assertEqualsCanonicalizing([$this->key('bldg-ap'), $this->key('lab-router')], $this->keysOf($fleet));
    }

    public function test_the_override_setting_is_saved_returned_and_validated(): void
    {
        $this->actingAsUser();
        $scope = ['type' => 'combination', 'exclude' => ['device_types' => ['ap']]];

        $id = $this->postJson('/api/alert-policies', ['name' => 'All but APs', 'condition' => 'device_down', 'scope' => $scope])
            ->assertCreated()
            ->assertJsonPath('data.overrides_fleet_wide', null)
            ->assertJsonPath('data.scope.type', 'combination')
            ->json('data.id');

        $this->putJson("/api/alert-policies/{$id}", ['overrides_fleet_wide' => true])->assertOk()->assertJsonPath('data.overrides_fleet_wide', true);
        $this->assertTrue(AlertPolicy::find($id)->overrides_fleet_wide);
        $this->putJson("/api/alert-policies/{$id}", ['overrides_fleet_wide' => null])->assertOk()->assertJsonPath('data.overrides_fleet_wide', null);
        $this->assertNull(AlertPolicy::find($id)->overrides_fleet_wide);

        $this->putJson("/api/alert-policies/{$id}", ['overrides_fleet_wide' => 'sometimes'])
            ->assertStatus(422)->assertJsonValidationErrors('overrides_fleet_wide');
    }

    public function test_the_policy_list_counts_every_firing_alert(): void
    {
        $this->actingAsUser();
        $policy = AlertPolicy::factory()->create(['name' => 'Busy']);
        // More than the events list's 200 rows, plus some that aren't firing.
        foreach (range(1, 205) as $i) {
            AlertEvent::create(['alert_policy_id' => $policy->id, 'dedupe_key' => "device:{$i}", 'status' => 'firing', 'message' => 'down', 'fired_at' => now()]);
        }
        AlertEvent::create(['alert_policy_id' => $policy->id, 'dedupe_key' => 'device:999', 'status' => 'resolved', 'message' => 'down', 'fired_at' => now()]);

        $row = collect($this->getJson('/api/alert-policies')->assertOk()->json('data'))->firstWhere('name', 'Busy');
        $this->assertSame(205, $row['firing_count']);
    }
}
