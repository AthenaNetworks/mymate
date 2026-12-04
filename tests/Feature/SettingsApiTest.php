<?php

namespace Tests\Feature;

use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_index_returns_effective_tunables_defaulting_to_config(): void
    {
        $this->actingAsUser();

        $res = $this->getJson('/api/settings')->assertOk();

        $ping = collect($res->json('data'))->firstWhere('key', 'ping.interval');
        $this->assertNotNull($ping);
        $this->assertSame((int) config('mymate.ping.interval'), $ping['value']); // config default, no override
    }

    public function test_update_persists_overrides_read_back_by_the_repository(): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings', ['settings' => [['key' => 'ping.interval', 'value' => 9]]])->assertOk();

        $this->assertDatabaseHas('settings', ['key' => 'ping.interval']);
        $this->assertSame(9, app(Settings::class)->getInt('ping.interval', 5));
    }

    public function test_update_rejects_out_of_range_and_unknown_keys(): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings', ['settings' => [['key' => 'ping.interval', 'value' => 99999]]])
            ->assertStatus(422);
        $this->putJson('/api/settings', ['settings' => [['key' => 'bogus.key', 'value' => 1]]])
            ->assertStatus(422);
    }

    public function test_geo_backup_refresh_accepts_zero_for_off_but_not_below_thirty(): void
    {
        $this->actingAsUser();

        $put = fn (int $v) => $this->putJson('/api/settings', ['settings' => [['key' => 'geomap.refresh_interval', 'value' => $v]]]);

        $put(0)->assertOk();
        $this->assertSame(0, app(Settings::class)->getInt('geomap.refresh_interval', 180));

        $put(29)->assertStatus(422)->assertJsonPath('errors', fn ($e) => str_contains(json_encode($e), '0 (off)'));
        $put(3601)->assertStatus(422);

        $put(30)->assertOk();
        $this->assertSame(30, app(Settings::class)->getInt('geomap.refresh_interval', 180));
    }

    public function test_zero_stays_out_of_range_for_settings_without_an_off_value(): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings', ['settings' => [['key' => 'ping.interval', 'value' => 0]]])->assertStatus(422);
    }

    public function test_index_lists_the_geo_backup_refresh_last_with_its_hint_and_section(): void
    {
        $this->actingAsUser();
        config(['mymate.geomap.refresh_interval' => 180]);

        $data = $this->getJson('/api/settings')->assertOk()->json('data');
        $geo = end($data);

        $this->assertSame('geomap.refresh_interval', $geo['key']);
        $this->assertSame(180, $geo['value']);
        $this->assertTrue($geo['zero_off']);
        $this->assertStringStartsWith('0 turns it off.', $geo['hint']);
        // It's shown on its own Settings tab, not with the engine's cadence and retention.
        $this->assertSame('geomap', $geo['section']);
        $this->assertSame('engine', collect($data)->firstWhere('key', 'ping.interval')['section']);
        $this->assertFalse(collect($data)->firstWhere('key', 'ping.interval')['zero_off']);
        $this->assertNull(collect($data)->firstWhere('key', 'ping.interval')['hint']);
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/settings')->assertUnauthorized();
    }
}
