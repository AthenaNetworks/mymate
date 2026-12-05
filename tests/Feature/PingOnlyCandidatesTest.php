<?php

namespace Tests\Feature;

use App\Actions\Agent\IngestAgentScan;
use App\Actions\Discovery\ScanSubnet;
use App\Actions\Links\SuggestHostLinks;
use App\Enums\DiscoveryStatus;
use App\Enums\PollMethod;
use App\Models\Agent;
use App\Models\Credential;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\DiscoveryCandidate;
use App\Models\LinkSuggestion;
use App\Models\Map;
use App\Models\NetworkInterface;
use App\Models\Subnet;
use App\Models\User;
use App\Services\Discovery\HostProber;
use App\Services\Discovery\ProbeResult;
use App\Services\Ping\Pinger;
use App\Services\RouterOs\RouterOsClient;
use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpClientException;
use App\Services\Snmp\SnmpCredential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeRouterOsClient;
use Tests\Support\FakeSnmpClient;
use Tests\TestCase;

/** Hosts that answer ping but match no credential, queued as ping-only candidates (#106). */
class PingOnlyCandidatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // promoting kicks discovery + poll jobs
        $this->actingAsUser();
    }

    /** Bind the network fakes the scan/prober run through (no hardware). */
    private function bindFakes(array $reachable, ?FakeSnmpClient $snmp = null): void
    {
        config(['mymate.discovery.attempt_delay_ms' => 0]);

        $this->app->bind(Pinger::class, fn () => new class($reachable) implements Pinger
        {
            public function __construct(private array $reachable) {}

            public function reachable(array $ips): array
            {
                return array_values(array_intersect($ips, $this->reachable));
            }

            public function measure(array $ips, ?string $source = null): array
            {
                return [];
            }
        });
        $this->app->bind(SnmpClient::class, fn () => $snmp ?? new FakeSnmpClient);
        $this->app->bind(RouterOsClient::class, fn () => new FakeRouterOsClient);
    }

    private function snmpFake(string $community, string $sysname): FakeSnmpClient
    {
        $snmp = new FakeSnmpClient;
        $snmp->throwOnUnknownGet = true;
        $snmp->getsByCommunity[$community] = [(string) config('mymate.snmp.oids.sys_name') => $sysname];

        return $snmp;
    }

    private function scan(Subnet $subnet): int
    {
        return app(ScanSubnet::class)($subnet->fresh());
    }

    /** An ARP cache row on $router mapping $ip to $mac. */
    private function arp(Device $router, string $ip, string $mac, ?\DateTimeInterface $seen = null): void
    {
        DB::table('arp_entries')->insert(['device_id' => $router->id, 'ip' => $ip, 'mac' => $mac, 'seen_at' => $seen ?? now()]);
    }

    // --- Central scan ---------------------------------------------------------------------------

    public function test_a_responder_matching_nothing_is_still_skipped_by_default(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29']);
        $this->assertFalse($subnet->fresh()->queue_ping_only);
        $this->bindFakes(['10.80.111.3']);

        $this->assertSame(0, $this->scan($subnet));
        $this->assertDatabaseCount('discovery_candidates', 0);
    }

    public function test_a_subnet_that_asks_queues_responders_matching_nothing_as_ping_only(): void
    {
        Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 'pub']);
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29', 'queue_ping_only' => true]);
        $router = Device::factory()->create(['mgmt_ip' => '10.80.111.1']);
        $this->arp($router, '10.80.111.3', '00:aa:00:00:00:03', now()->subHour());
        $this->arp($router, '10.80.111.3', '00:aa:00:00:00:33'); // newer entry wins
        // Only .5 answers the community; .3 answers ping and nothing else.
        $snmp = new class extends FakeSnmpClient
        {
            public function get(string $host, SnmpCredential $cred, array $oids): array
            {
                if ($host !== '10.80.111.5') {
                    throw new SnmpClientException("SNMP get failed for {$host}: no response");
                }

                return [(string) config('mymate.snmp.oids.sys_name') => 'CPE5'];
            }
        };
        $this->bindFakes(['10.80.111.1', '10.80.111.3', '10.80.111.5'], $snmp);

        $this->assertSame(2, $this->scan($subnet)); // .1 is already a device

        $ping = DiscoveryCandidate::where('ip', '10.80.111.3')->sole();
        $this->assertTrue($ping->ping_only);
        $this->assertNull($ping->detected_method);
        $this->assertNull($ping->sysname);
        $this->assertNull($ping->matched_credential_id);
        $this->assertSame('00:aa:00:00:00:33', $ping->mac);
        $this->assertSame(DiscoveryStatus::New, $ping->status);

        $snmpHost = DiscoveryCandidate::where('ip', '10.80.111.5')->sole();
        $this->assertFalse($snmpHost->ping_only);
        $this->assertSame(PollMethod::Snmp, $snmpHost->detected_method);
        $this->assertDatabaseMissing('discovery_candidates', ['ip' => '10.80.111.1']);
    }

    public function test_rescans_neither_duplicate_nor_resurrect_ping_only_candidates(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29', 'queue_ping_only' => true]);
        $this->bindFakes(['10.80.111.3', '10.80.111.4']);
        $this->assertSame(2, $this->scan($subnet));

        DiscoveryCandidate::where('ip', '10.80.111.4')->update(['status' => DiscoveryStatus::Ignored, 'last_seen' => now()->subDay()]);

        $this->assertSame(0, $this->scan($subnet));
        $this->assertDatabaseCount('discovery_candidates', 2);
        $ignored = DiscoveryCandidate::where('ip', '10.80.111.4')->sole();
        $this->assertSame(DiscoveryStatus::Ignored, $ignored->status);
        $this->assertTrue($ignored->last_seen->greaterThan(now()->subHour()));
    }

    public function test_a_ping_only_candidate_is_identified_once_a_credential_matches(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29', 'queue_ping_only' => true]);
        $this->bindFakes(['10.80.111.3', '10.80.111.4']);
        $this->scan($subnet);
        DiscoveryCandidate::where('ip', '10.80.111.4')->update(['status' => DiscoveryStatus::Ignored]);

        // The operator adds the switch's community; the next sweep identifies it.
        $cred = Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 'pub']);
        $this->bindFakes(['10.80.111.3', '10.80.111.4'], $this->snmpFake('pub', 'SW3'));

        $this->assertSame(0, $this->scan($subnet)); // no new rows
        $c = DiscoveryCandidate::where('ip', '10.80.111.3')->sole();
        $this->assertFalse($c->ping_only);
        $this->assertSame(PollMethod::Snmp, $c->detected_method);
        $this->assertSame('SW3', $c->sysname);
        $this->assertSame($cred->id, $c->matched_credential_id);
        $this->assertSame(DiscoveryStatus::New, $c->status);

        // An ignored one is left alone: not re-probed, not re-statused.
        $ignored = DiscoveryCandidate::where('ip', '10.80.111.4')->sole();
        $this->assertTrue($ignored->ping_only);
        $this->assertSame(DiscoveryStatus::Ignored, $ignored->status);
    }

    public function test_new_responders_are_probed_before_queued_ping_only_ones(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29', 'queue_ping_only' => true]);
        DiscoveryCandidate::factory()->create(['ip' => '10.80.111.2', 'detected_method' => null, 'ping_only' => true]);
        $this->bindFakes(['10.80.111.2', '10.80.111.5']);
        $probed = [];
        $this->mock(HostProber::class, function ($m) use (&$probed) {
            $m->shouldReceive('probe')->andReturnUsing(function (string $ip) use (&$probed) {
                $probed[] = $ip;

                return ProbeResult::none();
            });
        });

        $this->assertSame(1, $this->scan($subnet));
        $this->assertSame(['10.80.111.5', '10.80.111.2'], $probed);
    }

    public function test_queued_ping_only_hosts_are_retried_least_recently_probed_first(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29', 'queue_ping_only' => true]);
        foreach (['10.80.111.2' => 5, '10.80.111.3' => null, '10.80.111.4' => 30] as $ip => $minutesAgo) {
            DiscoveryCandidate::factory()->create([
                'ip' => $ip, 'detected_method' => null, 'sysname' => null, 'ping_only' => true,
                'last_probed_at' => $minutesAgo === null ? null : now()->subMinutes($minutesAgo),
            ]);
        }
        $this->bindFakes(['10.80.111.2', '10.80.111.3', '10.80.111.4', '10.80.111.6']);
        $probed = [];
        $this->mock(HostProber::class, function ($m) use (&$probed) {
            $m->shouldReceive('probe')->andReturnUsing(function (string $ip) use (&$probed) {
                $probed[] = $ip;

                return ProbeResult::none();
            });
        });

        $this->scan($subnet);

        // New host first, then never probed, then oldest probe.
        $this->assertSame(['10.80.111.6', '10.80.111.3', '10.80.111.4', '10.80.111.2'], $probed);
        foreach (['10.80.111.2', '10.80.111.3', '10.80.111.4', '10.80.111.6'] as $ip) {
            $this->assertTrue(DiscoveryCandidate::where('ip', $ip)->sole()->last_probed_at->greaterThan(now()->subMinute()));
        }
    }

    public function test_a_queued_host_left_unprobed_by_the_budget_goes_first_next_sweep(): void
    {
        config(['mymate.discovery.scan_probe_budget_s' => 1]);
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29', 'queue_ping_only' => true]);
        $earlier = now()->subHour();
        foreach (['10.80.111.2', '10.80.111.3'] as $ip) {
            DiscoveryCandidate::factory()->create(['ip' => $ip, 'detected_method' => null, 'sysname' => null, 'ping_only' => true, 'last_probed_at' => $earlier]);
        }
        $this->bindFakes(['10.80.111.2', '10.80.111.3']);
        $probed = [];
        // .2 blackholes the probe and eats the whole budget, so .3 isn't reached this sweep.
        $this->mock(HostProber::class, function ($m) use (&$probed) {
            $m->shouldReceive('probe')->andReturnUsing(function (string $ip) use (&$probed) {
                $probed[] = $ip;
                if ($ip === '10.80.111.2') {
                    usleep(1_050_000);
                }

                return ProbeResult::none();
            });
        });

        $this->scan($subnet);
        $this->assertSame(['10.80.111.2'], $probed);
        $this->assertTrue(DiscoveryCandidate::where('ip', '10.80.111.2')->sole()->last_probed_at->greaterThan($earlier));
        // Skipped, so its probe time stays put even though last_seen moved on.
        $three = DiscoveryCandidate::where('ip', '10.80.111.3')->sole();
        $this->assertSame($earlier->getTimestamp(), $three->last_probed_at->getTimestamp());
        $this->assertTrue($three->last_seen->greaterThan($earlier));

        $probed = [];
        $this->scan($subnet);
        $this->assertSame('10.80.111.3', $probed[0]); // the one starved last time
    }

    public function test_an_opted_in_rescan_makes_a_legacy_unidentified_candidate_ping_only(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29', 'queue_ping_only' => true]);
        $legacy = ['detected_method' => null, 'sysname' => null, 'ping_only' => false];
        DiscoveryCandidate::factory()->create(['ip' => '10.80.111.2'] + $legacy);
        DiscoveryCandidate::factory()->create(['ip' => '10.80.111.3', 'status' => DiscoveryStatus::Ignored] + $legacy);
        DiscoveryCandidate::factory()->create(['ip' => '10.80.111.4', 'status' => DiscoveryStatus::Approved] + $legacy);
        $identified = DiscoveryCandidate::factory()->create(['ip' => '10.80.111.5', 'detected_method' => PollMethod::Snmp]);
        $this->bindFakes(['10.80.111.2', '10.80.111.3', '10.80.111.4', '10.80.111.5']);

        $this->assertSame(0, $this->scan($subnet));

        $two = DiscoveryCandidate::where('ip', '10.80.111.2')->sole();
        $this->assertTrue($two->ping_only);
        $this->assertTrue($two->isPromotable());
        $this->assertNotNull($two->last_probed_at); // it was retried like any queued ping-only host
        $this->assertFalse(DiscoveryCandidate::where('ip', '10.80.111.3')->sole()->ping_only);
        $this->assertFalse(DiscoveryCandidate::where('ip', '10.80.111.4')->sole()->ping_only);
        $this->assertFalse($identified->fresh()->ping_only);
    }

    public function test_a_range_without_the_option_leaves_legacy_unidentified_candidates_alone(): void
    {
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29']);
        DiscoveryCandidate::factory()->create(['ip' => '10.80.111.2', 'detected_method' => null, 'sysname' => null]);
        $this->bindFakes(['10.80.111.2']);

        $this->scan($subnet);

        $this->assertFalse(DiscoveryCandidate::where('ip', '10.80.111.2')->sole()->ping_only);
    }

    public function test_arp_entries_from_another_poll_scope_are_not_used(): void
    {
        $agent = Agent::factory()->create();
        $remote = Device::factory()->create(['mgmt_ip' => '10.99.0.1', 'agent_id' => $agent->id]);
        $this->arp($remote, '10.80.111.3', '00:bb:00:00:00:03'); // another site's 10.80.111.3
        $subnet = Subnet::factory()->create(['cidr' => '10.80.111.0/29', 'queue_ping_only' => true]);
        $this->bindFakes(['10.80.111.3']);

        $this->scan($subnet);

        $this->assertNull(DiscoveryCandidate::where('ip', '10.80.111.3')->sole()->mac);
    }

    // --- Agent-scanned ranges -------------------------------------------------------------------

    public function test_an_agent_range_queues_ping_only_responders_from_old_and_new_agents(): void
    {
        $agent = Agent::factory()->create();
        $subnet = Subnet::factory()->create(['agent_id' => $agent->id, 'cidr' => '10.9.0.0/24', 'queue_ping_only' => true]);
        $router = Device::factory()->create(['mgmt_ip' => '10.9.0.1', 'agent_id' => $agent->id]);
        $this->arp($router, '10.9.0.6', '00:cc:00:00:00:06');

        app(IngestAgentScan::class)($agent, ['subnets' => [[
            'subnet_id' => $subnet->id,
            'candidates' => [
                ['ip' => '10.9.0.1'],                 // already a device in this scope
                ['ip' => '10.9.0.6'],                 // the shape every agent sends: no method key
                ['ip' => '10.9.0.7', 'method' => ''], // explicit empty method
            ],
        ]]]);

        $this->assertDatabaseMissing('discovery_candidates', ['ip' => '10.9.0.1']);
        $six = DiscoveryCandidate::where('ip', '10.9.0.6')->sole();
        $this->assertTrue($six->ping_only);
        $this->assertSame($agent->id, $six->agent_id);
        $this->assertNull($six->detected_method);
        $this->assertSame('00:cc:00:00:00:06', $six->mac);
        $this->assertTrue(DiscoveryCandidate::where('ip', '10.9.0.7')->sole()->ping_only);
    }

    public function test_an_agent_range_without_the_option_still_skips_ping_only_responders(): void
    {
        $agent = Agent::factory()->create();
        $subnet = Subnet::factory()->create(['agent_id' => $agent->id, 'cidr' => '10.9.0.0/24']);

        app(IngestAgentScan::class)($agent, ['subnets' => [[
            'subnet_id' => $subnet->id,
            'candidates' => [['ip' => '10.9.0.6']],
        ]]]);

        $this->assertDatabaseCount('discovery_candidates', 0);
    }

    public function test_an_agent_rescan_upgrades_a_queued_ping_only_candidate_but_not_an_ignored_one(): void
    {
        $agent = Agent::factory()->create();
        $subnet = Subnet::factory()->create(['agent_id' => $agent->id, 'cidr' => '10.9.0.0/24', 'queue_ping_only' => true]);
        $cred = Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 'pub']);
        $ingest = fn (array $candidates) => app(IngestAgentScan::class)($agent, ['subnets' => [['subnet_id' => $subnet->id, 'candidates' => $candidates]]]);

        $ingest([['ip' => '10.9.0.6'], ['ip' => '10.9.0.7']]);
        DiscoveryCandidate::where('ip', '10.9.0.7')->update(['status' => DiscoveryStatus::Ignored]);
        $ingest([['ip' => '10.9.0.6'], ['ip' => '10.9.0.7']]); // seen again, still ping-only
        $this->assertDatabaseCount('discovery_candidates', 2);

        $ingest([
            ['ip' => '10.9.0.6', 'sysname' => 'sw6', 'method' => 'snmp', 'credential_id' => $cred->id],
            ['ip' => '10.9.0.7', 'sysname' => 'sw7', 'method' => 'snmp', 'credential_id' => $cred->id],
        ]);

        $six = DiscoveryCandidate::where('ip', '10.9.0.6')->sole();
        $this->assertFalse($six->ping_only);
        $this->assertSame(PollMethod::Snmp, $six->detected_method);
        $this->assertSame('sw6', $six->sysname);
        $this->assertSame($cred->id, $six->matched_credential_id);

        $seven = DiscoveryCandidate::where('ip', '10.9.0.7')->sole();
        $this->assertTrue($seven->ping_only);
        $this->assertSame(DiscoveryStatus::Ignored, $seven->status);
        $this->assertDatabaseCount('discovery_candidates', 2);
    }

    public function test_an_opted_in_agent_rescan_makes_legacy_unidentified_candidates_ping_only_or_identifies_them(): void
    {
        $agent = Agent::factory()->create();
        $subnet = Subnet::factory()->create(['agent_id' => $agent->id, 'cidr' => '10.9.0.0/24', 'queue_ping_only' => true]);
        $cred = Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 'pub']);
        $legacy = ['agent_id' => $agent->id, 'detected_method' => null, 'sysname' => null, 'ping_only' => false];
        DiscoveryCandidate::factory()->create(['ip' => '10.9.0.6'] + $legacy);
        DiscoveryCandidate::factory()->create(['ip' => '10.9.0.7'] + $legacy);
        DiscoveryCandidate::factory()->create(['ip' => '10.9.0.8', 'status' => DiscoveryStatus::Ignored] + $legacy);
        DiscoveryCandidate::factory()->create(['ip' => '10.9.0.9', 'status' => DiscoveryStatus::Approved] + $legacy);

        app(IngestAgentScan::class)($agent, ['subnets' => [[
            'subnet_id' => $subnet->id,
            'candidates' => [
                ['ip' => '10.9.0.6'],
                ['ip' => '10.9.0.7', 'sysname' => 'sw7', 'method' => 'snmp', 'credential_id' => $cred->id],
                ['ip' => '10.9.0.8'],
                ['ip' => '10.9.0.9'],
            ],
        ]]]);

        $this->assertTrue(DiscoveryCandidate::where('ip', '10.9.0.6')->sole()->ping_only);
        $seven = DiscoveryCandidate::where('ip', '10.9.0.7')->sole();
        $this->assertFalse($seven->ping_only);
        $this->assertSame(PollMethod::Snmp, $seven->detected_method);
        $this->assertSame('sw7', $seven->sysname);
        $this->assertFalse(DiscoveryCandidate::where('ip', '10.9.0.8')->sole()->ping_only);
        $this->assertFalse(DiscoveryCandidate::where('ip', '10.9.0.9')->sole()->ping_only);
        $this->assertDatabaseCount('discovery_candidates', 4);
    }

    public function test_an_agent_range_without_the_option_leaves_legacy_unidentified_candidates_alone(): void
    {
        $agent = Agent::factory()->create();
        $subnet = Subnet::factory()->create(['agent_id' => $agent->id, 'cidr' => '10.9.0.0/24']);
        DiscoveryCandidate::factory()->create(['ip' => '10.9.0.6', 'agent_id' => $agent->id, 'detected_method' => null, 'sysname' => null]);

        app(IngestAgentScan::class)($agent, ['subnets' => [['subnet_id' => $subnet->id, 'candidates' => [['ip' => '10.9.0.6']]]]]);

        $this->assertFalse(DiscoveryCandidate::where('ip', '10.9.0.6')->sole()->ping_only);
    }

    // --- Review queue + Add ---------------------------------------------------------------------

    public function test_the_queue_marks_ping_only_candidates(): void
    {
        DiscoveryCandidate::factory()->create(['ip' => '10.0.0.7', 'detected_method' => null, 'sysname' => null, 'ping_only' => true, 'mac' => '00:aa:00:00:00:07']);
        DiscoveryCandidate::factory()->create(['ip' => '10.0.0.8', 'detected_method' => PollMethod::Snmp]);

        $rows = collect($this->getJson('/api/discovery-candidates')->assertOk()->json('data'))->keyBy('ip');

        $this->assertTrue($rows['10.0.0.7']['ping_only']);
        $this->assertSame('00:aa:00:00:00:07', $rows['10.0.0.7']['mac']);
        $this->assertFalse($rows['10.0.0.8']['ping_only']);
    }

    public function test_adding_a_ping_only_candidate_makes_a_ping_monitored_device_on_its_subnets_map(): void
    {
        $map = Map::factory()->create();
        Subnet::factory()->create(['cidr' => '10.0.0.0/24', 'map_id' => $map->id, 'queue_ping_only' => true]);
        $candidate = DiscoveryCandidate::factory()->create([
            'ip' => '10.0.0.7', 'detected_method' => null, 'sysname' => null, 'ping_only' => true, 'status' => DiscoveryStatus::New,
        ]);

        $this->postJson("/api/discovery-candidates/{$candidate->id}/approve", ['placement' => 'bottom'])
            ->assertCreated()
            ->assertJsonPath('data.mgmt_ip', '10.0.0.7')
            ->assertJsonPath('data.name', '10.0.0.7')
            ->assertJsonPath('data.poll_method', 'none')
            ->assertJsonPath('data.credential_id', null);

        $device = Device::where('mgmt_ip', '10.0.0.7')->sole();
        $this->assertSame(PollMethod::None, $device->poll_method);
        $this->assertSame([$map->id], DeviceMapPosition::where('device_id', $device->id)->pluck('map_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame(DiscoveryStatus::Approved, $candidate->fresh()->status);
    }

    public function test_an_ssh_only_candidate_can_be_added_through_the_api(): void
    {
        $ssh = Credential::factory()->create(['type' => 'ssh', 'username' => 'backup']);
        $candidate = DiscoveryCandidate::factory()->create([
            'ip' => '10.0.0.9', 'detected_method' => null, 'matched_ssh_credential_id' => $ssh->id, 'status' => DiscoveryStatus::New,
        ]);

        $this->postJson("/api/discovery-candidates/{$candidate->id}/approve")
            ->assertCreated()
            ->assertJsonPath('data.poll_method', 'none');
    }

    public function test_an_unidentified_candidate_that_is_not_ping_only_is_still_rejected(): void
    {
        $candidate = DiscoveryCandidate::factory()->create(['ip' => '10.0.0.6', 'detected_method' => null, 'ping_only' => false]);

        $this->postJson("/api/discovery-candidates/{$candidate->id}/approve")->assertStatus(422);
        $this->assertDatabaseCount('devices', 0);
    }

    public function test_a_non_admin_cannot_add_a_ping_only_candidate(): void
    {
        $this->actingAs(User::factory()->create());
        $candidate = DiscoveryCandidate::factory()->create(['ip' => '10.0.0.7', 'detected_method' => null, 'ping_only' => true]);

        $this->postJson("/api/discovery-candidates/{$candidate->id}/approve")->assertForbidden();
        $this->assertDatabaseCount('devices', 0);
    }

    public function test_the_prune_command_keeps_ping_only_candidates(): void
    {
        DiscoveryCandidate::factory()->create(['ip' => '10.0.0.6', 'detected_method' => null]);
        DiscoveryCandidate::factory()->create(['ip' => '10.0.0.7', 'detected_method' => null, 'ping_only' => true]);

        $this->artisan('mymate:discovery:prune')->assertSuccessful();

        $this->assertDatabaseMissing('discovery_candidates', ['ip' => '10.0.0.6']);
        $this->assertDatabaseHas('discovery_candidates', ['ip' => '10.0.0.7']);
    }

    public function test_an_added_ping_only_host_gets_a_switch_port_suggestion_from_the_mac_tables(): void
    {
        $router = Device::factory()->create(['mgmt_ip' => '10.0.0.1']);
        $switch = Device::factory()->create(['mgmt_ip' => '10.0.0.2']);
        $port = NetworkInterface::factory()->create(['device_id' => $switch->id, 'if_index' => 7, 'name' => 'port7']);
        $this->arp($router, '10.0.0.50', '00:aa:00:00:00:50');
        DB::table('fdb_entries')->insert(['device_id' => $switch->id, 'interface_id' => $port->id, 'mac' => '00:aa:00:00:00:50', 'vlan' => 1, 'seen_at' => now()]);

        $candidate = DiscoveryCandidate::factory()->create(['ip' => '10.0.0.50', 'detected_method' => null, 'sysname' => null, 'ping_only' => true]);
        $this->postJson("/api/discovery-candidates/{$candidate->id}/approve")->assertCreated();
        $host = Device::where('mgmt_ip', '10.0.0.50')->sole();

        $this->assertSame(1, app(SuggestHostLinks::class)());
        $s = LinkSuggestion::sole();
        $this->assertSame('fdb', $s->protocol);
        $ends = [[$s->a_device_id, $s->a_interface_id], [$s->b_device_id, $s->b_interface_id]];
        $this->assertContains([$switch->id, $port->id], $ends);
        $this->assertContains([$host->id, null], $ends);
    }

    // --- Subnet setting -------------------------------------------------------------------------

    public function test_the_subnet_api_sets_and_reports_the_option(): void
    {
        $id = $this->postJson('/api/subnets', ['cidr' => '10.70.0.0/24'])
            ->assertCreated()
            ->assertJsonPath('data.queue_ping_only', false)
            ->json('data.id');

        $this->patchJson("/api/subnets/{$id}", ['queue_ping_only' => true])
            ->assertOk()
            ->assertJsonPath('data.queue_ping_only', true);
        $this->assertTrue(Subnet::findOrFail($id)->queue_ping_only);

        $this->postJson('/api/subnets', ['cidr' => '10.71.0.0/24', 'queue_ping_only' => true])
            ->assertCreated()
            ->assertJsonPath('data.queue_ping_only', true);

        $this->patchJson("/api/subnets/{$id}", ['queue_ping_only' => 'sometimes'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('queue_ping_only');
    }

    public function test_a_non_admin_cannot_change_the_option(): void
    {
        $subnet = Subnet::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->patchJson("/api/subnets/{$subnet->id}", ['queue_ping_only' => true])->assertForbidden();
        $this->assertFalse($subnet->fresh()->queue_ping_only);
    }
}
