<?php

namespace Tests\Feature;

use App\Enums\DeviceStatus;
use App\Enums\PollMethod;
use App\Models\Agent;
use App\Models\Credential;
use App\Models\Device;
use App\Models\NetworkInterface;
use App\Services\Neighbors\NeighborTables as T;
use App\Services\Snmp\SnmpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeSnmpClient;
use Tests\TestCase;

/**
 * mymate:neighbors:report: which devices have their neighbours read, each one's state, the errors
 * grouped, filters and an exit code for monitoring, and reading one device on demand.
 */
class NeighborsReportCommandTest extends TestCase
{
    use RefreshDatabase;

    private function device(array $attrs = []): Device
    {
        return Device::factory()->create(['poll_method' => PollMethod::Snmp, 'status' => DeviceStatus::Up, ...$attrs]);
    }

    /** @return array<string, mixed> */
    private function report(string ...$args): array
    {
        Artisan::call('mymate:neighbors:report', ['--json' => true, ...$this->cliOptions($args)]);

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> "--state=x" style strings to Artisan::call options */
    private function cliOptions(array $args): array
    {
        $out = [];
        foreach ($args as $a) {
            [$k, $v] = array_pad(explode('=', $a, 2), 2, true);
            $out[$k] = $v;
        }

        return $out;
    }

    private function sighting(Device $d, string $name, $lastSeen, ?int $remoteId = null): void
    {
        DB::table('neighbor_sightings')->insert([
            'device_id' => $d->id, 'identity' => sha1($name), 'protocol' => 'lldp', 'remote_name' => $name,
            'remote_device_id' => $remoteId, 'first_seen_at' => $lastSeen, 'last_seen_at' => $lastSeen,
        ]);
    }

    public function test_each_device_gets_a_state_and_devices_without_neighbour_reads_are_left_out(): void
    {
        $this->device(['name' => 'ok-sw', 'neighbors_read_at' => now()->subMinutes(5)]);
        $this->device(['name' => 'stale-sw', 'neighbors_read_at' => now()->subHours(2)]);
        $this->device(['name' => 'never-sw']);
        $this->device(['name' => 'failing-sw', 'neighbors_read_at' => now()->subMinutes(5), 'neighbor_error' => 'lldp: genError']);
        $this->device(['name' => 'down-sw', 'status' => DeviceStatus::Down, 'neighbor_error' => 'lldp: no response']);
        $ros = $this->device(['name' => 'ros', 'poll_method' => PollMethod::RouterOs, 'neighbors_read_at' => now()]);
        $this->device(['name' => 'ping-only', 'poll_method' => PollMethod::None]);

        $out = $this->report();
        $states = collect($out['devices'])->pluck('state', 'name')->all();

        $this->assertSame([
            'failing-sw' => 'failing', 'never-sw' => 'never', 'stale-sw' => 'stale', 'down-sw' => 'down', 'ok-sw' => 'ok', 'ros' => 'ok',
        ], $states); // sorted worst first, then by name; the ping-only device isn't listed
        $this->assertSame(['failing' => 1, 'never' => 1, 'stale' => 1, 'down' => 1, 'ok' => 2], $out['summary']);
        $this->assertSame(20, $out['stale_after_minutes']); // two discovery passes of 600s
        $this->assertSame('routeros', collect($out['devices'])->firstWhere('id', $ros->id)['method']);
    }

    public function test_stale_after_can_be_set(): void
    {
        $this->device(['name' => 'sw', 'neighbors_read_at' => now()->subMinutes(30)]);

        $this->assertSame('stale', $this->report()['devices'][0]['state']);
        $this->assertSame('ok', $this->report('--stale-after=60')['devices'][0]['state']);
    }

    public function test_counts_current_and_gone_neighbours_and_the_mac_tables(): void
    {
        $readAt = now()->subMinutes(3)->startOfSecond();
        $sw = $this->device(['neighbors_read_at' => $readAt]);
        $core = $this->device(['name' => 'core']);
        $this->sighting($sw, 'core', $readAt, $core->id);
        $this->sighting($sw, 'phone', $readAt);
        $this->sighting($sw, 'old-ap', $readAt->copy()->subDay());
        $port = NetworkInterface::factory()->create(['device_id' => $sw->id, 'if_index' => 1, 'name' => 'ether1']);
        DB::table('fdb_entries')->insert([
            ['device_id' => $sw->id, 'interface_id' => $port->id, 'mac' => '00:11:22:33:44:55', 'vlan' => null, 'seen_at' => now()],
            ['device_id' => $sw->id, 'interface_id' => $port->id, 'mac' => '00:11:22:33:44:66', 'vlan' => null, 'seen_at' => now()],
        ]);
        DB::table('arp_entries')->insert(['device_id' => $sw->id, 'ip' => '10.0.0.9', 'mac' => '00:11:22:33:44:55', 'seen_at' => now()]);

        $row = collect($this->report()['devices'])->firstWhere('id', $sw->id);

        $this->assertSame(['current' => 2, 'matched' => 1, 'gone' => 1], $row['neighbors']);
        $this->assertSame(2, $row['fdb']);
        $this->assertSame(1, $row['arp']);
    }

    public function test_the_same_error_on_different_devices_groups_together_without_their_addresses(): void
    {
        foreach (['10.0.0.1', '10.0.0.2'] as $ip) {
            $this->device(['mgmt_ip' => $ip, 'neighbor_error' => "lldp: SNMP walk failed for {$ip}: No response from {$ip}; cdp: not read, the device stopped answering"]);
        }
        $this->device(['mgmt_ip' => '10.0.0.3', 'neighbor_error' => 'lldp: SNMP walk failed for 10.0.0.3: genError']);

        $out = $this->report();

        $this->assertSame([
            ['error' => 'lldp: SNMP walk failed: No response; cdp: not read, the device stopped answering', 'devices' => 2],
            ['error' => 'lldp: SNMP walk failed: genError', 'devices' => 1],
        ], $out['errors']);
        $this->assertStringNotContainsString('10.0.0.1', json_encode($out['errors']));
    }

    public function test_filters_by_state_and_method(): void
    {
        $this->device(['name' => 'a', 'neighbor_error' => 'lldp: x']);
        $this->device(['name' => 'b']);
        $this->device(['name' => 'c', 'poll_method' => PollMethod::RouterOs, 'neighbor_error' => 'read: y']);

        $this->assertSame(['a', 'c'], collect($this->report('--state=failing')['devices'])->pluck('name')->all());
        $this->assertSame(['a'], collect($this->report('--state=failing', '--method=snmp')['devices'])->pluck('name')->all());
        $this->assertSame(['b'], collect($this->report('--state=NEVER, stale')['devices'])->pluck('name')->all());
    }

    public function test_the_json_summary_is_an_object_even_when_nothing_matches(): void
    {
        $this->device(['neighbors_read_at' => now()]);

        Artisan::call('mymate:neighbors:report', ['--json' => true, '--state' => 'failing']);
        $out = json_decode(Artisan::output());

        $this->assertInstanceOf(\stdClass::class, $out->summary);
        $this->assertSame([], get_object_vars($out->summary));
        $this->assertSame([], $out->devices);
        $this->assertSame([], $out->errors);
    }

    public function test_fail_on_sets_the_exit_code_for_monitoring(): void
    {
        $this->device(['neighbors_read_at' => now()]);
        $this->artisan('mymate:neighbors:report', ['--fail-on' => 'failing'])->assertSuccessful();

        $this->device(['neighbor_error' => 'lldp: x']);
        $this->artisan('mymate:neighbors:report', ['--fail-on' => 'failing,never'])->assertFailed();
        // Filtered out, so it doesn't count.
        $this->artisan('mymate:neighbors:report', ['--fail-on' => 'failing', '--state' => 'ok'])->assertSuccessful();
    }

    public function test_bad_options_are_refused(): void
    {
        $this->artisan('mymate:neighbors:report', ['--state' => 'broken'])->assertExitCode(2);
        $this->artisan('mymate:neighbors:report', ['--method' => 'ping'])->assertExitCode(2);
        $this->artisan('mymate:neighbors:report', ['--read-now' => true])->assertExitCode(2);
        $this->artisan('mymate:neighbors:report', ['--device' => '1', '--save' => true])->assertExitCode(2);
        $this->artisan('mymate:neighbors:report', ['--stale-after' => '0'])->assertExitCode(2);
    }

    public function test_the_table_output_lists_devices_and_a_summary(): void
    {
        $this->device(['name' => 'edge-sw', 'mgmt_ip' => '10.0.0.5', 'neighbor_error' => 'lldp: SNMP walk failed for 10.0.0.5: genError']);

        $this->artisan('mymate:neighbors:report')
            ->expectsOutputToContain('edge-sw')
            ->expectsOutputToContain('1 device(s): failing 1. Stale after 20 min.')
            ->expectsOutputToContain('lldp: SNMP walk failed: genError')
            ->assertSuccessful();
    }

    public function test_one_device_by_id_ip_or_name_and_an_ambiguous_name_lists_the_matches(): void
    {
        $a = $this->device(['name' => 'core-router-1', 'mgmt_ip' => '10.0.0.1', 'neighbor_error' => 'lldp: SNMP walk failed for 10.0.0.1: genError; cdp: not read, the device stopped answering']);
        $this->device(['name' => 'core-router-2', 'mgmt_ip' => '10.0.0.2']);

        foreach ([(string) $a->id, '10.0.0.1', 'CORE-ROUTER-1'] as $needle) {
            $out = $this->report("--device={$needle}");
            $this->assertSame($a->id, $out['device']['id']);
            $this->assertSame(['lldp' => 'SNMP walk failed: genError', 'cdp' => 'not read, the device stopped answering'], $out['errors']);
        }

        $this->artisan('mymate:neighbors:report', ['--device' => 'core-router'])
            ->expectsOutputToContain('matches 2 devices')
            ->assertFailed();
        $this->artisan('mymate:neighbors:report', ['--device' => 'nothing-like-it'])->assertFailed();
    }

    private function readable(): Device
    {
        $cred = Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 'public']);
        $sw = $this->device(['name' => 'sw', 'credential_id' => $cred->id, 'mgmt_ip' => '10.0.0.2']);
        NetworkInterface::factory()->create(['device_id' => $sw->id, 'if_index' => 5, 'name' => 'port5']);
        $snmp = new FakeSnmpClient;
        $snmp->walks = [
            T::QBRIDGE_FDB_PORT => ['1.0.17.34.51.68.85' => '105'],
            T::QBRIDGE_FDB_STATUS => ['1.0.17.34.51.68.85' => '3'],
            T::BRIDGE_PORT_IFINDEX => ['105' => '5'],
            T::ARP_PHYS_ADDRESS => ['5.10.0.0.9' => '00 11 22 33 44 55 '],
        ];
        $snmp->throwOnWalkOf = [T::CDP_DEVICE_ID => true];
        $this->app->instance(SnmpClient::class, $snmp);

