<?php

namespace Tests\Feature\Tools;

use App\Jobs\Tools\RunLookingGlassJob;
use App\Models\Agent;
use App\Models\Credential;
use App\Models\Device;
use App\Models\User;
use App\Services\LookingGlass\LookingGlass;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsClientException;
use App\Services\Tools\ToolRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeRouterOsClient;
use Tests\TestCase;

/** The router looking glass (FR-45, Phase 64). */
class LookingGlassTest extends TestCase
{
    use RefreshDatabase;

    private function router(array $attrs = []): Device
    {
        return Device::factory()->create($attrs + [
            'name' => 'bdr1',
            'mgmt_ip' => '10.0.0.1',
            'credential_id' => Credential::factory()->create()->id, // SNMP for polling
            'routeros_credential_id' => Credential::factory()->routeros()->create()->id,
            'looking_glass' => true,
        ]);
    }

    /** @param  array<string, mixed>  $replies */
    private function fakeRouter(array $replies): FakeRouterOsClient
    {
        $fake = new FakeRouterOsClient($replies);
        $this->app->instance(RouterOsClient::class, $fake);

        return $fake;
    }

    /** Start a command through the API and run its job inline; returns the finished run. */
    private function runCommand(Device $router, array $body): array
    {
        Queue::fake();
        $id = $this->postJson('/api/tools/looking-glass', ['device_id' => $router->id] + $body)->assertStatus(202)->json('run_id');
        $job = Queue::pushed(RunLookingGlassJob::class)->last();
        app()->call([$job, 'handle']);

        return $this->getJson("/api/tools/runs/{$id}")->assertOk()->json();
    }

    public function test_ping_from_the_router(): void
    {
        $router = $this->router();
        $router->save();
        $fake = $this->fakeRouter(['/tool/ping' => [
            ['seq' => '0', 'host' => '1.1.1.1', 'size' => '56', 'ttl' => '58', 'time' => '12ms345us', 'sent' => '1', 'received' => '1', 'packet-loss' => '0'],
            ['seq' => '1', 'host' => '1.1.1.1', 'status' => 'timeout', 'sent' => '2', 'received' => '1', 'packet-loss' => '50', 'min-rtt' => '12ms345us', 'avg-rtt' => '12ms345us', 'max-rtt' => '12ms345us'],
        ]]);
        $this->actingAs(User::factory()->create(['is_admin' => false])); // an operator action

        $run = $this->runCommand($router, ['command' => 'ping', 'target' => '1.1.1.1', 'count' => 2]);

        $this->assertSame('done', $run['status']);
        $r = $run['result'];
        $this->assertSame('bdr1', $r['router']);
        $this->assertSame(12.345, $r['replies'][0]['time_ms']);
        $this->assertSame('timeout', $r['replies'][1]['status']);
        $this->assertSame(50, $r['loss_pct']);
        $this->assertSame(['address' => '1.1.1.1', 'count' => '2'], $fake->opened[0]->queries[0]['params']);
        $this->assertSame(75, $fake->targets[0]->readTimeout);
        $this->assertTrue($fake->opened[0]->closed);
        $this->assertFalse(Cache::lock(RunLookingGlassJob::lockName($router->id), 1)->get() === false, 'the router lock was given back');
    }

