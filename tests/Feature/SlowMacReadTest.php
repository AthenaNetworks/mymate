<?php

namespace Tests\Feature;

use App\Actions\Devices\CaptureDeviceFacts;
use App\Actions\Links\ReadNeighbors;
use App\Actions\Links\RecordNeighbors;
use App\Actions\Links\SuggestHostLinks;
use App\Actions\Polling\DiscoverInterfaces;
use App\Enums\PollMethod;
use App\Jobs\DiscoverInterfacesJob;
use App\Jobs\ReadNeighborsJob;
use App\Models\Credential;
use App\Models\Device;
use App\Models\LinkSuggestion;
use App\Models\NetworkInterface;
use App\Services\Neighbors\NeighborTables as T;
use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSnmpClient;
use Tests\TestCase;

/** Devices that are slow to list their MACs have those tables read hourly, not at every discovery. */
class SlowMacReadTest extends TestCase
{
    use RefreshDatabase;

    private Device $sw;

    private FakeSnmpClient $snmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['mymate.neighbors.slow_seconds' => 5, 'mymate.neighbors.slow_interval' => 3600, 'mymate.poll.discover_interval' => 600]);

        $cred = Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 'public']);
        $this->sw = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id, 'mgmt_ip' => '10.0.0.2']);
        NetworkInterface::factory()->create(['device_id' => $this->sw->id, 'if_index' => 5, 'name' => 'port5']);

        // Each bridge table walk takes `$seconds`.
        $this->snmp = new class extends FakeSnmpClient
        {
            public int $seconds = 6;

            public function walk(string $host, SnmpCredential $cred, string $baseOid, ?int $timeoutUs = null, ?int $retries = null): array
            {
                if ($baseOid === T::QBRIDGE_FDB_PORT) {
                    Carbon::setTestNow(now()->addSeconds($this->seconds));
                }

                return parent::walk($host, $cred, $baseOid, $timeoutUs, $retries);
            }
        };
        $this->snmp->walks = [
            T::QBRIDGE_FDB_PORT => ['1.0.17.34.51.68.85' => '5'],
            T::QBRIDGE_FDB_STATUS => ['1.0.17.34.51.68.85' => '3'],
            T::ARP_PHYS_ADDRESS => ['5.10.0.0.9' => '00 11 22 33 44 55 '],
        ];
        $this->app->instance(SnmpClient::class, $this->snmp);
    }

    /** One pass; whether it read the MAC tables. */
    private function pass(bool $scheduled = true): bool
    {
        $this->snmp->walkCalls = [];
        app(RecordNeighbors::class)($this->sw, app(ReadNeighbors::class)($this->sw, $scheduled));
        $walked = array_column($this->snmp->walkCalls, 'oid');
        $this->assertContains(T::LLDP_REM_CHASSIS_ID, $walked, 'LLDP is read every pass');

        return in_array(T::ARP_PHYS_ADDRESS, $walked, true);
    }

    private function rows(string $table): int
    {
        return DB::table($table)->where('device_id', $this->sw->id)->count();
    }

    public function test_a_slow_device_is_read_hourly_and_keeps_its_rows_in_between(): void
    {
        $this->assertTrue($this->pass());

        for ($i = 1; $i <= 5; $i++) {
            $this->travel(10)->minutes();
            $this->assertFalse($this->pass(), "pass {$i}");
            $this->assertSame([1, 1], [$this->rows('fdb_entries'), $this->rows('arp_entries')]);
            $this->assertNull($this->sw->fresh()->neighbor_error);
        }

        $this->travel(10)->minutes();
        $this->assertTrue($this->pass());
    }

    public function test_a_fast_device_is_read_every_pass(): void
    {
        $this->snmp->seconds = 5; // at the limit, not over it

        $this->assertTrue($this->pass());
        $this->travel(10)->minutes();
        $this->assertTrue($this->pass());
    }

    public function test_a_device_that_speeds_up_goes_back_to_every_pass(): void
    {
        $this->pass();
        $this->snmp->seconds = 1;
        $this->travel(60)->minutes();
        $this->assertTrue($this->pass());
        $this->travel(10)->minutes();
        $this->assertTrue($this->pass());
    }

    public function test_discover_now_always_reads_everything(): void
    {
        $this->pass();
        $this->travel(1)->minutes();

        $this->assertTrue($this->pass(scheduled: false));
    }

    public function test_a_failed_read_is_tried_again_at_the_next_pass(): void
    {
        $this->pass();
        $this->snmp->throwOnWalkOf = [T::ARP_PHYS_ADDRESS => true];
        $this->pass(scheduled: false); // slow and failed
        $this->assertNotNull($this->sw->fresh()->neighbor_error);

        $this->snmp->throwOnWalkOf = [];
        $this->travel(10)->minutes();
        $this->assertTrue($this->pass());
        $this->assertNull($this->sw->fresh()->neighbor_error);
    }

    public function test_an_interval_of_zero_or_no_longer_than_discovery_reads_every_pass(): void
    {
        foreach ([0, 300] as $interval) {
            config(['mymate.neighbors.slow_interval' => $interval]);
            $this->assertTrue($this->pass());
            $this->travel(10)->minutes();
            $this->assertTrue($this->pass());
        }
    }

    public function test_the_jobs_pass_on_whether_the_read_is_scheduled(): void
    {
        Queue::fake();
        foreach ([true, false] as $scheduled) {
            (new DiscoverInterfacesJob($this->sw->id, $scheduled))->handle(app(DiscoverInterfaces::class), app(CaptureDeviceFacts::class));
            Queue::assertPushed(ReadNeighborsJob::class, fn (ReadNeighborsJob $j) => $j->scheduled === $scheduled);
        }

        $this->pass();
        $this->snmp->walkCalls = [];
        (new ReadNeighborsJob($this->sw->id, true))->handle(app(ReadNeighbors::class), app(RecordNeighbors::class));
        $this->assertNotContains(T::ARP_PHYS_ADDRESS, array_column($this->snmp->walkCalls, 'oid'));
    }

    public function test_a_job_queued_before_the_upgrade_still_runs(): void
    {
        $old = str_replace('s:9:"scheduled";b:1;', '', serialize(new ReadNeighborsJob($this->sw->id, true)), $n);
        $this->assertSame(1, $n);
        $old = preg_replace_callback('/^(O:\d+:"[^"]+":)(\d+)/', fn ($m) => $m[1].($m[2] - 1), $old);

        $this->assertFalse(unserialize($old)->scheduled);
    }

    public function test_link_suggestions_trust_rows_from_between_a_slow_devices_reads_but_not_older(): void
    {
        $host = Device::factory()->create(['mgmt_ip' => '10.0.0.9']);
        $this->pass();

        $this->travel(80)->minutes();
        app(SuggestHostLinks::class)();
        $this->assertSame(1, LinkSuggestion::where('protocol', 'fdb')->count());

        LinkSuggestion::query()->delete();
        $this->travel(15)->minutes();
        app(SuggestHostLinks::class)();
        $this->assertSame(0, LinkSuggestion::count());
        $this->assertNotNull($host->id);
    }
}
