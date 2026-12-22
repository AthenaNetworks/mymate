<?php

namespace Tests\Feature;

use App\Actions\Baselines\BuildBaselines;
use App\Actions\History\ManageHistoryPartitions;
use App\Models\Device;
use App\Models\DeviceBaseline;
use App\Models\InterfaceBaseline;
use App\Models\NetworkInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Nightly device and WAN port baselines for the connection health alerts. */
class BuildBaselinesTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-12-18 09:15:00');
        $this->travelTo($this->now);
        app(ManageHistoryPartitions::class)();

        // one day of one-minute samples is enough in these tests
        config([
            'mymate.baselines.days' => 1,
            'mymate.baselines.min_samples' => 100,
            'mymate.baselines.peak_days' => 7,
            'mymate.baselines.min_peak_days' => 3,
        ]);
    }

    /**
     * One sample a minute for the last day. $rtt(i) gives the round trip for minute i (null = no
     * reply), $loss(i) the loss %.
     */
    private function pings(Device $device, callable $rtt, ?callable $loss = null, int $minutes = 1440): void
    {
        $partitions = app(ManageHistoryPartitions::class);
        $start = $this->now->copy()->subMinutes($minutes);
        $rows = [];
        for ($i = 0; $i < $minutes; $i++) {
            $ts = $start->copy()->addMinutes($i);
            $partitions->ensure('ping_samples', 'day', $ts);
            $r = $rtt($i);
            $rows[] = [
                'device_id' => $device->id,
                'ts' => $ts->format('Y-m-d H:i:s'),
                'rtt_ms' => $r,
                'loss_pct' => $r === null ? 100.0 : ($loss ? $loss($i) : 0.0),
                'jitter_ms' => $r === null ? null : 1.0,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('ping_samples')->insert($chunk);
        }
    }

    public function test_it_records_latency_percentiles_and_the_floor(): void
    {
        $device = Device::factory()->create();
        // a steady 20 ms with every tenth sample spiking to 200 ms
        $this->pings($device, fn (int $i): float => $i % 10 === 0 ? 200.0 : 20.0);

        $result = app(BuildBaselines::class)();

        $this->assertSame(1, $result['devices']);
        $b = DeviceBaseline::findOrFail($device->id);
        $this->assertSame(1440, $b->samples);
        $this->assertSame(0, $b->down_samples);
        $this->assertEqualsWithDelta(20.0, $b->rtt_p10, 0.01);
        $this->assertEqualsWithDelta(20.0, $b->rtt_p50, 0.01);
        // p90 lands on the edge of the 10% spikes, interpolated between 20 and 200
        $this->assertGreaterThan(20.0, $b->rtt_p90);
        $this->assertLessThan(200.0, $b->rtt_p90);
        // the spikes don't move the floor
        $this->assertEqualsWithDelta(20.0, $b->floor_p50, 0.01);
        $this->assertEqualsWithDelta(20.0, $b->floor_p95, 0.01);
        $this->assertEqualsWithDelta(0.0, $b->floor_mad, 0.01);
        // 1440 minutes from 09:15: 143 whole 10-minute windows plus a half one at each end
        $this->assertSame(145, $b->windows);
        $this->assertTrue($b->computed_at->equalTo($this->now));
    }

    public function test_loss_counts_answered_sweeps_only_and_outages_are_counted_apart(): void
    {
        $device = Device::factory()->create();
        // a 100-minute outage, and 2% loss on every answered sweep
        $this->pings($device, fn (int $i): ?float => $i >= 600 && $i < 700 ? null : 30.0, fn (): float => 2.0);

        app(BuildBaselines::class)();

        $b = DeviceBaseline::findOrFail($device->id);
        $this->assertSame(1340, $b->samples);
        $this->assertSame(100, $b->down_samples);
        $this->assertEqualsWithDelta(2.0, $b->loss_pct, 0.001);
    }

    public function test_the_floor_follows_a_slower_path(): void
    {
        $device = Device::factory()->create();
        // 17 ms for the first three quarters of the day, then 24 ms
        $this->pings($device, fn (int $i): float => $i < 1080 ? 17.0 + ($i % 3) * 0.2 : 24.0 + ($i % 3) * 0.2);

        app(BuildBaselines::class)();

        $b = DeviceBaseline::findOrFail($device->id);
        $this->assertEqualsWithDelta(17.0, $b->floor_p50, 0.3);
        $this->assertEqualsWithDelta(24.0, $b->floor_p95, 0.3);
    }

    public function test_a_device_without_enough_samples_gets_no_baseline_and_loses_an_old_one(): void
    {
        $device = Device::factory()->create();
        $this->pings($device, fn (): float => 10.0, null, 50);
        DeviceBaseline::create([
            'device_id' => $device->id, 'window_from' => '2026-12-10', 'window_to' => '2026-12-11',
            'samples' => 5000, 'down_samples' => 0, 'rtt_p10' => 9, 'rtt_p50' => 10, 'rtt_p90' => 11,
            'windows' => 100, 'floor_p50' => 9, 'floor_p95' => 10, 'floor_mad' => 0.1, 'loss_pct' => 0,
            'computed_at' => '2026-12-11 09:15:00',
        ]);

        $result = app(BuildBaselines::class)();

        $this->assertSame(0, $result['devices']);
        $this->assertNull(DeviceBaseline::find($device->id));
    }

    public function test_samples_outside_the_window_are_ignored(): void
    {
        $device = Device::factory()->create();
        $this->pings($device, fn (): float => 15.0);
        // a slow afternoon three days ago, outside the one-day window
        $old = $this->now->copy()->subDays(3);
        app(ManageHistoryPartitions::class)->ensure('ping_samples', 'day', $old);
        DB::table('ping_samples')->insert(['device_id' => $device->id, 'ts' => $old->format('Y-m-d H:i:s'), 'rtt_ms' => 900, 'loss_pct' => 0]);

        app(BuildBaselines::class)();

        $this->assertEqualsWithDelta(15.0, DeviceBaseline::findOrFail($device->id)->rtt_p50, 0.01);
        $this->assertSame(1440, DeviceBaseline::findOrFail($device->id)->samples);
    }

    public function test_a_rebuild_replaces_the_previous_row(): void
    {
        $device = Device::factory()->create();
        $this->pings($device, fn (): float => 15.0);
        app(BuildBaselines::class)();

        $this->now = $this->now->copy()->addDay();
        $this->travelTo($this->now);
        $this->pings($device, fn (): float => 40.0); // the last day before "now" is now slower
        app(BuildBaselines::class)();

        $this->assertSame(1, DeviceBaseline::count());
        $this->assertEqualsWithDelta(40.0, DeviceBaseline::findOrFail($device->id)->rtt_p50, 0.01);
    }

    private function hourlyPeaks(NetworkInterface $iface, array $peaksPerDay): void
    {
        $partitions = app(ManageHistoryPartitions::class);
        foreach ($peaksPerDay as $daysAgo => [$in, $out]) {
            $day = $this->now->copy()->startOfDay()->subDays($daysAgo);
            $partitions->ensure('interface_rollup_1h', 'month', $day);
            foreach ([3, 14] as $hour) { // a quiet hour and the busy one
                $busy = $hour === 14;
                DB::table('interface_rollup_1h')->insert([
                    'interface_id' => $iface->id,
                    'bucket' => $day->copy()->setHour($hour)->format('Y-m-d H:i:s'),
                    'bps_in_max' => $busy ? $in : 1e6,
                    'bps_out_max' => $busy ? $out : 1e6,
                ]);
            }
        }
    }

    public function test_wan_ports_get_their_speed_and_daily_peak(): void
    {
        $device = Device::factory()->create();
        $wan = NetworkInterface::factory()->create(['device_id' => $device->id, 'description' => 'wan - isp1 - Spectrum Gigabit', 'speed_mbps' => 1000]);
        $wan2 = NetworkInterface::factory()->create(['device_id' => $device->id, 'description' => 'WAN3 (DHCP:213)', 'speed_mbps' => 100]);
        $lan = NetworkInterface::factory()->create(['device_id' => $device->id, 'description' => 'lan - core', 'speed_mbps' => 1000]);
        $wanted = NetworkInterface::factory()->create(['device_id' => $device->id, 'description' => 'wanted printer', 'speed_mbps' => 1000]);

        // the busiest direction's peak per day: 600, 800 (outbound) and 950 Mb/s
        $this->hourlyPeaks($wan, [1 => [600e6, 10e6], 2 => [20e6, 800e6], 3 => [950e6, 40e6]]);
        $this->hourlyPeaks($wan2, [1 => [90e6, 5e6], 2 => [99e6, 5e6], 3 => [98e6, 5e6]]);
        $this->hourlyPeaks($lan, [1 => [1e9, 1e9], 2 => [1e9, 1e9], 3 => [1e9, 1e9]]);
        $this->hourlyPeaks($wanted, [1 => [1e9, 1e9], 2 => [1e9, 1e9], 3 => [1e9, 1e9]]);

        $result = app(BuildBaselines::class)();

        $this->assertSame(2, $result['interfaces']);
        $b = InterfaceBaseline::findOrFail($wan->id);
        $this->assertSame($device->id, $b->device_id);
        $this->assertSame(1000, $b->speed_mbps);
        $this->assertSame(3, $b->days);
        $this->assertEqualsWithDelta(800e6, $b->peak_bps_p50, 1);
        $this->assertEqualsWithDelta(950e6, $b->peak_bps_max, 1);
        $this->assertSame(100, InterfaceBaseline::findOrFail($wan2->id)->speed_mbps);
        $this->assertNull(InterfaceBaseline::find($lan->id));
        $this->assertNull(InterfaceBaseline::find($wanted->id));
    }

    public function test_a_wan_port_needs_enough_days_of_traffic(): void
    {
        $device = Device::factory()->create();
        $wan = NetworkInterface::factory()->create(['device_id' => $device->id, 'description' => 'wan', 'speed_mbps' => 1000]);
        $this->hourlyPeaks($wan, [1 => [100e6, 10e6], 2 => [120e6, 10e6]]);

        app(BuildBaselines::class)();

        $this->assertNull(InterfaceBaseline::find($wan->id));
    }

    public function test_the_command_reports_what_it_built(): void
    {
        $device = Device::factory()->create();
        $this->pings($device, fn (): float => 12.0);

        $this->artisan('mymate:baselines:build')
            ->expectsOutputToContain('Baselines rebuilt for 1 device(s) and 0 WAN port(s)')
            ->assertSuccessful();
    }

    public function test_it_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')
            ->expectsOutputToContain('mymate:baselines:build')
            ->assertSuccessful();
    }
}
