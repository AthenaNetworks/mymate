<?php

namespace Tests\Feature;

use App\Actions\Devices\CreateDevice;
use App\Actions\Syslog\ConfigureDeviceSyslog;
use App\Jobs\ConfigureDeviceSyslogJob;
use App\Models\Agent;
use App\Models\Credential;
use App\Models\Device;
use App\Models\User;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsClientException;
use App\Support\SyslogSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeRouterOsClient;
use Tests\Support\FakeRouterOsConnection;
use Tests\TestCase;

/** Automatic syslog setup on MikroTik devices over the RouterOS API (FR-43, Phase 62). */
class SyslogSetupTest extends TestCase
{
    use RefreshDatabase;

    private function settings(?string $address = '10.178.0.49', bool $auto = false, int $port = 514): void
    {
        app(SyslogSettings::class)->save(['advertise_address' => $address, 'advertise_port' => $port, 'auto_setup' => $auto]);
    }

    /** An SNMP-polled MikroTik with its API login in the separate RouterOS slot, like dmz01. */
    private function mikrotik(array $attrs = []): Device
    {
        return Device::factory()->create([
            'mgmt_ip' => '10.178.0.254',
            'poll_method' => 'snmp',
            'credential_id' => Credential::factory()->create()->id,
            'routeros_credential_id' => Credential::factory()->routeros()->create()->id,
        ] + $attrs);
    }

    private function fake(array $replies): FakeRouterOsClient
    {
        $fake = new FakeRouterOsClient($replies);
        $this->app->instance(RouterOsClient::class, $fake);

        return $fake;
    }

    private function conn(FakeRouterOsClient $fake): FakeRouterOsConnection
    {
        return $fake->opened[0];
    }

    /** @return list<array{command:string, params:array<string,string>}> */
    private function writes(FakeRouterOsConnection $conn): array
    {
        return array_values(array_filter($conn->queries, fn ($q) => ! str_ends_with($q['command'], '/print')));
    }

    public function test_enable_adds_the_action_and_the_four_topics(): void
    {
        $this->settings();
        $device = $this->mikrotik();
        $fake = $this->fake([
            '/ip/address/print' => [['address' => '10.178.0.254/24', 'interface' => 'ether1']],
            '/system/logging/action/add' => [['ret' => '*5']],
        ]);

        $result = app(ConfigureDeviceSyslog::class)($device, true);

        $this->assertSame('configured', $result['status']);
        $writes = $this->writes($this->conn($fake));
        $this->assertSame('/system/logging/action/add', $writes[0]['command']);
        $this->assertSame([
            'name' => 'mymate', 'target' => 'remote', 'remote' => '10.178.0.49', 'remote-port' => '514',
            'syslog-facility' => 'daemon', 'src-address' => '10.178.0.254', 'remote-log-format' => 'syslog',
        ], $writes[0]['params']);
        $this->assertSame(['info', 'warning', 'error', 'critical'], array_column(array_column(array_slice($writes, 1), 'params'), 'topics'));
        $this->assertSame('configured', $device->fresh()->syslog_setup_status);
        $this->assertStringContainsString('from 10.178.0.254', $device->fresh()->syslog_setup_message);
        $this->assertTrue($this->conn($fake)->closed);
    }

    public function test_enable_is_idempotent_it_updates_the_existing_action_and_adds_only_missing_topics(): void
    {
        $this->settings();
        $device = $this->mikrotik();
        $fake = $this->fake([
            '/system/logging/action/print' => [['.id' => '*1', 'name' => 'memory'], ['.id' => '*9', 'name' => 'mymate']],
            '/system/logging/print' => [
                ['.id' => '*20', 'topics' => 'info', 'action' => 'mymate'],
                ['.id' => '*21', 'topics' => 'error', 'action' => 'mymate'],
                ['.id' => '*2', 'topics' => 'warning', 'action' => 'memory'], // the operator's own, not ours
            ],
        ]);

        app(ConfigureDeviceSyslog::class)($device, true);

        $writes = $this->writes($this->conn($fake));
        $this->assertSame('/system/logging/action/set', $writes[0]['command']);
        $this->assertSame('*9', $writes[0]['params']['.id']);
        $this->assertSame(['warning', 'critical'], array_values(array_column(array_column(array_slice($writes, 1), 'params'), 'topics')));
    }

