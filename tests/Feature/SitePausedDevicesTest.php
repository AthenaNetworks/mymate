<?php

namespace Tests\Feature;

use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Paused devices on the Sites pages: flagged, and never counted as down. */
class SitePausedDevicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_sites_list_counts_paused_devices_apart_from_down(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create(['name' => 'Thornhill']);
        Device::factory()->create(['site_id' => $site->id, 'status' => DeviceStatus::Up]);
        Device::factory()->create(['site_id' => $site->id, 'status' => DeviceStatus::Down]);
        Device::factory()->create(['site_id' => $site->id, 'status' => DeviceStatus::Down, 'monitored' => false]);

        $this->getJson('/api/sites')->assertOk()
            ->assertJsonPath('data.0.device_count', 3)
            ->assertJsonPath('data.0.devices_down', 1)
            ->assertJsonPath('data.0.devices_paused', 1);
    }

    public function test_a_demo_install_counts_nothing_as_paused(): void
    {
        $this->actingAsUser();
        config(['mymate.demo.enabled' => true]);
        $site = Site::factory()->create(['name' => 'Demo']);
        Device::factory()->create(['site_id' => $site->id, 'status' => DeviceStatus::Down, 'monitored' => false]);

        $res = $this->getJson('/api/sites')->assertOk()->assertJsonPath('data.0.devices_down', 1);
        $this->assertArrayNotHasKey('devices_paused', $res->json('data.0'));
        $this->getJson("/api/sites/{$site->id}/devices")->assertOk()->assertJsonPath('data.0.paused', false);
    }

    public function test_a_sites_devices_and_the_unsited_list_flag_paused_devices(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create(['name' => 'Thornhill']);
        $here = Device::factory()->create(['site_id' => $site->id, 'monitored' => false]);
        $nowhere = Device::factory()->create(['site_id' => null, 'monitored' => false, 'device_type' => DeviceType::Switch]);

        $row = $this->getJson("/api/sites/{$site->id}/devices")->assertOk()->json('data.0');
        $this->assertSame($here->id, $row['id']);
        $this->assertTrue($row['paused']);
        $this->assertNotNull($row['paused_at']);

        $rows = collect($this->getJson('/api/sites/unsited')->assertOk()->json('data'))->keyBy('id');
        $this->assertTrue($rows[$nowhere->id]['paused']);
    }

    public function test_a_suggestion_does_not_count_a_paused_device_as_down(): void
    {
        $this->actingAsUser();
        $router = Device::factory()->create(['name' => 'Bldg2 LAN', 'device_type' => DeviceType::Router, 'mgmt_ip' => '10.17.1.1']);
        Device::factory()->create(['device_type' => DeviceType::Switch, 'mgmt_ip' => '10.17.0.71', 'parent_device_id' => $router->id, 'status' => DeviceStatus::Down]);
        Device::factory()->create(['device_type' => DeviceType::Ap, 'mgmt_ip' => '10.17.0.81', 'parent_device_id' => $router->id, 'status' => DeviceStatus::Down, 'monitored' => false]);

        $s = collect($this->getJson('/api/site-suggestions')->assertOk()->json('data'))->firstWhere('key', "router:{$router->id}");
        $this->assertSame(1, $s['devices_down']);
        $this->assertSame(1, collect($s['devices'])->where('paused', true)->count());
    }
}
