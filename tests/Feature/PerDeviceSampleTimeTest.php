<?php

namespace Tests\Feature;

use App\Actions\Polling\PollDeviceMetrics;
use App\Actions\Polling\PollInterfaces;
use App\Enums\PollMethod;
use App\Models\Credential;
use App\Models\Device;
use App\Models\NetworkInterface;
use App\Services\Polling\DeviceMetrics;
use App\Services\Polling\DeviceMetricsDriver;
use App\Services\Polling\DeviceMetricsDriverFactory;
use App\Services\Polling\InterfaceSample;
use App\Services\Polling\StorageReading;
use App\Services\Polling\ThroughputDriver;
use App\Services\Polling\ThroughputDriverFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A batch reads its devices one after another, and may have waited in the queue first, so each
 * device's samples carry the time that device was read, not the time the batch started. Stamped
 * with the batch start, a device's samples came 18s apart one time and 72s the next, and on a
 * short range graph that left gaps that weren't there.
 */
class PerDeviceSampleTimeTest extends TestCase
{
    use RefreshDatabase;

    /** Each device read takes 20 seconds of (test) clock. */
    private const READ_SECONDS = 20;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        // Today, not a fixed date: the sample tables only have partitions around the day they're migrated.
        $this->start = Carbon::today()->setTime(10, 0);
        Carbon::setTestNow($this->start);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return list<Device> */
    private function devices(int $n): array
    {
        $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);
        }

        return $out;
    }

    private static function slowRead(): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds(self::READ_SECONDS));
    }

    public function test_interface_samples_carry_each_devices_read_time(): void
    {
        $driver = new class implements ThroughputDriver
        {
            public function discover(Device $device): array
            {
                return [];
            }

            public function sample(Device $device): array
            {
                PerDeviceSampleTimeTest::advance();

                return [1 => InterfaceSample::rates(1_000_000, 2_000_000, true)];
            }
        };
        $this->app->instance(ThroughputDriverFactory::class, new class($driver) extends ThroughputDriverFactory
        {
            public function __construct(private ThroughputDriver $driver) {}

            public function for(Device $device): ThroughputDriver
            {
                return $this->driver;
            }
        });
        [$a, $b] = $this->devices(2);
        $ifA = NetworkInterface::factory()->for($a)->create(['if_index' => 1]);
        $ifB = NetworkInterface::factory()->for($b)->create(['if_index' => 1]);

        app(PollInterfaces::class)([$a->id, $b->id]);

        $times = DB::table('interface_samples')->pluck('ts', 'interface_id')->map(fn ($ts) => Carbon::parse($ts));
        $read = collect([$ifA->id, $ifB->id])->map(fn ($id) => (int) $this->start->diffInSeconds($times[$id]))->sort()->values()->all();

        // read 20s and 40s after the batch started, not both at the start
        $this->assertEquals([self::READ_SECONDS, 2 * self::READ_SECONDS], $read);
    }

    public function test_device_metrics_cpu_and_storage_samples_carry_each_devices_read_time(): void
    {
        $driver = new class implements DeviceMetricsDriver
        {
            public function sample(Device $device): DeviceMetrics
            {
                PerDeviceSampleTimeTest::advance();

                return new DeviceMetrics(cpuPct: 20.0, cpuLoads: [0 => 20.0], storages: [new StorageReading('1', 'RAM', 'ram', 1000, 250)]);
            }
        };
        $this->app->instance(DeviceMetricsDriverFactory::class, new class($driver) extends DeviceMetricsDriverFactory
        {
            public function __construct(private DeviceMetricsDriver $driver) {}

            public function for(Device $device): DeviceMetricsDriver
            {
                return $this->driver;
            }
        });
        [$a, $b] = $this->devices(2);

        app(PollDeviceMetrics::class)([$a->id, $b->id]);

        foreach (['device_metric_samples', 'cpu_samples', 'storage_samples'] as $table) {
            $offsets = DB::table($table)->orderBy('ts')->pluck('ts')
                ->map(fn ($ts) => (int) $this->start->diffInSeconds(Carbon::parse($ts)))->all();
            $this->assertEquals([self::READ_SECONDS, 2 * self::READ_SECONDS], $offsets, $table);
        }
        $this->assertEquals($this->start->copy()->addSeconds(self::READ_SECONDS), $a->fresh()->metrics_at);
    }

    /** Called by the fake drivers: one device read's worth of time passes. */
    public static function advance(): void
    {
        self::slowRead();
    }
}