    public function test_older_routeros_falls_back_to_bsd_syslog(): void
    {
        $this->settings();
        $device = $this->mikrotik();
        $fake = $this->fake([
            '/system/logging/action/add' => fn (array $p) => isset($p['remote-log-format'])
                ? [['message' => 'unknown parameter remote-log-format']]
                : [['ret' => '*5']],
        ]);

        $result = app(ConfigureDeviceSyslog::class)($device, true);

        $this->assertSame('configured', $result['status']);
        $adds = array_values(array_filter($this->conn($fake)->queries, fn ($q) => $q['command'] === '/system/logging/action/add'));
        $this->assertCount(2, $adds);
        $this->assertSame('yes', $adds[1]['params']['bsd-syslog']);
        $this->assertArrayNotHasKey('remote-log-format', $adds[1]['params']);
    }

    public function test_a_management_ip_that_isnt_on_the_router_is_not_pinned_as_source(): void
    {
        $this->settings();
        $device = $this->mikrotik(['mgmt_ip' => '203.0.113.7']); // NAT'd
        $fake = $this->fake(['/ip/address/print' => [['address' => '192.168.88.1/24']]]);

        $result = app(ConfigureDeviceSyslog::class)($device, true);

        $this->assertSame('configured', $result['status']);
        $this->assertArrayNotHasKey('src-address', $this->writes($this->conn($fake))[0]['params']);
        $this->assertStringContainsString('Senders tab', $result['message']);
    }

    public function test_a_read_only_login_is_reported_plainly(): void
    {
        $this->settings();
        $device = $this->mikrotik();
        $this->fake(['/system/logging/action/add' => [['message' => 'not enough permissions (9)']]]);

        $result = app(ConfigureDeviceSyslog::class)($device, true);

        $this->assertSame('failed', $result['status']);
        $this->assertStringContainsString("can't write config", $device->fresh()->syslog_setup_message);
    }

    public function test_an_unreachable_api_port_is_reported(): void
    {
        $this->settings();
        $device = $this->mikrotik();
        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([], new RouterOsClientException('Connection timed out')));

        $result = app(ConfigureDeviceSyslog::class)($device, true);

