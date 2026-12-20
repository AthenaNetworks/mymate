<?php

namespace Tests\Feature;

use App\Enums\DeviceStatus;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\Device;
use App\Models\Map;
use App\Models\Outage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResetDeviceHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const CMD = 'mymate:devices:reset-history';

    private AlertPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->policy = AlertPolicy::factory()->create();
    }

    /** A down placeholder with an open and a closed outage, a firing and a resolved alert, and a reboot. */
    private function downDevice(array $attrs = []): Device
    {
        $d = Device::factory()->create(['status' => DeviceStatus::Down, 'monitored' => true, 'fail_streak' => 7, 'last_change' => now()->subDays(3)] + $attrs);
        Outage::factory()->create(['device_id' => $d->id, 'started_at' => now()->subDays(3), 'ended_at' => null]);
        Outage::factory()->create(['device_id' => $d->id, 'started_at' => now()->subDays(9), 'ended_at' => now()->subDays(8), 'duration_s' => 86400]);
        $this->alert("device:{$d->id}", 'firing');
        $this->alert("device:{$d->id}:if:3", 'resolved');
        DB::table('device_reboots')->insert(['device_id' => $d->id, 'booted_at' => now()->subDays(20), 'previous_uptime_s' => 1000, 'created_at' => now()]);

        return $d;
    }

    private function alert(string $key, string $status): void
    {
        AlertEvent::withoutEvents(fn () => AlertEvent::create([
            'alert_policy_id' => $this->policy->id,
            'dedupe_key' => $key,
            'status' => $status,
            'message' => "test {$key}",
            'fired_at' => now()->subDay(),
            'resolved_at' => $status === 'resolved' ? now() : null,
        ]));
    }

    private function counts(Device $d): array
    {
        return [
            'outages' => Outage::where('device_id', $d->id)->count(),
            'alerts' => AlertEvent::where('dedupe_key', "device:{$d->id}")->orWhere('dedupe_key', 'like', "device:{$d->id}:%")->count(),
            'reboots' => DB::table('device_reboots')->where('device_id', $d->id)->count(),
        ];
    }

    public function test_resets_status_and_deletes_all_outages_and_alerts_for_that_device_only(): void
    {
        // Ids picked so one is a prefix of the other: device:1 must not take device:12's alerts.
        $target = $this->downDevice(['id' => 1]);
        $other = $this->downDevice(['id' => 12]);

        $this->artisan(self::CMD, ['--device' => ['1'], '--force' => true])->assertSuccessful();

        $target->refresh();
        $this->assertSame(DeviceStatus::Unknown, $target->status);
        $this->assertSame(0, $target->fail_streak);
        $this->assertNull($target->last_change);
        $this->assertTrue($target->monitored);
        $this->assertSame(['outages' => 0, 'alerts' => 0, 'reboots' => 1], $this->counts($target));

        $this->assertSame(DeviceStatus::Down, $other->refresh()->status);
        $this->assertSame(['outages' => 2, 'alerts' => 2, 'reboots' => 1], $this->counts($other));
    }

    public function test_unmonitor_pauses_and_with_reboots_clears_reboot_history(): void
    {
        $d = $this->downDevice();

        $this->artisan(self::CMD, ['--device' => [$d->name], '--unmonitor' => true, '--with-reboots' => true, '--force' => true])
            ->doesntExpectOutputToContain('still monitored')
            ->assertSuccessful();

        $d->refresh();
        $this->assertFalse($d->monitored);
        $this->assertSame(DeviceStatus::Unknown, $d->status);
        $this->assertSame(['outages' => 0, 'alerts' => 0, 'reboots' => 0], $this->counts($d));
    }

    public function test_warns_when_devices_stay_monitored(): void
    {
        $d = $this->downDevice();

        $this->artisan(self::CMD, ['--device' => [(string) $d->id], '--force' => true])
            ->expectsOutputToContain('1 of these are still monitored')
            ->assertSuccessful();
    }

    public function test_dry_run_changes_nothing(): void
    {
        $d = $this->downDevice();

        $this->artisan(self::CMD, ['--device' => [(string) $d->id], '--unmonitor' => true, '--with-reboots' => true, '--dry-run' => true])
            ->expectsOutputToContain('Outages to delete: 2')
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $d->refresh();
        $this->assertSame(DeviceStatus::Down, $d->status);
        $this->assertTrue($d->monitored);
        $this->assertSame(['outages' => 2, 'alerts' => 2, 'reboots' => 1], $this->counts($d));
    }

    public function test_map_selection_with_and_without_submaps(): void
    {
        $parent = Map::factory()->create(['name' => 'New site']);
        $child = Map::factory()->create(['name' => 'New site cabinet', 'parent_map_id' => $parent->id]);
        $onParent = $this->downDevice();
        $onChild = $this->downDevice();
        $elsewhere = $this->downDevice();
        $parent->devices()->attach($onParent->id, ['x' => 0, 'y' => 0]);
        $child->devices()->attach($onChild->id, ['x' => 0, 'y' => 0]);

        $this->artisan(self::CMD, ['--map' => ['new site'], '--force' => true])->assertSuccessful();
        $this->assertSame(DeviceStatus::Unknown, $onParent->refresh()->status);
        $this->assertSame(DeviceStatus::Down, $onChild->refresh()->status);

        $this->artisan(self::CMD, ['--map' => [(string) $parent->id], '--include-submaps' => true, '--unmonitor' => true, '--force' => true])->assertSuccessful();
        $this->assertSame(DeviceStatus::Unknown, $onChild->refresh()->status);
        $this->assertFalse($onChild->monitored);
        $this->assertSame(['outages' => 0, 'alerts' => 0, 'reboots' => 1], $this->counts($onChild));

        $this->assertSame(DeviceStatus::Down, $elsewhere->refresh()->status);
        $this->assertSame(['outages' => 2, 'alerts' => 2, 'reboots' => 1], $this->counts($elsewhere));
    }

    public function test_needs_a_device_or_map_and_rejects_unknown_ones(): void
    {
        $d = $this->downDevice();

        $this->artisan(self::CMD, ['--force' => true])->expectsOutputToContain('never resets every device')->assertFailed();
        $this->artisan(self::CMD, ['--device' => ['no-such-device'], '--force' => true])->assertFailed();
        $this->artisan(self::CMD, ['--map' => ['no-such-map'], '--force' => true])->assertFailed();
        $this->artisan(self::CMD, ['--include-submaps' => true, '--force' => true])->assertFailed();

        $this->assertSame(DeviceStatus::Down, $d->refresh()->status);
        $this->assertSame(['outages' => 2, 'alerts' => 2, 'reboots' => 1], $this->counts($d));
    }

    public function test_declining_the_prompt_changes_nothing(): void
    {
        $d = $this->downDevice();

        $this->artisan(self::CMD, ['--device' => [(string) $d->id]])
            ->expectsConfirmation('Reset 1 device to unknown and delete 2 outages and 2 alert events?', 'no')
            ->expectsOutputToContain('Nothing changed')
            ->assertSuccessful();

        $this->assertSame(DeviceStatus::Down, $d->refresh()->status);
        $this->assertSame(2, $this->counts($d)['outages']);
    }
}
