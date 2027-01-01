<?php

namespace Tests\Feature;

use App\Enums\DeviceStatus;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\MapShare;
use App\Models\User;
use App\Support\PausedDeviceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Paused devices (polling off): when they were paused, how they're flagged, and where they show. */
class PausedDevicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_pausing_stamps_paused_at_and_resuming_clears_it(): void
    {
        $this->actingAsUser();
        Carbon::setTestNow('2026-11-04 09:30:00');
        $device = Device::factory()->create(['status' => DeviceStatus::Down]);
        $this->assertNull($device->paused_at);

        $this->patchJson("/api/devices/{$device->id}", ['monitored' => false])->assertOk()
            ->assertJsonPath('data.paused', true)
            ->assertJsonPath('data.status', 'down');
        $this->assertSame('2026-11-04 09:30:00', $device->fresh()->paused_at->format('Y-m-d H:i:s'));

        // An unrelated edit while paused keeps the original date.
        Carbon::setTestNow('2026-11-20 10:00:00');
        $this->patchJson("/api/devices/{$device->id}", ['name' => 'Renamed'])->assertOk();
        $this->assertSame('2026-11-04', $device->fresh()->paused_at->format('Y-m-d'));

        $this->patchJson("/api/devices/{$device->id}", ['monitored' => true])->assertOk()
            ->assertJsonPath('data.paused', false)
            ->assertJsonPath('data.paused_at', null);
        Carbon::setTestNow();
    }

    public function test_the_bulk_edit_stamps_paused_at_too(): void
    {
        $this->actingAsUser();
        $a = Device::factory()->create();
        $b = Device::factory()->create();

        $this->patchJson('/api/devices/bulk', ['device_ids' => [$a->id, $b->id], 'changes' => ['monitored' => false]])->assertOk();

        $this->assertNotNull($a->fresh()->paused_at);
        $this->assertNotNull($b->fresh()->paused_at);
    }

    public function test_the_device_list_flags_paused_devices_in_both_shapes(): void
    {
        $this->actingAsUser();
        $live = Device::factory()->create();
        $paused = Device::factory()->create(['monitored' => false]);

        foreach (['full', 'summary'] as $fields) {
            $rows = collect($this->getJson("/api/devices?fields={$fields}&per_page=50")->assertOk()->json('data'))->keyBy('id');
            $this->assertFalse($rows[$live->id]['paused'], $fields);
            $this->assertTrue($rows[$paused->id]['paused'], $fields);
            $this->assertNotNull($rows[$paused->id]['paused_at'], $fields);
        }
    }

    public function test_a_demo_install_does_not_draw_its_unmonitored_devices_as_paused(): void
    {
        $this->actingAsUser();
        config(['mymate.demo.enabled' => true]);
        $device = Device::factory()->create(['monitored' => false]);

        $this->getJson("/api/devices/{$device->id}")->assertOk()->assertJsonPath('data.paused', false);
    }

    public function test_the_geo_map_leaves_paused_devices_off_unless_an_admin_shows_them(): void
    {
        $this->actingAsUser();
        $live = Device::factory()->create(['latitude' => 1.0, 'longitude' => 2.0]);
        $paused = Device::factory()->create(['monitored' => false, 'latitude' => 1.5, 'longitude' => 2.5]);

        $ids = collect($this->getJson('/api/geo/devices')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($live->id, $ids);
        $this->assertNotContains($paused->id, $ids);

        $this->putJson('/api/settings/paused-devices', ['geo_map' => true])->assertOk()
            ->assertJsonPath('data.geo_map', true)
            ->assertJsonPath('data.wallboards', true);

        $rows = collect($this->getJson('/api/geo/devices')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($rows[$paused->id]['paused']);
        $this->assertNotNull($rows[$paused->id]['paused_at']);
        $this->assertFalse($rows[$live->id]['paused']);
    }

    public function test_wallboards_show_paused_devices_flagged_unless_an_admin_hides_them(): void
    {
        $map = Map::factory()->create();
        $share = MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => true]);
        $live = Device::factory()->create();
        $paused = Device::factory()->create(['monitored' => false, 'status' => DeviceStatus::Down]);
        foreach ([$live, $paused] as $d) {
            DeviceMapPosition::create(['device_id' => $d->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        }

        $rows = collect($this->getJson("/api/public/wall/{$share->token}/devices")->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($rows[$paused->id]['paused']);
        $this->assertFalse($rows[$live->id]['paused']);

        app(PausedDeviceSettings::class)->update(['wallboards' => false]);

        $ids = collect($this->getJson("/api/public/wall/{$share->token}/devices")->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$live->id], $ids->all());
    }

    public function test_the_setting_is_admin_only_and_validated(): void
    {
        $this->actingAsUser();
        $this->getJson('/api/settings/paused-devices')->assertOk()
            ->assertJsonPath('data', ['geo_map' => false, 'wallboards' => true]);
        $this->putJson('/api/settings/paused-devices', ['wallboards' => 'sometimes'])->assertStatus(422)
            ->assertJsonValidationErrors('wallboards');

        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->getJson('/api/settings/paused-devices')->assertForbidden();
        $this->putJson('/api/settings/paused-devices', ['geo_map' => true])->assertForbidden();
        $this->assertFalse(app(PausedDeviceSettings::class)->showOnGeoMap());
    }
}
