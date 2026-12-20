<?php

namespace Tests\Feature;

use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RetentionSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_shows_both_settings_read_only(): void
    {
        $this->actingAsUser();
        config(['mymate.outages.retention_days' => 0, 'mymate.alerts.events_retention_days' => 365]);

        $this->getJson('/api/settings/retention')
            ->assertOk()
            ->assertJsonPath('data.0.key', 'outages.retention_days')
            ->assertJsonPath('data.0.env', 'MYMATE_OUTAGES_RETENTION_DAYS')
            ->assertJsonPath('data.0.value', 0)
            ->assertJsonPath('data.0.warning', null)
            ->assertJsonPath('data.1.env', 'MYMATE_ALERT_EVENTS_RETENTION_DAYS')
            ->assertJsonPath('data.1.value', 365);

        // No way to change them from the app.
        $this->putJson('/api/settings/retention', ['value' => 1])->assertStatus(405);
    }

    public function test_warns_when_outage_retention_is_shorter_than_playback(): void
    {
        $this->actingAsUser();
        config(['mymate.outages.retention_days' => 90, 'mymate.history.rollup_1h_days' => 400]);

        $this->getJson('/api/settings/retention')
            ->assertOk()
            ->assertJsonPath('data.0.value', 90);
        $this->assertStringContainsString('Map playback keeps 400 days', $this->getJson('/api/settings/retention')->json('data.0.warning'));

        // Follows the hourly rollup retention as edited in Settings > Engine.
        Setting::create(['key' => 'history.rollup_1h_days', 'value' => 60]);
        $this->getJson('/api/settings/retention')->assertJsonPath('data.0.warning', null);
    }

    public function test_the_retention_settings_are_parsed_from_the_environment(): void
    {
        foreach (['MYMATE_OUTAGES_RETENTION_DAYS' => '-5', 'MYMATE_ALERT_EVENTS_RETENTION_DAYS' => '30'] as $k => $v) {
            $_ENV[$k] = $_SERVER[$k] = $v;
        }
        try {
            $config = require config_path('mymate.php');
        } finally {
            foreach (['MYMATE_OUTAGES_RETENTION_DAYS', 'MYMATE_ALERT_EVENTS_RETENTION_DAYS'] as $k) {
                unset($_ENV[$k], $_SERVER[$k]);
            }
        }

        $this->assertSame(0, $config['outages']['retention_days']); // never negative
        $this->assertSame(30, $config['alerts']['events_retention_days']);
    }
}