    public function test_traceroute_keeps_the_last_snapshot_and_stops_at_the_target(): void
    {
        $router = $this->router();
        $router->save();
        $this->fakeRouter(['/tool/traceroute' => [
            ['.section' => '0', 'address' => '10.0.0.254', 'loss' => '0', 'last' => '1ms'],
            ['.section' => '1', 'address' => '10.0.0.254', 'loss' => '0', 'last' => '1ms', 'avg' => '1ms', 'best' => '1ms', 'worst' => '1ms'],
            ['.section' => '1', 'address' => '', 'loss' => '100', 'last' => 'timeout'],
            ['.section' => '1', 'address' => '1.1.1.1', 'loss' => '0', 'last' => '9ms', 'avg' => '9ms'],
            ['.section' => '1', 'address' => '', 'loss' => '100', 'last' => 'timeout'],
        ]]);
        $this->actingAsUser();

        $r = $this->runCommand($router, ['command' => 'traceroute', 'target' => '1.1.1.1'])['result'];

        $this->assertTrue($r['reached']);
        $this->assertSame([1, 2, 3], array_column($r['hops'], 'hop'));
        $this->assertSame(['10.0.0.254', null, '1.1.1.1'], array_column($r['hops'], 'address'));
        $this->assertNull($r['hops'][1]['last_ms']);
        $this->assertEquals(9, $r['hops'][2]['last_ms']);
    }

    public function test_route_lookup_asks_for_every_covering_prefix_in_one_query_and_takes_the_longest(): void
    {
        $router = $this->router();
        $router->save();
        $fake = $this->fakeRouter(['/routing/route/print' => [
            ['dst-address' => '0.0.0.0/0', 'gateway' => '203.0.113.1', 'distance' => '20', 'active' => 'true', 'bgp' => 'true'],
            ['dst-address' => '1.1.1.0/24', 'gateway' => '203.0.113.9', 'distance' => '20', 'bgp' => 'true', 'belongs-to' => 'bgp-IP-203.0.113.9',
                'bgp.as-path' => '64500,13335', 'bgp.local-pref' => '100', 'bgp.communities' => '64500:100', 'bgp.something-new' => 'x'],
            ['dst-address' => '1.1.1.0/24', 'gateway' => '203.0.113.1', 'distance' => '20', 'active' => 'true', 'bgp' => 'true', 'belongs-to' => 'bgp-IP-203.0.113.1',
                'bgp.as-path' => '64501,13335', 'routing-table' => 'main'],
        ]]);
        $this->actingAsUser();

        $r = $this->runCommand($router, ['command' => 'route', 'target' => '1.1.1.1'])['result'];

        $this->assertSame('1.1.1.0/24', $r['prefix']);
        $this->assertCount(2, $r['paths']);
        $this->assertTrue($r['paths'][0]['active']); // the active path first
        $this->assertSame('203.0.113.1', $r['paths'][0]['gateway']);
        $this->assertSame('BGP', $r['paths'][0]['protocol']);
        $second = collect($r['paths'][1]['bgp'])->pluck('value', 'label')->all();
        $this->assertSame(['AS path' => '64500,13335', 'Local preference' => '100', 'Communities' => '64500:100', 'something-new' => 'x'], $second);

        $q = $fake->opened[0]->queries[0];
        $this->assertTrue($q['or']);
        $this->assertCount(33, $q['where']); // /32 down to /0
        $this->assertSame(['dst-address', '1.1.1.1/32'], $q['where'][0]);
        $this->assertSame(['dst-address', '1.1.0.0/16'], $q['where'][16]);
        $this->assertSame(['dst-address', '0.0.0.0/0'], $q['where'][32]);
    }

    public function test_route_lookup_by_prefix_and_ipv6_and_routeros_6(): void
    {
        $this->assertSame(['2001:db8::/32'], LookingGlass::coveringPrefixes('2001:db8:1::/32'));
        $this->assertCount(129, LookingGlass::coveringPrefixes('2001:db8::1'));
        $this->assertSame('2001:db8::/32', LookingGlass::coveringPrefixes('2001:db8:ffff::1')[96]);

        $router = $this->router();
        $router->save();
        $this->fakeRouter(['/routing/route/print' => [['message' => 'no such command']]]);
        $this->actingAsUser();

        $run = $this->runCommand($router, ['command' => 'route', 'target' => '10.9.0.0/16']);
        $this->assertSame('failed', $run['status']);
        $this->assertSame('Route lookup needs RouterOS 7.', $run['error']);
    }

