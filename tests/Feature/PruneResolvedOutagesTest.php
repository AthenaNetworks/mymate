<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Map;
use App\Models\Outage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger as Monolog;
use Tests\TestCase;

class PruneResolvedOutagesTest extends TestCase
{
    use RefreshDatabase;

    private const CMD = 'mymate:outages:prune-resolved';

    /** A resolved outage that ended $daysAgo days ago and lasted $seconds. */
    private function resolved(Device $device, int $daysAgo, int $seconds = 120, ?string $cause = 'unreachable'): Outage
    {
        $ended = now()->subDays($daysAgo);

        return Outage::factory()->create([
            'device_id' => $device->id,
            'started_at' => $ended->copy()->subSeconds($seconds),
            'ended_at' => $ended,
            'duration_s' => $seconds,
            'cause' => $cause,
        ]);
    }

    private function remaining(): array
    {
        return Outage::orderBy('id')->pluck('id')->all();
    }

    public function test_deletes_resolved_outages_past_the_setting_and_keeps_newer_and_open_ones(): void
    {
        config(['mymate.outages.retention_days' => 30]);
        $d = Device::factory()->create();
        $old = $this->resolved($d, 40);
        $older = $this->resolved($d, 50);
        $recent = $this->resolved($d, 10);
        $open = Outage::factory()->create(['device_id' => $d->id, 'started_at' => now()->subDays(60), 'ended_at' => null]);

        $this->artisan(self::CMD, ['--force' => true])->assertSuccessful();

        $this->assertSame([$recent->id, $open->id], $this->remaining());
        $this->assertNotContains($old->id, $this->remaining());
        $this->assertNotContains($older->id, $this->remaining());
    }

    public function test_setting_of_zero_keeps_everything(): void
    {
        config(['mymate.outages.retention_days' => 0]);
        $d = Device::factory()->create();
        $this->resolved($d, 4000);

        $this->artisan(self::CMD, ['--force' => true])
            ->expectsOutputToContain('Retention is off')
            ->assertSuccessful();

        $this->assertCount(1, $this->remaining());
    }

    public function test_a_filtered_run_needs_a_cutoff_when_retention_is_off(): void
    {
        config(['mymate.outages.retention_days' => 0]);
        $d = Device::factory()->create();
        $this->resolved($d, 400);

        $this->artisan(self::CMD, ['--device' => [(string) $d->id], '--force' => true])
            ->expectsOutputToContain('needs --days or --before')
            ->assertFailed();

        $this->assertCount(1, $this->remaining());
    }

    public function test_days_and_before_agree_and_both_together_are_refused(): void
    {
        $d = Device::factory()->create();
        $this->resolved($d, 1); // the latest, kept
        $a = $this->resolved($d, 20);
        $b = $this->resolved($d, 5);

        $this->artisan(self::CMD, ['--days' => 10, '--before' => now()->toDateString(), '--force' => true])
            ->expectsOutputToContain('not both')
            ->assertFailed();

        $this->artisan(self::CMD, ['--before' => now()->subDays(10)->toDateString(), '--force' => true])->assertSuccessful();
        $this->assertNotContains($a->id, $this->remaining());
        $this->assertContains($b->id, $this->remaining());

        $this->artisan(self::CMD, ['--days' => 3, '--force' => true])->assertSuccessful();
        $this->assertNotContains($b->id, $this->remaining());
    }

    public function test_bad_days_and_before_values_are_refused(): void
    {
        $this->artisan(self::CMD, ['--days' => 0, '--force' => true])->assertFailed();
        $this->artisan(self::CMD, ['--days' => 'ten', '--force' => true])->assertFailed();
        $this->artisan(self::CMD, ['--before' => '2025-13-01', '--force' => true])->assertFailed();
        $this->artisan(self::CMD, ['--before' => now()->addDays(2)->toDateString(), '--force' => true])
            ->expectsOutputToContain('future')
            ->assertFailed();
    }

