<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Paused devices on the map report, the Availability page and the Outages page: measured up to
 * the pause, never down now, and an outage open when it was paused stops counting there.
 */
class PausedAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Map $map;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-09-26 12:00:00', 'UTC'));
        $this->map = Map::factory()->create(['name' => 'Head office']);
    }

    private function device(string $name, ?string $pausedAt = null): Device
    {
        $d = Device::factory()->create(['name' => $name, 'monitored' => true]);
        $d->forceFill(['created_at' => Carbon::parse('2026-09-01 00:00:00', 'UTC')])->saveQuietly();
        DeviceMapPosition::create(['device_id' => $d->id, 'map_id' => $this->map->id, 'x' => 0, 'y' => 0]);
        if ($pausedAt !== null) {
            $d->forceFill(['monitored' => false, 'paused_at' => Carbon::parse($pausedAt, 'UTC')])->saveQuietly();
        }

        return $d;
    }

    private function outage(Device $d, string $start, ?string $end = null): Outage
    {
        $s = Carbon::parse($start, 'UTC');
        $e = $end !== null ? Carbon::parse($end, 'UTC') : null;

        return Outage::factory()->create([
            'device_id' => $d->id, 'started_at' => $s, 'ended_at' => $e,
            'duration_s' => $e !== null ? (int) $s->diffInSeconds($e) : null,
        ]);
    }

    /** A site that went down at 10:00 and was paused at 11:00, still down; a healthy neighbour. */
    private function pausedWhileDown(): array
    {
        $paused = $this->device('site-router', '2026-09-26 11:00:00');
        $ok = $this->device('core-sw');
        $this->outage($paused, '2026-09-26 10:00:00');

        return [$paused, $ok];
    }

    public function test_the_map_report_measures_a_paused_device_up_to_the_pause(): void
    {
        $this->actingAsUser();
        [$paused] = $this->pausedWhileDown();

        $data = $this->getJson("/api/maps/{$this->map->id}/availability?range=24h")->assertOk()->json('data');
        $row = collect($data['devices'])->firstWhere('id', $paused->id);

        $this->assertTrue($row['paused']);
        $this->assertSame('2026-09-26T11:00:00Z', $row['paused_at']);
        $this->assertFalse($row['down_now']);
        $this->assertSame(3600, $row['down_s']); // 10:00 to the pause, not to now
        // measured from 12:00 yesterday to the pause: 23h, one of them down
        $this->assertEqualsWithDelta(100 * 22 / 23, $row['uptime_pct'], 0.01);
        $this->assertCount(1, $row['outages']);
        $this->assertTrue($row['outages'][0]['until_paused']);
        $this->assertSame(3600, $row['outages'][0]['duration_s']);

        $this->assertSame(0, $data['summary']['down_now']);
        $this->assertSame(1, $data['summary']['paused']);
    }

    public function test_a_device_paused_before_the_range_or_without_a_pause_time_is_not_measured(): void
    {
        $this->actingAsUser();
        $old = $this->device('old', '2026-09-20 00:00:00');
        $unknown = $this->device('unknown');
        $unknown->forceFill(['monitored' => false, 'paused_at' => null])->saveQuietly();
        $this->outage($old, '2026-09-19 00:00:00');
        $this->outage($unknown, '2026-09-26 09:00:00');

        $data = $this->getJson("/api/maps/{$this->map->id}/availability?range=24h")->assertOk()->json('data');
        foreach ([$old, $unknown] as $d) {
            $row = collect($data['devices'])->firstWhere('id', $d->id);
            $this->assertTrue($row['paused']);
            $this->assertNull($row['uptime_pct']);
            $this->assertFalse($row['down_now']);
        }
        $this->assertSame(0, $data['summary']['down_now']);
    }

    public function test_the_availability_page_does_not_count_a_paused_device_as_down_now(): void
    {
        $this->actingAsUser();
        $this->pausedWhileDown();

        $data = $this->getJson('/api/availability?range=24h')->assertOk()->json('data');
        $this->assertSame(0, $data['summary']['down_now']);
        $map = collect($data['maps'])->firstWhere('id', $this->map->id);
        $this->assertSame(0, $map['own']['down_now']);
        $this->assertSame(1, $map['own']['paused']);
    }

    public function test_outage_tiles_and_by_device_stop_at_the_pause(): void
    {
        $this->actingAsUser();
        [$paused] = $this->pausedWhileDown();

        $s = $this->getJson('/api/outages/summary?range=24h&tz=UTC')->assertOk()->json('data');
        $this->assertSame(1, $s['outages']);
        $this->assertSame(0, $s['down_now']);
        $this->assertSame(1, $s['paused_down']);
        $this->assertNull($s['longest_down']);
        $this->assertSame(3600, $s['downtime_s']);
        $this->assertNull($s['recover_median_s']); // paused isn't a recovery
        $this->assertSame(0, $this->getJson('/api/outages/summary?range=24h&state=open')->assertOk()->json('data.outages'));

        $row = $this->getJson('/api/outages/devices?range=24h&tz=UTC')->assertOk()->json('data.devices.0');
        $this->assertSame($paused->id, $row['id']);
        $this->assertTrue($row['paused']);
        $this->assertFalse($row['down_now']);
        $this->assertSame(3600, $row['longest_s']);
    }

    public function test_a_demo_install_keeps_unmonitored_devices_live(): void
    {
        config(['mymate.demo.enabled' => true]);
        $this->actingAsUser();
        $this->pausedWhileDown();

        $s = $this->getJson('/api/outages/summary?range=24h&tz=UTC')->assertOk()->json('data');
        $this->assertSame(1, $s['down_now']);
        $this->assertSame(0, $s['paused_down']);
    }
}
