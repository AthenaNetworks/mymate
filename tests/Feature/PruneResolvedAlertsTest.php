<?php

namespace Tests\Feature;

use App\Enums\AlertCondition;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\Device;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PruneResolvedAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const CMD = 'mymate:alerts:prune-resolved';

    private function event(AlertPolicy $policy, string $key, string $status = 'resolved', ?int $resolvedDaysAgo = 100): AlertEvent
    {
        $resolved = $resolvedDaysAgo !== null ? now()->subDays($resolvedDaysAgo) : null;

        // Inserted quietly: the model's hooks broadcast on fire/resolve, which these tests don't need.
        return AlertEvent::withoutEvents(fn () => AlertEvent::create([
            'alert_policy_id' => $policy->id,
            'dedupe_key' => $key,
            'status' => $status,
            'message' => "test {$key}",
            'fired_at' => now()->subDays(($resolvedDaysAgo ?? 0) + 1),
            'resolved_at' => $status === 'resolved' ? $resolved : null,
        ]));
    }

    private function remaining(): array
    {
        return AlertEvent::orderBy('id')->pluck('id')->all();
    }

    public function test_only_old_resolved_events_go(): void
    {
        config(['mymate.alerts.events_retention_days' => 30]);
        $p = AlertPolicy::factory()->create();
        $old = $this->event($p, 'device:1');
        $recent = $this->event($p, 'device:2', 'resolved', 5);
        $firing = $this->event($p, 'device:3', 'firing', null);
        $pending = $this->event($p, 'device:4', 'pending', null);
        $resolving = $this->event($p, 'device:5', 'resolving', null);

        $this->artisan(self::CMD, ['--force' => true])->assertSuccessful();

        $this->assertSame([$recent->id, $firing->id, $pending->id, $resolving->id], $this->remaining());
        $this->assertNotNull($old);
    }

    public function test_setting_of_zero_keeps_everything_and_filters_need_a_cutoff(): void
    {
        config(['mymate.alerts.events_retention_days' => 0]);
        $p = AlertPolicy::factory()->create();
        $this->event($p, 'device:1', 'resolved', 4000);

        $this->artisan(self::CMD, ['--force' => true])->expectsOutputToContain('Retention is off')->assertSuccessful();
        $this->artisan(self::CMD, ['--force' => true, '--alert-type' => ['device_down']])->assertFailed();

        $this->assertCount(1, $this->remaining());
    }

    public function test_alert_type_filter_and_an_invalid_type(): void
    {
        $down = AlertPolicy::factory()->create(['condition' => AlertCondition::DeviceDown]);
        $disc = AlertPolicy::factory()->create(['condition' => AlertCondition::NewDiscovery]);
        $a = $this->event($down, 'device:1');
        $b = $this->event($disc, 'discovery:1');

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true, '--alert-type' => ['printer_jam']])
            ->expectsOutputToContain('Use one of: device_down')
            ->assertFailed();

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true, '--alert-type' => ['NEW_DISCOVERY']])->assertSuccessful();

        $this->assertSame([$a->id], $this->remaining());
        $this->assertNotNull($b);
    }

    public function test_policy_filter_by_id_and_name_and_ambiguity(): void
    {
        $core = AlertPolicy::factory()->create(['name' => 'Core down']);
        $edge = AlertPolicy::factory()->create(['name' => 'Edge down']);
        $probe = AlertPolicy::factory()->create(['name' => 'Probe watch']);
        $this->event($core, 'device:1');
        $this->event($edge, 'device:2');
        $p = $this->event($probe, 'device:3');

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true, '--policy' => ['down']])
            ->expectsOutputToContain('matches several alert policies')
            ->assertFailed();

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true, '--policy' => ['core down', (string) $edge->id]])->assertSuccessful();

        $this->assertSame([$p->id], $this->remaining());
    }

    public function test_device_filter_matches_its_keys_only(): void
    {
        $d1 = Device::factory()->create(['name' => 'One']);
        $d12 = Device::factory()->create(['name' => 'Twelve']);
        $p = AlertPolicy::factory()->create();
        $own = $this->event($p, "device:{$d1->id}");
        $iface = $this->event($p, "device:{$d1->id}:iface:5");
        $other = $this->event($p, "device:{$d1->id}2"); // a different device whose id starts the same
        $twelve = $this->event($p, "device:{$d12->id}");
        $agent = $this->event($p, "agent:{$d1->id}");

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true, '--device' => [(string) $d1->id]])->assertSuccessful();

        $this->assertSame([$other->id, $twelve->id, $agent->id], $this->remaining());
        $this->assertNotNull($own);
        $this->assertNotNull($iface);
    }

    public function test_dry_run_and_confirmation(): void
    {
        $this->freezeTime();
        $p = AlertPolicy::factory()->create(['name' => 'Down watch', 'condition' => AlertCondition::DeviceDown]);
        $this->event($p, 'device:1');

        $this->artisan(self::CMD, ['--days' => 30, '--dry-run' => true])
            ->expectsOutputToContain('Would delete: 1 resolved alert events')
            ->expectsOutputToContain('Down watch')
            ->assertSuccessful();
        $this->assertCount(1, $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30])
            ->expectsConfirmation('Delete 1 resolved alert events that resolved before '.now()->subDays(30)->toDateTimeString().'? (filters: none)', 'no')
            ->assertSuccessful();
        $this->assertCount(1, $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true])
            ->expectsOutputToContain('Deleted 1 resolved alert events')
            ->assertSuccessful();
        $this->assertCount(0, $this->remaining());
    }

    public function test_help_lists_the_alert_types(): void
    {
        $definition = $this->app->make(Kernel::class)->all()[self::CMD]->getDefinition();

        $this->assertStringContainsString('device_down, high_util', $definition->getOption('alert-type')->getDescription());
        $this->assertStringContainsString('never matches them', $definition->getOption('device')->getDescription());
    }
}
