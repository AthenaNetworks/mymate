<?php

namespace Tests\Feature;

use App\Models\Map;
use App\Models\MapShare;
use App\Models\Setting;
use App\Models\User;
use App\Support\MapTilesSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The default look of the Geo map tiles for everyone (Settings > Geo map > Map tiles): the
 * MYMATE_MAP_TILES environment default, an admin's override on top, and both map configs (the
 * app's and a geo wallboard's) carrying the result. A browser's own pick never reaches the server.
 */
class MapTilesSettingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mymate.map.tile_url' => 'https://tile.example/{z}/{x}/{y}.png']);
    }

    public function test_the_environment_default_applies_until_an_admin_overrides_it(): void
    {
        $this->actingAsUser();
        config(['mymate.map.tiles' => 'dark']);

        $this->getJson('/api/settings/map-tiles')->assertOk()->assertExactJson(['data' => [
            'tiles' => 'dark', 'environment_default' => 'dark', 'overridden' => false,
        ]]);
        $this->getJson('/api/map-config')->assertOk()->assertJsonPath('data.tiles', 'dark');
    }

    public function test_an_unrecognised_environment_value_is_auto(): void
    {
        $this->actingAsUser();

        foreach ([' Light ', 'sepia', '', null] as $env) {
            config(['mymate.map.tiles' => $env]);
            $expected = $env === ' Light ' ? 'light' : 'auto';
            $this->getJson('/api/settings/map-tiles')->assertOk()
                ->assertJsonPath('data.environment_default', $expected)
                ->assertJsonPath('data.tiles', $expected);
        }
    }

    public function test_an_admin_sets_the_default_for_everyone_and_can_go_back_to_the_environment(): void
    {
        $this->actingAsUser();
        config(['mymate.map.tiles' => 'auto']);

        $this->putJson('/api/settings/map-tiles', ['tiles' => 'light'])->assertOk()->assertExactJson(['data' => [
            'tiles' => 'light', 'environment_default' => 'auto', 'overridden' => true,
        ]]);
        $this->assertSame('light', Setting::where('key', MapTilesSettings::KEY)->value('value'));
        $this->getJson('/api/map-config')->assertOk()->assertJsonPath('data.tiles', 'light');

        // Choosing the environment's own value still counts as a choice: it stays if the env changes.
        $this->putJson('/api/settings/map-tiles', ['tiles' => 'auto'])->assertOk()->assertJsonPath('data.overridden', true);

        $this->putJson('/api/settings/map-tiles', ['tiles' => null])->assertOk()->assertExactJson(['data' => [
            'tiles' => 'auto', 'environment_default' => 'auto', 'overridden' => false,
        ]]);
        $this->assertFalse(Setting::where('key', MapTilesSettings::KEY)->exists());
    }

    public function test_a_bad_value_is_refused_and_changes_nothing(): void
    {
        $this->actingAsUser();
        app(MapTilesSettings::class)->set('dark');

        foreach ([['tiles' => 'sepia'], ['tiles' => 1], []] as $body) {
            $this->putJson('/api/settings/map-tiles', $body)->assertUnprocessable()->assertJsonValidationErrors('tiles');
        }
        $this->assertSame('dark', app(MapTilesSettings::class)->current());
    }

    public function test_a_stale_saved_value_falls_back_to_the_environment(): void
    {
        $this->actingAsUser();
        config(['mymate.map.tiles' => 'light']);
        Setting::create(['key' => MapTilesSettings::KEY, 'value' => 'sepia', 'type' => 'string']);

        $this->getJson('/api/settings/map-tiles')->assertOk()
            ->assertJsonPath('data.tiles', 'light')
            ->assertJsonPath('data.overridden', false);
    }

    public function test_only_an_admin_can_read_or_change_it(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->getJson('/api/settings/map-tiles')->assertForbidden();
        $this->putJson('/api/settings/map-tiles', ['tiles' => 'dark'])->assertForbidden();
        $this->assertFalse(Setting::where('key', MapTilesSettings::KEY)->exists());

        // Everyone signed in still gets the default with the map config.
        $this->getJson('/api/map-config')->assertOk()->assertJsonPath('data.tiles', 'auto');
    }

    public function test_a_geo_wallboard_gets_the_default_too(): void
    {
        app(MapTilesSettings::class)->set('dark');
        $map = Map::factory()->create();
        $share = MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => true, 'view' => 'geo']);

        $this->getJson("/api/public/wall/{$share->token}/map-config")->assertOk()->assertJsonPath('data.tiles', 'dark');
    }
}