    public function test_bgp_summary_lists_sessions_and_peers_without_one(): void
    {
        $router = $this->router();
        $router->save();
        $this->fakeRouter([
            '/routing/bgp/session/print' => [
                ['name' => 'UPSTREAM-1', 'remote.address' => '203.0.113.1', 'remote.as' => '64500', 'local.role' => 'ebgp', 'established' => 'true', 'uptime' => '3d4h', 'prefix-count' => '950000'],
                ['name' => 'IX-1', 'remote.address' => '198.51.100.1', 'remote.as' => '64501', 'last-stopped' => '2026-11-28 03:43:00', 'prefix-count' => '0'],
            ],
            '/routing/bgp/connection/print' => [
                ['name' => 'UPSTREAM', 'remote.address' => '203.0.113.1/32', 'remote.as' => '64500'],
                ['name' => 'IX', 'remote.address' => '198.51.100.1/32', 'remote.as' => '64501'],
                ['name' => 'OLD', 'remote.address' => '192.0.2.9/32', 'remote.as' => '64502', 'disabled' => 'true'],
            ],
        ]);
        $this->actingAsUser();

        $peers = $this->runCommand($router, ['command' => 'bgp'])['result']['peers'];

        $this->assertSame(['UPSTREAM-1', 'IX-1', 'OLD'], array_column($peers, 'name'));
        $this->assertSame(['established', 'down', 'disabled'], array_column($peers, 'state'));
        $this->assertSame(950000, $peers[0]['prefixes']);
        $this->assertSame('192.0.2.9', $peers[2]['remote_address']);
    }

    public function test_router_errors_come_back_as_a_failed_run(): void
    {
        $router = $this->router();
        $router->save();
        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([], new RouterOsClientException('Connection timed out')));
        $this->actingAsUser();

        $run = $this->runCommand($router, ['command' => 'bgp']);
        $this->assertSame('failed', $run['status']);
        $this->assertStringContainsString("Couldn't reach the RouterOS API on 10.0.0.1:8728", $run['error']);