        return $sw;
    }

    public function test_read_now_shows_each_table_without_recording_it(): void
    {
        $sw = $this->readable();

        $out = $this->report("--device={$sw->id}", '--read-now');

        $this->assertSame([
            'lldp' => 'ok, 0 neighbour(s)',
            'cdp' => 'SNMP walk failed: no response',
            'fdb' => 'ok, 1 entries',
            'arp' => 'ok, 1 entries',
        ], $out['read_now']['tables']);
        $sw->refresh();
        $this->assertNull($sw->neighbor_error);
        $this->assertSame(0, DB::table('fdb_entries')->where('device_id', $sw->id)->count());
    }

    public function test_read_now_with_save_records_it_as_the_loop_would(): void
    {
        $sw = $this->readable();

        $this->artisan('mymate:neighbors:report', ['--device' => (string) $sw->id, '--read-now' => true, '--save' => true])
            ->expectsOutputToContain('and recorded')
            ->assertSuccessful();

        $sw->refresh();
        $this->assertSame('cdp: SNMP walk failed for 10.0.0.2: no response', $sw->neighbor_error);
        $this->assertSame(1, DB::table('fdb_entries')->where('device_id', $sw->id)->count());
        $this->assertNull($sw->neighbors_read_at); // CDP failed, so it wasn't a clean read
    }

    public function test_read_now_refuses_a_device_behind_an_agent(): void
    {
        $agent = Agent::factory()->create();
        $sw = $this->device(['agent_id' => $agent->id]);

        $this->assertSame('agent/snmp', $this->report("--device={$sw->id}")['device']['method']);
        $this->artisan('mymate:neighbors:report', ['--device' => (string) $sw->id, '--read-now' => true])
            ->expectsOutputToContain('polled by an agent')
            ->assertFailed();
    }
}