        $this->assertSame('failed', $result['status']);
        $this->assertStringContainsString("Couldn't reach the RouterOS API on 10.178.0.254:8728", $result['message']);
    }

    public function test_disable_removes_only_what_my_mate_added(): void
    {
        $device = $this->mikrotik(['syslog_setup_status' => 'configured']);
        $fake = $this->fake([
            '/system/logging/print' => [
                ['.id' => '*20', 'topics' => 'info', 'action' => 'mymate'],
                ['.id' => '*2', 'topics' => 'info', 'action' => 'memory'],
            ],
            '/system/logging/action/print' => [['.id' => '*1', 'name' => 'memory'], ['.id' => '*9', 'name' => 'mymate']],
        ]);

        $result = app(ConfigureDeviceSyslog::class)($device, false);

        $this->assertSame('removed', $result['status']);
        $this->assertSame([
            ['command' => '/system/logging/remove', 'params' => ['.id' => '*20']],
            ['command' => '/system/logging/action/remove', 'params' => ['.id' => '*9']],
        ], $this->writes($this->conn($fake)));
        $this->assertNull($device->fresh()->syslog_setup_status);
    }

    public function test_ineligible_devices_get_a_reason(): void
    {
        $this->settings(null);
        $this->assertStringContainsString('syslog address', ConfigureDeviceSyslog::ineligibleReason($this->mikrotik()));

        $this->settings();
        $snmpOnly = Device::factory()->create(['credential_id' => Credential::factory()->create()->id, 'routeros_credential_id' => null]);
        $this->assertStringContainsString('No RouterOS API login', ConfigureDeviceSyslog::ineligibleReason($snmpOnly));

        $behindAgent = $this->mikrotik(['mgmt_ip' => '10.1.1.1', 'agent_id' => Agent::factory()->create()->id]);
        $this->assertStringContainsString('remote agent', ConfigureDeviceSyslog::ineligibleReason($behindAgent));

        // A RouterOS-polled device uses its poll credential.
        $polled = Device::factory()->create(['mgmt_ip' => '10.2.2.2', 'poll_method' => 'routeros', 'credential_id' => Credential::factory()->routeros()->create()->id]);
        $this->assertNull(ConfigureDeviceSyslog::ineligibleReason($polled));
    }

    public function test_setup_endpoint_queues_eligible_devices_and_explains_the_rest(): void
    {
        Queue::fake();
        $this->actingAsUser();
        $this->settings();
        $ok = $this->mikrotik();
        $no = Device::factory()->create(['credential_id' => Credential::factory()->create()->id]);

        $this->postJson('/api/syslog/setup', ['device_ids' => [$ok->id, $no->id], 'action' => 'enable'])
            ->assertStatus(202)
            ->assertJsonPath('queued', [$ok->id])
            ->assertJsonPath('skipped.0.id', $no->id);

        Queue::assertPushed(ConfigureDeviceSyslogJob::class, fn ($job) => $job->deviceId === $ok->id && $job->enable);
        Queue::assertPushed(ConfigureDeviceSyslogJob::class, 1);
        $this->assertSame('pending', $ok->fresh()->syslog_setup_status);
        $this->getJson("/api/devices/{$ok->id}")->assertJsonPath('data.syslog_setup_status', 'pending');
    }

    public function test_disable_doesnt_need_the_syslog_address(): void
    {
        Queue::fake();
        $this->actingAsUser();
        $this->settings(null);
        $device = $this->mikrotik();

        $this->postJson('/api/syslog/setup', ['device_ids' => [$device->id], 'action' => 'disable'])
            ->assertStatus(202)->assertJsonPath('queued', [$device->id]);
    }

    public function test_the_job_runs_the_action(): void
    {
        $this->settings();
        $device = $this->mikrotik();
        $this->fake([]);

        ConfigureDeviceSyslogJob::dispatchSync($device->id, true);

        $this->assertSame('configured', $device->fresh()->syslog_setup_status);
    }

    public function test_settings_round_trip_and_validation(): void
    {
        $this->actingAsUser();
        $this->getJson('/api/syslog/settings')->assertOk()
            ->assertJsonPath('advertise_address', null)->assertJsonPath('advertise_port', 514)->assertJsonPath('auto_setup', false);

        $this->putJson('/api/syslog/settings', ['advertise_address' => '10.178.0.49', 'advertise_port' => 514, 'auto_setup' => true])->assertOk();
        $this->getJson('/api/syslog/settings')->assertJsonPath('advertise_address', '10.178.0.49')->assertJsonPath('auto_setup', true);

        $this->putJson('/api/syslog/settings', ['advertise_address' => 'mymate.example.com', 'advertise_port' => 514, 'auto_setup' => true])->assertStatus(422);
        $this->putJson('/api/syslog/settings', ['advertise_address' => null, 'advertise_port' => 70000, 'auto_setup' => false])->assertStatus(422);
    }

    public function test_only_admins_change_settings_or_run_setup(): void
    {
        $this->settings();
        $device = $this->mikrotik();
        $this->actingAs(User::factory()->create()); // viewer

        $this->getJson('/api/syslog/settings')->assertOk();
        $this->putJson('/api/syslog/settings', ['advertise_address' => null, 'advertise_port' => 514, 'auto_setup' => false])->assertForbidden();
        $this->postJson('/api/syslog/setup', ['device_ids' => [$device->id], 'action' => 'enable'])->assertForbidden();
    }

    public function test_new_devices_are_set_up_only_when_auto_setup_is_on(): void
    {
        Queue::fake();
        $routeros = Credential::factory()->routeros()->create();

        $this->settings(auto: false);
        app(CreateDevice::class)(['name' => 'a', 'mgmt_ip' => '10.3.3.1', 'poll_method' => 'routeros', 'credential_id' => $routeros->id]);
        Queue::assertNotPushed(ConfigureDeviceSyslogJob::class);

        $this->settings(auto: true);
        $device = app(CreateDevice::class)(['name' => 'b', 'mgmt_ip' => '10.3.3.2', 'poll_method' => 'routeros', 'credential_id' => $routeros->id]);
        Queue::assertPushed(ConfigureDeviceSyslogJob::class, fn ($job) => $job->deviceId === $device->id && $job->enable);

        // an SNMP-only device is left alone even with auto setup on
        app(CreateDevice::class)(['name' => 'c', 'mgmt_ip' => '10.3.3.3', 'poll_method' => 'snmp', 'credential_id' => Credential::factory()->create()->id]);
        Queue::assertPushed(ConfigureDeviceSyslogJob::class, 1);
    }
}