    public function test_keep_latest_keeps_each_devices_true_latest_outage(): void
    {
        $a = Device::factory()->create();
        $b = Device::factory()->create();
        $aOld = $this->resolved($a, 300, 30);
        $aLatest = $this->resolved($a, 200, 30);
        $bLatest = $this->resolved($b, 250, 7200); // long: not matched by --shorter-than below
        $bBlip = $this->resolved($b, 260, 30);

        // Default 1: each device's latest stays, even when it doesn't match the filters.
        $this->artisan(self::CMD, ['--days' => 100, '--shorter-than' => '60s', '--force' => true])->assertSuccessful();

        $this->assertSame([$aLatest->id, $bLatest->id], $this->remaining());
        $this->assertNotContains($aOld->id, $this->remaining());
        $this->assertNotContains($bBlip->id, $this->remaining());
    }

    public function test_keep_latest_n_and_zero(): void
    {
        $d = Device::factory()->create();
        foreach ([400, 300, 200, 100] as $days) {
            $this->resolved($d, $days);
        }

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 2, '--force' => true])->assertSuccessful();
        $this->assertCount(2, $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true])->assertSuccessful();
        $this->assertCount(0, $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 'x', '--force' => true])->assertFailed();
    }

    public function test_open_outages_do_not_count_as_the_latest(): void
    {
        $d = Device::factory()->create();
        $resolved = $this->resolved($d, 100);
        Outage::factory()->create(['device_id' => $d->id, 'started_at' => now()->subMinute(), 'ended_at' => null]);

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true])->assertSuccessful();

        $this->assertContains($resolved->id, $this->remaining()); // still the latest resolved one
    }

    public function test_device_filter_by_id_ip_and_name(): void
    {
        $a = Device::factory()->create(['name' => 'Copier North', 'mgmt_ip' => '10.9.0.1']);
        $b = Device::factory()->create(['name' => 'Core router', 'mgmt_ip' => '10.9.0.2']);
        $c = Device::factory()->create(['name' => 'Edge switch', 'mgmt_ip' => '10.9.0.3']);
        $aOut = $this->resolved($a, 100);
        $bOut = $this->resolved($b, 100);
        $cOut = $this->resolved($c, 100);

        $this->artisan(self::CMD, [
            '--days' => 30, '--keep-latest' => 0, '--force' => true,
            '--device' => ['copier north', '10.9.0.2'],
        ])->assertSuccessful();

        $this->assertSame([$cOut->id], $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--device' => [(string) $c->id]])->assertSuccessful();
        $this->assertSame([], $this->remaining());
        $this->assertNotNull($aOut);
        $this->assertNotNull($bOut);
    }

    public function test_an_ambiguous_or_unknown_device_is_refused(): void
    {
        Device::factory()->create(['name' => 'Copier A']);
        Device::factory()->create(['name' => 'Copier B']);
        $d = Device::factory()->create(['name' => 'Router']);
        $this->resolved($d, 100);

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true, '--device' => ['copier']])
            ->expectsOutputToContain('matches several devices')
            ->assertFailed();
        $this->artisan(self::CMD, ['--days' => 30, '--force' => true, '--device' => ['nothing-like-this']])
            ->assertFailed();

        $this->assertCount(1, $this->remaining());
    }

    public function test_device_type_filter_any_case_and_an_invalid_type(): void
    {
        $ap = Device::factory()->create(['device_type' => DeviceType::Ap]);
        $sw = Device::factory()->create(['device_type' => DeviceType::Switch]);
        $rt = Device::factory()->create(['device_type' => DeviceType::Router]);
        $this->resolved($ap, 100);
        $this->resolved($sw, 100);
        $rtOut = $this->resolved($rt, 100);

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--device-type' => ['copier']])
            ->expectsOutputToContain('Use one of: router, switch')
            ->assertFailed();

        // Repeats OR together.
        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--device-type' => ['AP', 'switch']])
            ->assertSuccessful();

        $this->assertSame([$rtOut->id], $this->remaining());
    }

    public function test_map_filter_with_and_without_submaps(): void
    {
        $parent = Map::factory()->create(['name' => 'Tower 7']);
        $child = Map::factory()->create(['name' => 'Tower 7 north', 'parent_map_id' => $parent->id]);
        $onParent = Device::factory()->create();
        $onChild = Device::factory()->create();
        $elsewhere = Device::factory()->create();
        $parent->devices()->attach($onParent->id, ['x' => 0, 'y' => 0]);
        $child->devices()->attach($onChild->id, ['x' => 0, 'y' => 0]);
        $p = $this->resolved($onParent, 100);
        $c = $this->resolved($onChild, 100);
        $e = $this->resolved($elsewhere, 100);

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--map' => ['tower 7']])->assertSuccessful();
        $this->assertSame([$c->id, $e->id], $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--map' => [(string) $parent->id], '--include-submaps' => true])->assertSuccessful();
        $this->assertSame([$e->id], $this->remaining());
        $this->assertNotNull($p);
    }

    public function test_include_submaps_without_map_is_refused(): void
    {
        $this->artisan(self::CMD, ['--days' => 30, '--force' => true, '--include-submaps' => true])->assertFailed();
    }

    public function test_shorter_than_parses_units(): void
    {
        $d = Device::factory()->create();
        $s30 = $this->resolved($d, 100, 30);
        $m4 = $this->resolved($d, 100, 240);
        $h2 = $this->resolved($d, 100, 7200);

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--shorter-than' => '60s'])->assertSuccessful();
        $this->assertSame([$m4->id, $h2->id], $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--shorter-than' => '5m'])->assertSuccessful();
        $this->assertSame([$h2->id], $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--shorter-than' => '1h'])->assertSuccessful();
        $this->assertSame([$h2->id], $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true, '--shorter-than' => 'soon'])->assertFailed();
        $this->assertNotNull($s30);
    }

    public function test_cause_is_case_insensitive_and_none_matches_no_cause(): void
    {
        $d = Device::factory()->create();
        $service = $this->resolved($d, 100, 60, 'Service');
        $none = $this->resolved($d, 100, 60, null);
        $native = $this->resolved($d, 100, 60, 'unreachable');

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--cause' => ['service']])->assertSuccessful();
        $this->assertSame([$none->id, $native->id], $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true, '--cause' => ['NONE']])->assertSuccessful();
        $this->assertSame([$native->id], $this->remaining());
        $this->assertNotNull($service);
    }

    public function test_filters_and_together(): void
    {
        $map = Map::factory()->create(['name' => 'North']);
        $apOnMap = Device::factory()->create(['device_type' => DeviceType::Ap]);
        $apOff = Device::factory()->create(['device_type' => DeviceType::Ap]);
        $swOnMap = Device::factory()->create(['device_type' => DeviceType::Switch]);
        $map->devices()->attach([$apOnMap->id => ['x' => 0, 'y' => 0], $swOnMap->id => ['x' => 0, 'y' => 0]]);
        $hit = $this->resolved($apOnMap, 100, 30);
        $long = $this->resolved($apOnMap, 100, 600);
        $off = $this->resolved($apOff, 100, 30);
        $sw = $this->resolved($swOnMap, 100, 30);

        $this->artisan(self::CMD, [
            '--days' => 30, '--keep-latest' => 0, '--force' => true,
            '--device-type' => ['ap'], '--map' => ['North'], '--shorter-than' => '60',
        ])->assertSuccessful();

        $this->assertSame([$long->id, $off->id, $sw->id], $this->remaining());
        $this->assertNotNull($hit);
    }

    public function test_dry_run_reports_and_deletes_nothing(): void
    {
        $d = Device::factory()->create(['name' => 'Big copier', 'device_type' => DeviceType::Unknown]);
        $this->resolved($d, 100);
        $this->resolved($d, 90);
        $this->resolved($d, 1);

        $this->artisan(self::CMD, ['--days' => 30, '--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('Would delete: 2 resolved outages')
            ->expectsOutputToContain('Big copier')
            ->assertSuccessful();

        $this->assertCount(3, $this->remaining());
    }

    public function test_declining_the_prompt_deletes_nothing_and_force_skips_it(): void
    {
        $this->freezeTime();
        $d = Device::factory()->create();
        $this->resolved($d, 100);
        $this->resolved($d, 1);

        $this->artisan(self::CMD, ['--days' => 30])
            ->expectsConfirmation('Delete 1 resolved outages that ended before '.now()->subDays(30)->toDateTimeString().'? (filters: keep latest: 1 per device)', 'no')
            ->expectsOutput('Nothing deleted.')
            ->assertSuccessful();
        $this->assertCount(2, $this->remaining());

        $this->artisan(self::CMD, ['--days' => 30, '--force' => true])->assertSuccessful();
        $this->assertCount(1, $this->remaining());
    }

    public function test_warns_when_the_cutoff_is_newer_than_map_playback(): void
    {
        config(['mymate.history.rollup_1h_days' => 400]);
        $d = Device::factory()->create();
        $this->resolved($d, 100);

        $this->artisan(self::CMD, ['--days' => 30, '--dry-run' => true])
            ->expectsOutputToContain('Map playback keeps 400 days')
            ->assertSuccessful();

        $this->artisan(self::CMD, ['--days' => 500, '--dry-run' => true])
            ->doesntExpectOutputToContain('Map playback')
            ->assertSuccessful();
    }

    public function test_batches_across_more_rows_than_one_batch(): void
    {
        $d = Device::factory()->create();
        $ended = now()->subDays(100);
        $rows = [];
        for ($i = 0; $i < 5003; $i++) {
            $rows[] = ['device_id' => $d->id, 'started_at' => $ended, 'ended_at' => $ended, 'duration_s' => 1, 'cause' => 'unreachable', 'created_at' => $ended, 'updated_at' => $ended];
        }
        foreach (array_chunk($rows, 1000) as $chunk) {
            Outage::insert($chunk);
        }

        $this->artisan(self::CMD, ['--days' => 30, '--keep-latest' => 0, '--force' => true])
            ->expectsOutputToContain('Deleted 5,003 resolved outages')
            ->assertSuccessful();

        $this->assertSame(0, Outage::count());
    }

    public function test_the_summary_is_logged(): void
    {
        $handler = new TestHandler;
        Log::extend('mymate_capture', fn () => new Monolog('mymate', [$handler]));
        config(['logging.channels.mymate_capture' => ['driver' => 'mymate_capture'], 'mymate.log_channel' => 'mymate_capture']);
        $d = Device::factory()->create(['name' => 'Copier']);
        $this->resolved($d, 100);
        $this->resolved($d, 90);

        $this->artisan(self::CMD, ['--days' => 30, '--device' => ['Copier'], '--force' => true])->assertSuccessful();

        $this->assertTrue($handler->hasInfoThatPasses(fn ($r) => str_contains($r['message'], 'mymate:outages:prune-resolved: Deleted 1 resolved outages')
            && $r['context']['deleted'] === 1
            && str_contains($r['context']['filters'], 'device: Copier')
            && $r['context']['kept_latest'] === 1));
    }

    public function test_help_lists_the_device_types(): void
    {
        $definition = $this->app->make(Kernel::class)->all()[self::CMD]->getDefinition();

        $this->assertStringContainsString('router, switch, ap, server, internet, unknown', $definition->getOption('device-type')->getDescription());
        $this->assertStringContainsString('"none" matches no cause', $definition->getOption('cause')->getDescription());
    }

    public function test_both_prunes_are_scheduled_daily_with_force(): void
    {
        $this->app->make(Kernel::class)->bootstrap(); // loads routes/console.php
        $commands = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command)->filter()->implode("\n");

        $this->assertStringContainsString('mymate:outages:prune-resolved --force', $commands);
        $this->assertStringContainsString('mymate:alerts:prune-resolved --force', $commands);
    }
}
