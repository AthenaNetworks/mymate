<?php

namespace Tests\Feature;

use App\Actions\Agent\IngestAgentResults;
use App\Actions\Devices\CaptureDeviceFacts;
use App\Actions\Links\ReadNeighbors;
use App\Actions\Links\RecordNeighbors;
use App\Actions\Polling\DiscoverInterfaces;
use App\Enums\PollMethod;
use App\Http\Resources\DeviceResource;
use App\Jobs\DiscoverInterfacesJob;
use App\Jobs\ReadNeighborsJob;
use App\Models\Agent;
use App\Models\Credential;
use App\Models\Device;
use App\Models\NetworkInterface;
use App\Services\Neighbors\NeighborTables as T;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsConnection;
use App\Services\RouterOs\RouterOsTarget;
use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpClientException;
use App\Services\Snmp\SnmpCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\FakeRouterOsClient;
use Tests\Support\FakeSnmpClient;
use Tests\TestCase;

/** GitHub #121: MAC table and ARP reads that time out, keep invalid entries, or fail silently. */
class NeighborReadFailureTest extends TestCase
{
    use RefreshDatabase;

    private function snmpDevice(): Device
    {
        $cred = Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 'public']);
        $sw = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id, 'mgmt_ip' => '10.0.0.2']);
        NetworkInterface::factory()->create(['device_id' => $sw->id, 'if_index' => 5, 'name' => 'port5']);

        return $sw;
    }

    /** A Q-BRIDGE table with one learned MAC on ifIndex 5, and an ARP entry for it. */
    private function snmp(): FakeSnmpClient
    {
        $snmp = new FakeSnmpClient;
        $snmp->walks = [
            T::QBRIDGE_FDB_PORT => ['1.0.17.34.51.68.85' => '105'],
            T::QBRIDGE_FDB_STATUS => ['1.0.17.34.51.68.85' => '3'],
            T::BRIDGE_PORT_IFINDEX => ['105' => '5'],
            T::ARP_PHYS_ADDRESS => ['5.10.0.0.9' => '00 11 22 33 44 55 '],
        ];
        $this->app->instance(SnmpClient::class, $snmp);

        return $snmp;
    }

    private function read(Device $d): T
    {
        return app(ReadNeighbors::class)($d);
    }

    public function test_arp_keeps_only_dynamic_and_static_entries_by_ip_net_to_media_type(): void
    {
        $t = new T(walks: [
            T::ARP_PHYS_ADDRESS => [
                '2.10.0.0.1' => 'hex:00aa00000001', '2.10.0.0.2' => 'hex:00aa00000002',
                '2.10.0.0.3' => 'hex:00aa00000003', '2.10.0.0.4' => 'hex:00aa00000004',
                '2.10.0.0.5' => 'hex:00aa00000005',
            ],
            // invalid(2), dynamic(3), static(4), other(1); .5 has no type and is kept.
            T::ARP_TYPE => ['2.10.0.0.1' => '2', '2.10.0.0.2' => '3', '2.10.0.0.3' => '4', '2.10.0.0.4' => '1'],
        ]);

        $this->assertSame(['10.0.0.2', '10.0.0.3', '10.0.0.5'], array_keys($t->arp()));
    }

    public function test_arp_without_the_type_column_keeps_everything_as_from_an_older_agent(): void
    {
        $t = T::fromArray(['walks' => [T::ARP_PHYS_ADDRESS => ['2.10.0.0.1' => 'hex:00aa00000001', '2.10.0.0.2' => 'hex:00aa00000002']]]);

        $this->assertCount(2, $t->arp());
        $this->assertSame([], $t->errors);
    }

    public function test_from_array_takes_the_type_column_and_errors_and_ignores_junk(): void
    {
        $t = T::fromArray([
            'walks' => [T::ARP_TYPE => ['2.10.0.0.1' => '2']],
            'errors' => ['fdb' => 'request timeout', 'arp' => ['nested'], 'Bad Key!' => 'x', 7 => 'y'],
        ]);

        $this->assertSame(['2.10.0.0.1' => '2'], $t->walks[T::ARP_TYPE]);
        $this->assertSame(['fdb' => 'request timeout'], $t->errors);
        $this->assertTrue($t->readFailed('fdb'));
        $this->assertFalse($t->readFailed('arp'));
        $this->assertSame('fdb: request timeout', $t->errorSummary());
    }

    public function test_the_mac_table_walks_get_the_longer_timeout_and_the_neighbour_walks_do_not(): void
    {
        config(['mymate.neighbors.mac_timeout' => 15, 'mymate.neighbors.mac_retries' => 1]);
        $snmp = $this->snmp();
        $snmp->walks[T::ARP_TYPE] = ['5.10.0.0.9' => '3'];

        $t = $this->read($this->snmpDevice());

        $byOid = [];
        foreach ($snmp->walkCalls as $c) {
            $byOid[$c['oid']] = [$c['timeout_us'], $c['retries']];
        }
        $this->assertSame([null, null], $byOid[T::LLDP_REM_CHASSIS_ID]);
        $this->assertSame([null, null], $byOid[T::CDP_DEVICE_ID]);
        foreach ([T::QBRIDGE_FDB_PORT, T::QBRIDGE_FDB_STATUS, T::BRIDGE_PORT_IFINDEX, T::ARP_PHYS_ADDRESS, T::ARP_TYPE] as $oid) {
            $this->assertSame([15_000_000, 1], $byOid[$oid], $oid);
        }
        $this->assertSame([], $t->errors);
        $this->assertSame(['10.0.0.9' => '00:11:22:33:44:55'], $t->arp());
    }

    public function test_a_failed_bridge_table_still_reads_the_arp_cache_and_says_why(): void
    {
        $snmp = $this->snmp();
        $snmp->throwOnWalkOf = [T::QBRIDGE_FDB_STATUS => true];

        $t = $this->read($this->snmpDevice());

        // The half-read FDB is dropped whole, and the plain bridge table isn't tried instead.
        $this->assertArrayNotHasKey(T::QBRIDGE_FDB_PORT, $t->walks);
        $this->assertNotContains(T::BRIDGE_FDB_PORT, array_column($snmp->walkCalls, 'oid'));
        $this->assertSame(['10.0.0.9' => '00:11:22:33:44:55'], $t->arp());
        $this->assertSame(['fdb'], array_keys($t->errors));
        $this->assertStringContainsString('no response', $t->errors['fdb']);
    }

    public function test_a_device_that_stops_answering_costs_one_timeout_not_one_per_table(): void
    {
        $snmp = $this->snmp();
        $snmp->throwOnWalkOf = [T::LLDP_REM_CHASSIS_ID => true];
        $snmp->throwOnUnknownGet = true; // and the sysUpTime check gets nothing either

        $t = $this->read($this->snmpDevice());

        $this->assertSame([T::LLDP_REM_CHASSIS_ID], array_column($snmp->walkCalls, 'oid'));
        $this->assertSame(['lldp', 'cdp', 'fdb', 'arp'], array_keys($t->errors));
        $this->assertSame('not read, the device stopped answering', $t->errors['arp']);
    }

    public function test_no_new_walk_starts_once_the_budget_is_spent(): void
    {
        config(['mymate.neighbors.budget' => 45]);
        $this->freezeTime();
        $snmp = new class extends FakeSnmpClient
        {
            public function walk(string $host, SnmpCredential $cred, string $baseOid, ?int $timeoutUs = null, ?int $retries = null): array
            {
                if ($baseOid === T::QBRIDGE_FDB_PORT) {
                    Carbon::setTestNow(now()->addSeconds(50)); // a very slow table
                }

                return parent::walk($host, $cred, $baseOid, $timeoutUs, $retries);
            }
        };
        $snmp->walks = $this->snmp()->walks;
        $this->app->instance(SnmpClient::class, $snmp);

        $t = $this->read($this->snmpDevice());

        // Not even the rest of the Q-BRIDGE table under way: it's dropped whole rather than kept
        // half-read, and the ARP cache isn't started.
        $asked = array_column($snmp->walkCalls, 'oid');
        $this->assertSame(T::QBRIDGE_FDB_PORT, end($asked));
        $this->assertNotContains(T::QBRIDGE_FDB_STATUS, $asked);
        $this->assertNotContains(T::BRIDGE_FDB_PORT, $asked);
        $this->assertNotContains(T::ARP_PHYS_ADDRESS, $asked);
        $this->assertArrayNotHasKey(T::QBRIDGE_FDB_PORT, $t->walks);
        $this->assertSame('not read, out of time for this pass', $t->errors['fdb']);
        $this->assertSame('not read, out of time for this pass', $t->errors['arp']);
        $this->assertArrayNotHasKey('lldp', $t->errors);
    }

    public function test_a_table_cut_short_by_the_budget_keeps_last_pass_rows(): void
    {
        $sw = $this->snmpDevice();
        $snmp = $this->snmp();
        app(RecordNeighbors::class)($sw, $this->read($sw));
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());

        config(['mymate.neighbors.budget' => 45]);
        $this->freezeTime();
        $slow = new class extends FakeSnmpClient
        {
            public function walk(string $host, SnmpCredential $cred, string $baseOid, ?int $timeoutUs = null, ?int $retries = null): array
            {
                if ($baseOid === T::QBRIDGE_FDB_PORT) {
                    Carbon::setTestNow(now()->addSeconds(50));
                }

                return parent::walk($host, $cred, $baseOid, $timeoutUs, $retries);
            }
        };
        $slow->walks = $snmp->walks;
        $slow->walks[T::QBRIDGE_FDB_PORT] = ['1.0.17.34.51.68.86' => '105']; // a different MAC now
        $this->app->instance(SnmpClient::class, $slow);
        app(RecordNeighbors::class)($sw, $this->read($sw));

        // Only the port column was read before time ran out: last pass's rows stay, rather than
        // a forwarding table without its status column replacing them.
        $this->assertSame(['00:11:22:33:44:55'], DB::table('fdb_entries')->where('device_id', $sw->id)->pluck('mac')->all());
        $this->assertStringContainsString('fdb: not read, out of time', (string) $sw->fresh()->neighbor_error);
    }

    public function test_a_failed_table_keeps_last_pass_rows_and_the_reason_is_on_the_device_until_it_reads_again(): void
    {
        $sw = $this->snmpDevice();
        $snmp = $this->snmp();
        app(RecordNeighbors::class)($sw, $this->read($sw));
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());
        $this->assertNull($sw->fresh()->neighbor_error);

        // The bridge table times out and the ARP cache is now empty: the FDB rows stay, ARP's go.
        $snmp->throwOnWalkOf = [T::QBRIDGE_FDB_PORT => true];
        $snmp->walks[T::ARP_PHYS_ADDRESS] = [];
        app(RecordNeighbors::class)($sw, $this->read($sw));
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());
        $this->assertSame(0, DB::table('arp_entries')->where('device_id', $sw->id)->count());
        $this->assertStringStartsWith('fdb: SNMP walk failed', (string) $sw->fresh()->neighbor_error);
        $this->assertNull($sw->fresh()->discovery_error);

        $snmp->throwOnWalkOf = [];
        app(RecordNeighbors::class)($sw, $this->read($sw));
        $this->assertNull($sw->fresh()->neighbor_error);
    }

    public function test_device_resource_exposes_the_neighbour_error(): void
    {
        $sw = Device::factory()->create(['neighbor_error' => 'arp: request timeout']);

        $json = (new DeviceResource($sw))->toArray(request());

        $this->assertSame('arp: request timeout', $json['neighbor_error']);
    }

    public function test_a_routeros_device_that_cannot_be_reached_keeps_its_tables(): void
    {
        $cred = Credential::factory()->create(['type' => 'routeros', 'username' => 'api', 'password' => 'x']);
        $mt = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'credential_id' => $cred->id]);
        DB::table('arp_entries')->insert(['device_id' => $mt->id, 'ip' => '10.0.0.9', 'mac' => '00:11:22:33:44:55', 'seen_at' => now()]);
        $this->app->instance(RouterOsClient::class, new class extends FakeRouterOsClient
        {
            public function open(RouterOsTarget $target): RouterOsConnection
            {
                throw new RuntimeException('connection refused');
            }
        });

        app(RecordNeighbors::class)($mt, $this->read($mt));

        $this->assertSame(1, DB::table('arp_entries')->where('device_id', $mt->id)->count());
        $this->assertSame('read: connection refused', $mt->fresh()->neighbor_error);
    }

    public function test_agent_errors_are_recorded_and_an_older_agent_without_them_clears_nothing_it_did_not_say(): void
    {
        $agent = Agent::factory()->create();
        $sw = Device::factory()->create(['agent_id' => $agent->id]);
        $ingest = fn (array $neighbors) => app(IngestAgentResults::class)($agent, ['discovery' => [[
            'device_id' => $sw->id, 'interfaces' => [['if_index' => 5, 'name' => 'port5']], 'neighbors' => $neighbors,
        ]]]);

        $ingest(['walks' => [
            T::QBRIDGE_FDB_PORT => ['1.0.17.34.51.68.85' => '5'],
            T::ARP_PHYS_ADDRESS => ['5.10.0.0.9' => 'hex:001122334455', '5.10.0.0.10' => 'hex:001122334466'],
            T::ARP_TYPE => ['5.10.0.0.9' => '3', '5.10.0.0.10' => '2'],
        ]]);
        $this->assertSame(['10.0.0.9'], DB::table('arp_entries')->where('device_id', $sw->id)->pluck('ip')->all());

        // A newer agent whose bridge table timed out.
        $ingest(['walks' => [T::ARP_PHYS_ADDRESS => ['5.10.0.0.9' => 'hex:001122334455']], 'errors' => ['fdb' => 'request timeout']]);
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());
        $this->assertSame('fdb: request timeout', $sw->fresh()->neighbor_error);

        // An older agent sends no errors: it read what it sent.
        $ingest(['walks' => [T::ARP_PHYS_ADDRESS => ['5.10.0.0.9' => 'hex:001122334455']]]);
        $this->assertNull($sw->fresh()->neighbor_error);
        $this->assertSame(0, DB::table('fdb_entries')->where('device_id', $sw->id)->count());
    }

    public function test_an_agent_that_read_nothing_says_why_in_neighbor_errors_and_the_tables_are_kept(): void
    {
        $agent = Agent::factory()->create();
        $sw = Device::factory()->create(['agent_id' => $agent->id]);
        $ingest = fn (array $d) => app(IngestAgentResults::class)($agent, ['discovery' => [[
            'device_id' => $sw->id, 'interfaces' => [['if_index' => 5, 'name' => 'port5']], ...$d,
        ]]]);
        $ingest(['neighbors' => ['walks' => [
            T::QBRIDGE_FDB_PORT => ['1.0.17.34.51.68.85' => '5'],
            T::ARP_PHYS_ADDRESS => ['5.10.0.0.9' => 'hex:001122334455'],
        ]]]);
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());

        // A newer agent: nothing read, so the reasons come outside `neighbors`.
        $ingest(['neighbor_errors' => ['fdb' => 'request timeout', 'arp' => 'request timeout']]);
        $this->assertSame('fdb: request timeout; arp: request timeout', $sw->fresh()->neighbor_error);
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());
        $this->assertSame(1, DB::table('arp_entries')->where('device_id', $sw->id)->count());

        // An agent from #121 sends the same as an errors-only `neighbors`: still understood.
        $ingest(['neighbors' => ['errors' => ['fdb' => 'no response', 'arp' => 'no response']]]);
        $this->assertSame('fdb: no response; arp: no response', $sw->fresh()->neighbor_error);
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());
        $this->assertSame(1, DB::table('arp_entries')->where('device_id', $sw->id)->count());

        // An older agent sends neither: nothing changes.
        $ingest([]);
        $this->assertSame('fdb: no response; arp: no response', $sw->fresh()->neighbor_error);
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());

        // Junk in the new field is ignored.
        $ingest(['neighbor_errors' => 'nope']);
        $this->assertSame('fdb: no response; arp: no response', $sw->fresh()->neighbor_error);
    }

    public function test_discovery_queues_the_neighbour_read_as_its_own_job(): void
    {
        Queue::fake();
        $sw = $this->snmpDevice();
        $this->snmp();

        (new DiscoverInterfacesJob($sw->id))->handle(app(DiscoverInterfaces::class), app(CaptureDeviceFacts::class));

        Queue::assertPushed(ReadNeighborsJob::class, fn (ReadNeighborsJob $j) => $j->deviceId === $sw->id);
    }

    public function test_the_neighbour_job_reads_and_records_and_its_timeout_covers_the_budget(): void
    {
        config(['mymate.neighbors.mac_timeout' => 15, 'mymate.neighbors.mac_retries' => 1, 'mymate.neighbors.budget' => 45]);
        $sw = $this->snmpDevice();
        $this->snmp();

        $job = new ReadNeighborsJob($sw->id);
        // 45s budget + one failed 15s x 2 walk + 10s, under the redis queue's 90s retry_after.
        $this->assertSame(85, $job->timeout);
        $this->assertLessThan((int) config('queue.connections.redis.retry_after'), $job->timeout);

        $job->handle(app(ReadNeighbors::class), app(RecordNeighbors::class));
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());

        $job->failed(new SnmpClientException('ReadNeighborsJob has timed out.'));
        $this->assertSame('read: ReadNeighborsJob has timed out.', $sw->fresh()->neighbor_error);
    }
}