        $this->fakeRouter(['/tool/ping' => [['message' => 'not enough permissions (9)']]]);
        $run = $this->runCommand($router, ['command' => 'ping', 'target' => '1.1.1.1']);
        $this->assertStringContainsString('lacks the permission', $run['error']);
    }

    public function test_only_enabled_ready_routers_and_valid_targets_are_accepted(): void
    {
        Queue::fake();
        $this->actingAsUser();
        $off = $this->router(['looking_glass' => false]);
        $off->save();
        $this->postJson('/api/tools/looking-glass', ['device_id' => $off->id, 'command' => 'bgp'])
            ->assertUnprocessable()->assertJsonValidationErrors('device_id');

        $behindAgent = $this->router(['agent_id' => Agent::factory()->create()->id, 'name' => 'remote', 'mgmt_ip' => '10.0.0.9']);
        $behindAgent->save();
        $this->postJson('/api/tools/looking-glass', ['device_id' => $behindAgent->id, 'command' => 'bgp'])
            ->assertUnprocessable()->assertJsonValidationErrors('device_id');

        $router = $this->router(['mgmt_ip' => '10.0.0.2']);
        $router->save();
        foreach ([
            ['command' => 'ping', 'target' => '1.1.1.1; /system reboot'],
            ['command' => 'ping', 'target' => '1.1.1.1', 'count' => 50],
            ['command' => 'route', 'target' => 'example.com'],
            ['command' => 'route', 'target' => '10.0.0.0/40'],
            ['command' => 'reboot'],
        ] as $bad) {
            $this->postJson('/api/tools/looking-glass', ['device_id' => $router->id] + $bad)->assertUnprocessable();
        }
        Queue::assertNothingPushed();

        // A prefix is normalised to its network before it reaches the router.
        $this->postJson('/api/tools/looking-glass', ['device_id' => $router->id, 'command' => 'route', 'target' => '10.9.8.7/16'])->assertStatus(202);
        Queue::assertPushed(RunLookingGlassJob::class, fn ($j) => $j->target === '10.9.0.0/16');
    }

    public function test_one_command_per_router_at_a_time(): void
    {
        Queue::fake();
        $this->actingAsUser();
        $router = $this->router();
        $router->save();

        $this->postJson('/api/tools/looking-glass', ['device_id' => $router->id, 'command' => 'bgp'])->assertStatus(202);
        $this->postJson('/api/tools/looking-glass', ['device_id' => $router->id, 'command' => 'bgp'])->assertStatus(429);

        // Once the job finishes (here: fails to connect), the router is free again.
        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([], new RouterOsClientException('down')));
        app()->call([Queue::pushed(RunLookingGlassJob::class)->first(), 'handle']);
        $this->postJson('/api/tools/looking-glass', ['device_id' => $router->id, 'command' => 'bgp'])->assertStatus(202);
    }

    public function test_router_list_and_who_may_enable_a_router(): void
    {
        $on = $this->router(['name' => 'a-on']);
        $on->save();
        $candidate = $this->router(['name' => 'b-candidate', 'mgmt_ip' => '10.0.0.3', 'looking_glass' => false]);
        $candidate->save();
        $snmpOnly = Device::factory()->create(['name' => 'c-snmp', 'credential_id' => Credential::factory()->create()->id]);

        // An operator sees only the enabled routers, and can't enable one.
        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->assertSame(['a-on'], array_column($this->getJson('/api/tools/looking-glass/routers')->assertOk()->json('data'), 'name'));
        $this->putJson("/api/devices/{$candidate->id}/looking-glass", ['enabled' => true])->assertForbidden();

        // An admin also sees every router My Mate could use, and switches them on and off.
        $this->actingAsUser();
        $rows = collect($this->getJson('/api/tools/looking-glass/routers')->assertOk()->json('data'))->keyBy('name');
        $this->assertSame(['a-on', 'b-candidate'], $rows->keys()->all()); // never the SNMP-only device
        $this->assertTrue($rows['a-on']['ready']);
        $this->assertFalse($rows['b-candidate']['enabled']);

        $this->putJson("/api/devices/{$candidate->id}/looking-glass", ['enabled' => true])->assertOk()->assertJson(['enabled' => true, 'reason' => null]);
        $this->assertTrue($candidate->fresh()->looking_glass);
        $this->assertFalse($snmpOnly->fresh()->looking_glass);
    }

    public function test_signed_out_and_restricted_users_get_nothing(): void
    {
        $this->getJson('/api/tools/looking-glass/routers')->assertUnauthorized();
        $this->postJson('/api/tools/looking-glass', ['device_id' => 1, 'command' => 'bgp'])->assertUnauthorized();

        $this->actingAs(User::factory()->create(['is_admin' => false, 'restricted' => true]));
        $this->getJson('/api/tools/looking-glass/routers')->assertForbidden();
    }

    public function test_time_parsing(): void
    {
        $this->assertSame(12.345, LookingGlass::ms('12ms345us'));
        $this->assertSame(1200.0, LookingGlass::ms('1s200ms'));
        $this->assertSame(0.85, LookingGlass::ms('850us'));
        $this->assertNull(LookingGlass::ms('timeout'));
        $this->assertNull(LookingGlass::ms(''));
    }

    public function test_the_lock_is_freed_and_the_run_closed_when_the_job_dies(): void
    {
        $router = $this->router();
        $router->save();
        $lock = Cache::lock(RunLookingGlassJob::lockName($router->id), 150);
        $lock->get();
        ToolRun::start('run-1', 'looking-glass', 'bgp', 1, ['command' => 'bgp']);

        (new RunLookingGlassJob('run-1', $router->id, 'bgp', null, 5, $lock->owner()))->failed(new \RuntimeException('timeout'));

        $this->assertTrue(Cache::lock(RunLookingGlassJob::lockName($router->id), 1)->get());
        $this->assertSame('failed', ToolRun::get('run-1')['status']);
    }
}
