<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Enums\AgentStatus;
use App\Enums\AlertCondition;
use App\Enums\PollMethod;
use App\Enums\BackupStatus;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Enums\DiscoveryStatus;
use App\Enums\UpgradeStatus;
use App\Models\Agent;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\MaintenanceWindow;
use App\Models\DiscoveryCandidate;
use App\Models\Link;
use App\Models\Map;
use App\Models\NetworkInterface;
use App\Models\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class EvaluateAlertsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string,mixed>  $params
     * @param  array<string,mixed>|null  $scope
     */
    private function policyWithSlack(AlertCondition $condition, array $params = [], ?array $scope = null): AlertPolicy
    {
        $transport = AlertTransport::factory()->create(); // slack webhook
        $policy = AlertPolicy::factory()->create(['condition' => $condition, 'params' => $params, 'scope' => $scope]);
        $policy->transports()->attach($transport);

        return $policy;
    }

    public function test_probe_down_fires_and_resolves_when_it_recovers(): void
    {
        Http::fake();
        $policy = $this->policyWithSlack(AlertCondition::ProbeDown);
        $device = \App\Models\Device::factory()->create(['name' => 'PORTAL']);
        $probe = \App\Models\Probe::factory()->create([
            'device_id' => $device->id, 'name' => 'Web UI', 'status' => DeviceStatus::Down, 'message' => 'HTTP 503',
        ]);

        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', [
            'alert_policy_id' => $policy->id,
            'dedupe_key' => "device:{$device->id}:probe:{$probe->id}",
            'status' => 'firing',
        ]);

        // Probe recovers -> the event resolves. (status is a result column, not mass-assignable.)
        $probe->forceFill(['status' => DeviceStatus::Up])->save();
        app(EvaluateAlerts::class)();
        $this->assertSame('resolved', AlertEvent::firstOrFail()->status);
    }

    public function test_a_generic_webhook_gets_structured_fields_to_pair_the_recovery(): void
    {
        Http::fake();
        config(['app.url' => 'https://mate.example.test']);
        $slack = AlertTransport::factory()->create(['config' => ['webhook_url' => 'https://slack.example.test/s']]);
        $hook = AlertTransport::factory()->create(['type' => 'webhook', 'config' => ['webhook_url' => 'https://hook.example.test/w']]);
        $policy = AlertPolicy::factory()->create(['name' => 'Core down', 'condition' => AlertCondition::DeviceDown]);
        $policy->transports()->attach([$slack->id, $hook->id]);
        $device = Device::factory()->create(['name' => 'CPE1', 'status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();
        $device->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();

        $hooks = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => $r->url() === 'https://hook.example.test/w')->values();
        $this->assertCount(2, $hooks);
        [$fire, $clear] = [$hooks[0]->data(), $hooks[1]->data()];
        $this->assertSame('alert.firing', $fire['event']);
        $this->assertSame('mymate', $fire['source']);
        $this->assertSame('https://mate.example.test', $fire['instance']);
        $this->assertSame("device:{$device->id}", $fire['alert']['dedupe_key']);
        $this->assertSame('firing', $fire['alert']['status']);
        $this->assertSame(['id' => $policy->id, 'name' => 'Core down', 'condition' => 'device_down'], $fire['policy']);
        $this->assertStringContainsString('CPE1', $fire['text']);
        $this->assertSame('alert.resolved', $clear['event']);
        $this->assertSame('resolved', $clear['alert']['status']);
        $this->assertSame($fire['alert']['id'], $clear['alert']['id']);
        $this->assertNotNull($clear['alert']['resolved_at']);
        $this->assertStringStartsWith('✅ Resolved', $clear['text']);

        // Chat webhooks still get only the text.
        $chat = collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => $r->url() === 'https://slack.example.test/s');
        $this->assertCount(2, $chat);
        $chat->each(fn ($r) => $this->assertSame(['text'], array_keys($r->data())));
    }

    public function test_nocgenie_gets_the_device_and_pairs_the_recovery_on_policy_and_dedupe_key(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Accepted.'], 202)]);
        config(['app.url' => 'https://mate.example.test']);
        $ng = AlertTransport::factory()->create(['type' => 'nocgenie', 'config' => ['nocgenie_token' => 'T']]);
        $policy = AlertPolicy::factory()->create(['name' => 'Core down', 'condition' => AlertCondition::DeviceDown]);
        $policy->transports()->attach($ng->id);
        $site = Site::factory()->create(['name' => 'SYD1']);
        $device = Device::factory()->create([
            'name' => 'CORE1', 'mgmt_ip' => '10.0.0.1', 'status' => DeviceStatus::Down, 'device_type' => DeviceType::Router,
            'vendor' => 'MikroTik', 'model' => 'CCR2004', 'site_id' => $site->id,
        ]);

        app(EvaluateAlerts::class)();
        $device->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();

        $sent = collect(Http::recorded())->map(fn ($r) => $r[0]->data())->values();
        $this->assertCount(2, $sent);
        [$fire, $clear] = [$sent[0], $sent[1]];
        $this->assertSame('alert.firing', $fire['event']);
        $this->assertSame([
            'id' => $device->id, 'name' => 'CORE1', 'mgmt_ip' => '10.0.0.1', 'type' => 'router', 'vendor' => 'MikroTik',
            'model' => 'CCR2004', 'site' => 'SYD1', 'url' => "https://mate.example.test/devices/{$device->id}",
        ], $fire['device']);
        $this->assertSame(0, $fire['sustained_minutes']);
        $this->assertArrayNotHasKey('interface', $fire);
        // NOCgenie keys on policy.id + alert.dedupe_key, so both must ride on the recovery too.
        $this->assertSame('alert.resolved', $clear['event']);
        $this->assertSame($fire['policy']['id'], $clear['policy']['id']);
        $this->assertSame("device:{$device->id}", $clear['alert']['dedupe_key']);
        $this->assertSame('CORE1', $clear['device']['name']);
        $this->assertTrue(AlertEvent::firstOrFail()->delivered); // set by the queued job once NOCgenie took it
    }

    public function test_an_interface_alert_names_the_interface_for_a_webhook(): void
    {
        Http::fake();
        $hook = AlertTransport::factory()->create(['type' => 'webhook', 'config' => ['webhook_url' => 'https://hook.example.test/w']]);
        AlertPolicy::factory()->create(['condition' => AlertCondition::InterfaceDown])->transports()->attach($hook->id);
        $device = Device::factory()->create(['name' => 'AGG1', 'status' => DeviceStatus::Up]);
        NetworkInterface::factory()->for($device)->create(['name' => 'ether5', 'oper_status' => 'down']);

        app(EvaluateAlerts::class)();

        $body = collect(Http::recorded())->map(fn ($r) => $r[0]->data())->firstOrFail();
        $this->assertSame('AGG1', $body['device']['name']);
        $this->assertSame(['name' => 'ether5'], $body['interface']);
    }

    public function test_probe_slow_fires_over_the_threshold_and_resolves_under_it(): void
    {
        Http::fake();
        $policy = $this->policyWithSlack(AlertCondition::ProbeSlow, ['threshold' => 100]);
        $device = \App\Models\Device::factory()->create();
        $probe = \App\Models\Probe::factory()->create(['device_id' => $device->id, 'status' => DeviceStatus::Up, 'latency_ms' => 250]);

        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', [
            'alert_policy_id' => $policy->id,
            'dedupe_key' => "device:{$device->id}:probe:{$probe->id}:slow",
            'status' => 'firing',
        ]);

        $probe->forceFill(['latency_ms' => 20])->save();
        app(EvaluateAlerts::class)();
        $this->assertSame('resolved', AlertEvent::firstOrFail()->status);
    }

    public function test_device_down_fires_dedupes_resolves_and_delivers(): void
    {
        Http::fake();
        $policy = $this->policyWithSlack(AlertCondition::DeviceDown);
        $device = Device::factory()->create(['name' => 'CPE1', 'status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', [
            'alert_policy_id' => $policy->id, 'dedupe_key' => "device:{$device->id}", 'status' => 'firing', 'delivered' => true,
        ]);
        Http::assertSentCount(1);

        // Re-run while still down: no duplicate event, no extra delivery.
        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::count());
        Http::assertSentCount(1);

        // Recovery resolves the event.
        $device->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();
        $event = AlertEvent::firstOrFail();
        $this->assertSame('resolved', $event->status);
        $this->assertNotNull($event->resolved_at);
    }

    public function test_backup_failed_fires_dedupes_and_resolves_when_a_backup_succeeds(): void
    {
        Http::fake();
        $policy = $this->policyWithSlack(AlertCondition::BackupFailed);
        $device = Device::factory()->create([
            'name' => 'CORE1', 'backup_status' => BackupStatus::Failed, 'backup_message' => 'ssh timeout',
        ]);

        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', [
            'alert_policy_id' => $policy->id, 'dedupe_key' => "device:{$device->id}:backup",
            'status' => 'firing', 'delivered' => true,
        ]);
        Http::assertSentCount(1);

        // Still failing on the next run: one event, no re-notify.
        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::count());
        Http::assertSentCount(1);

        // A later backup succeeds -> the alert resolves.
        $device->update(['backup_status' => BackupStatus::Ok]);
        app(EvaluateAlerts::class)();
        $this->assertSame('resolved', AlertEvent::firstOrFail()->status);
    }

    public function test_poll_failed_fires_for_an_up_device_whose_polling_stopped_and_resolves_when_it_works(): void
    {
        Http::fake();
        $policy = $this->policyWithSlack(AlertCondition::PollFailed);
        $make = fn (string $name, array $attrs) => Device::factory()->create([
            'name' => $name, 'status' => DeviceStatus::Up, 'poll_method' => PollMethod::Snmp, 'monitored' => true, ...$attrs,
        ]);
        $port = fn (Device $d, $lastTs) => NetworkInterface::create(['device_id' => $d->id, 'if_index' => 1, 'name' => 'ether1', 'last_ts' => $lastTs]);

        $stale = $make('SW-STALE', ['poll_error' => 'SNMP walk failed for 10.0.0.1: Unknown user name']);
        $port($stale, now()->subHour());
        $never = $make('SW-NEVER', ['poll_error' => 'SNMP walk failed for 10.0.0.2: Timeout']);
        $port($never, null);
        $port($make('SW-FRESH', []), now()); // polling fine
        $port($make('SW-NEW', []), null);    // not polled yet, no error: too early to say
        $port($make('SW-DOWN', ['status' => DeviceStatus::Down, 'poll_error' => 'Timeout']), now()->subHour()); // device-down covers it
        $make('SW-NOPORTS', ['poll_error' => 'Timeout']); // no ports, nothing polled for traffic

        app(EvaluateAlerts::class)();

        $keys = AlertEvent::where('status', 'firing')->pluck('dedupe_key')->sort()->values()->all();
        $this->assertSame(["device:{$stale->id}:poll", "device:{$never->id}:poll"], $keys);
        $this->assertStringContainsString('Unknown user name', AlertEvent::where('dedupe_key', "device:{$stale->id}:poll")->value('message'));

        // The credential is fixed: the next poll stamps the ports and clears the error.
        NetworkInterface::where('device_id', $stale->id)->update(['last_ts' => now()]);
        $stale->update(['poll_error' => null]);
        app(EvaluateAlerts::class)();
        $this->assertSame('resolved', AlertEvent::where('dedupe_key', "device:{$stale->id}:poll")->value('status'));
        $this->assertSame(1, $policy->events()->where('status', 'firing')->count());
    }

    public function test_high_metric_fires_when_cpu_is_over_threshold_and_resolves_when_it_drops(): void
    {
        Http::fake();
        $policy = $this->policyWithSlack(AlertCondition::HighMetric, ['metric' => 'cpu', 'threshold' => 90]);
        $device = Device::factory()->create(['name' => 'RTR1', 'cpu_pct' => 95, 'metrics_at' => now()]);

        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', [
            'alert_policy_id' => $policy->id, 'dedupe_key' => "device:{$device->id}:metric:cpu", 'status' => 'firing',
        ]);
        Http::assertSentCount(1);

        $device->update(['cpu_pct' => 40]);
        app(EvaluateAlerts::class)();
        $this->assertSame('resolved', AlertEvent::firstOrFail()->status);
    }

    public function test_high_metric_fires_on_high_latency(): void
    {
        Http::fake();
        $policy = $this->policyWithSlack(AlertCondition::HighMetric, ['metric' => 'latency', 'threshold' => 100]);
        $device = Device::factory()->create(['name' => 'BACKHAUL', 'rtt_ms' => 150, 'ping_at' => now()]);

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', [
            'alert_policy_id' => $policy->id, 'dedupe_key' => "device:{$device->id}:metric:latency", 'status' => 'firing',
        ]);
        Http::assertSentCount(1);
    }

    public function test_high_metric_ignores_a_stale_reading(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::HighMetric, ['metric' => 'temp', 'threshold' => 70]);
        // Hot, but the reading is a day old - the device stopped reporting, so it must not
        // alert on a frozen value (DeviceDown covers unreachable gear).
        Device::factory()->create(['temp_c' => 85, 'metrics_at' => now()->subDay()]);

        app(EvaluateAlerts::class)();

        $this->assertSame(0, AlertEvent::count());
        Http::assertNothingSent();
    }

    public function test_maintenance_window_suppresses_alerts_for_covered_devices(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown);
        Device::factory()->create(['name' => 'CPE1', 'status' => DeviceStatus::Down]);
        MaintenanceWindow::factory()->create(); // active, fleet-wide

        app(EvaluateAlerts::class)();

        $this->assertSame(0, AlertEvent::count());
        Http::assertNothingSent();
    }

    public function test_an_inactive_maintenance_window_does_not_suppress(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown);
        Device::factory()->create(['status' => DeviceStatus::Down]);
        MaintenanceWindow::factory()->upcoming()->create(); // starts in the future

        app(EvaluateAlerts::class)();

        $this->assertSame(1, AlertEvent::count());
    }

    public function test_a_maintenance_window_scoped_to_other_devices_still_alerts(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown);
        $down = Device::factory()->create(['status' => DeviceStatus::Down]);
        $other = Device::factory()->create();
        MaintenanceWindow::factory()->create(['scope' => ['type' => 'devices', 'device_ids' => [$other->id]]]);

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$down->id}", 'status' => 'firing']);
    }

    public function test_maintenance_freezes_an_already_firing_event_instead_of_resolving_it(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown);
        $device = Device::factory()->create(['status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)(); // fires normally
        $this->assertSame('firing', AlertEvent::firstOrFail()->status);

        // Maintenance starts and the device recovers during it - the event must NOT resolve
        // (no spurious recovery notification), it stays frozen.
        MaintenanceWindow::factory()->create();
        $device->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();

        $this->assertSame('firing', AlertEvent::firstOrFail()->status);
    }

    public function test_dependent_device_down_is_suppressed_behind_a_down_ancestor(): void
    {
        Http::fake();
        // gateway(down) -> dist(down) -> cpe(down): only the gateway (root cause) should fire.
        $policy = $this->policyWithSlack(AlertCondition::DeviceDown); // suppress_dependent defaults on
        $gateway = Device::factory()->create(['name' => 'CORE', 'status' => DeviceStatus::Down]);
        $dist = Device::factory()->create(['name' => 'DIST', 'status' => DeviceStatus::Down, 'parent_device_id' => $gateway->id]);
        $cpe = Device::factory()->create(['name' => 'CPE', 'status' => DeviceStatus::Down, 'parent_device_id' => $dist->id]);

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$gateway->id}", 'status' => 'firing']);
        $this->assertDatabaseMissing('alert_events', ['dedupe_key' => "device:{$dist->id}"]);
        $this->assertDatabaseMissing('alert_events', ['dedupe_key' => "device:{$cpe->id}"]);
        $this->assertSame(1, AlertEvent::count());

        // When the gateway recovers but the child stays down, the child is now root cause -> fires.
        $gateway->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$dist->id}", 'status' => 'firing']);
    }

    public function test_an_open_child_alert_stays_open_when_its_parent_goes_down_behind_it(): void
    {
        // GitHub #86: switch down (alerts), then its parent router goes down. The switch must not
        // get a false recovery, nor a second down once the router comes back.
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown);
        $router = Device::factory()->create(['name' => 'Router1', 'status' => DeviceStatus::Up]);
        $switch = Device::factory()->create(['name' => 'Switch1', 'status' => DeviceStatus::Down, 'parent_device_id' => $router->id]);

        app(EvaluateAlerts::class)();
        $switchEvent = AlertEvent::where('dedupe_key', "device:{$switch->id}")->sole();
        $this->assertSame('firing', $switchEvent->status);
        Http::assertSentCount(1);

        $router->update(['status' => DeviceStatus::Down]);
        app(EvaluateAlerts::class)();
        $this->assertSame('firing', $switchEvent->fresh()->status);
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$router->id}", 'status' => 'firing']);
        Http::assertSentCount(2); // the router's down, and nothing for the switch

        $router->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::where('dedupe_key', "device:{$switch->id}")->count());
        $this->assertSame('firing', $switchEvent->fresh()->status);
        Http::assertSentCount(3); // the router's recovery only

        $switch->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();
        $this->assertSame('resolved', $switchEvent->fresh()->status);
        Http::assertSentCount(4);
    }

    public function test_a_resolving_child_goes_back_to_firing_when_it_is_down_behind_a_down_parent(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['duration_minutes' => 5]);
        $router = Device::factory()->create(['status' => DeviceStatus::Down]);
        $switch = Device::factory()->create(['status' => DeviceStatus::Down, 'parent_device_id' => $router->id]);
        $event = AlertEvent::create([
            'alert_policy_id' => AlertPolicy::firstOrFail()->id,
            'dedupe_key' => "device:{$switch->id}",
            'status' => 'resolving',
            'message' => 'Device is down.',
            'breach_started_at' => now()->subHour(),
            'fired_at' => now()->subHour(),
            'recovery_started_at' => now()->subMinutes(10),
        ]);

        app(EvaluateAlerts::class)();

        $this->assertSame('firing', $event->fresh()->status);
        $this->assertNull($event->fresh()->recovery_started_at);
    }

    public function test_an_open_device_alert_stays_open_while_its_agent_is_down(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown);
        $agent = Agent::factory()->create(['status' => AgentStatus::Online, 'last_seen_at' => now()]);
        $device = Device::factory()->create(['status' => DeviceStatus::Down, 'agent_id' => $agent->id]);

        app(EvaluateAlerts::class)();
        $event = AlertEvent::where('dedupe_key', "device:{$device->id}")->sole();

        $agent->update(['status' => AgentStatus::Offline, 'last_seen_at' => now()->subMinutes(5)]);
        app(EvaluateAlerts::class)();

        $this->assertTrue($agent->fresh()->isDown());
        $this->assertSame('firing', $event->fresh()->status);
    }

    /** internet -> router -> switch -> ap, by map links only; nothing has a parent set. */
    private function linkedChain(): array
    {
        $internet = Device::factory()->create(['device_type' => DeviceType::Internet, 'status' => DeviceStatus::Up]);
        $router = Device::factory()->create(['name' => 'R1', 'device_type' => DeviceType::Router, 'status' => DeviceStatus::Down]);
        $switch = Device::factory()->create(['name' => 'SW1', 'device_type' => DeviceType::Switch, 'status' => DeviceStatus::Down]);
        $ap = Device::factory()->create(['name' => 'AP1', 'device_type' => DeviceType::Ap, 'status' => DeviceStatus::Down]);
        // stored in either direction: links have none
        Link::create(['a_device_id' => $router->id, 'b_device_id' => $internet->id]);
        Link::create(['a_device_id' => $router->id, 'b_device_id' => $switch->id]);
        Link::create(['a_device_id' => $ap->id, 'b_device_id' => $switch->id]);

        return [$internet, $router, $switch, $ap];
    }

    public function test_map_links_are_ignored_unless_the_policy_uses_them(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown);
        [, $router, $switch, $ap] = $this->linkedChain();

        app(EvaluateAlerts::class)();

        // No parents set, so each down device alerts on its own, as before.
        foreach ([$router, $switch, $ap] as $d) {
            $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$d->id}", 'status' => 'firing']);
        }
    }

    public function test_with_use_links_a_device_with_no_parent_is_suppressed_behind_its_linked_upstream(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['use_links' => true]);
        [, $router, $switch, $ap] = $this->linkedChain();

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$router->id}", 'status' => 'firing']);
        $this->assertSame(1, AlertEvent::count(), 'the switch and AP behind the router are collateral');
        Http::assertSentCount(1);

        // The router comes back but the switch stays down: now the switch is the cause.
        $router->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$switch->id}", 'status' => 'firing']);
        $this->assertDatabaseMissing('alert_events', ['dedupe_key' => "device:{$ap->id}"]);
    }

    public function test_with_use_links_suppression_still_needs_suppress_dependent(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['suppress_dependent' => false, 'use_links' => true]);
        [, $router, $switch, $ap] = $this->linkedChain();

        app(EvaluateAlerts::class)();

        $this->assertSame(3, AlertEvent::where('status', 'firing')->count());
    }

    public function test_with_use_links_a_device_is_collateral_only_when_every_way_up_is_down(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['use_links' => true]);
        $internet = Device::factory()->create(['device_type' => DeviceType::Internet, 'status' => DeviceStatus::Up]);
        $r1 = Device::factory()->create(['device_type' => DeviceType::Router, 'status' => DeviceStatus::Down]);
        $r2 = Device::factory()->create(['device_type' => DeviceType::Router, 'status' => DeviceStatus::Up]);
        $switch = Device::factory()->create(['device_type' => DeviceType::Switch, 'status' => DeviceStatus::Down]);
        foreach ([[$r1, $internet], [$r2, $internet], [$switch, $r1], [$switch, $r2]] as [$a, $b]) {
            Link::create(['a_device_id' => $a->id, 'b_device_id' => $b->id]);
        }

        app(EvaluateAlerts::class)();
        // r2 is up, so the switch is reachable another way: its own outage is real.
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$switch->id}", 'status' => 'firing']);

        // Both routers down: the switch's open alert stays open (no false recovery) and nothing new fires for it.
        $r2->update(['status' => DeviceStatus::Down]);
        app(EvaluateAlerts::class)();
        $this->assertSame('firing', AlertEvent::where('dedupe_key', "device:{$switch->id}")->sole()->status);
        $this->assertSame(1, AlertEvent::where('dedupe_key', "device:{$switch->id}")->count());
    }

    public function test_with_use_links_an_explicit_parent_still_wins_over_links(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['use_links' => true]);
        $internet = Device::factory()->create(['device_type' => DeviceType::Internet, 'status' => DeviceStatus::Up]);
        $router = Device::factory()->create(['device_type' => DeviceType::Router, 'status' => DeviceStatus::Down]);
        $parent = Device::factory()->create(['device_type' => DeviceType::Switch, 'status' => DeviceStatus::Up]);
        $switch = Device::factory()->create(['device_type' => DeviceType::Switch, 'status' => DeviceStatus::Down, 'parent_device_id' => $parent->id]);
        Link::create(['a_device_id' => $router->id, 'b_device_id' => $internet->id]);
        Link::create(['a_device_id' => $router->id, 'b_device_id' => $switch->id]);

        app(EvaluateAlerts::class)();

        // Its parent is up, so the down router it's also linked to doesn't hide it.
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$switch->id}", 'status' => 'firing']);
    }

    public function test_with_use_links_a_parentless_parent_takes_its_own_upstream_from_links(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['use_links' => true]);
        [, $router, $switch] = $this->linkedChain();
        $cpe = Device::factory()->create(['status' => DeviceStatus::Down, 'parent_device_id' => $switch->id]);

        app(EvaluateAlerts::class)();

        // cpe -> switch (parent) -> router (link): only the router fires.
        $this->assertDatabaseMissing('alert_events', ['dedupe_key' => "device:{$cpe->id}"]);
        $this->assertSame(1, AlertEvent::count());
    }

    public function test_dependency_suppression_can_be_disabled_per_policy(): void
    {
        Http::fake();
        $policy = $this->policyWithSlack(AlertCondition::DeviceDown, ['suppress_dependent' => false]);
        $parent = Device::factory()->create(['status' => DeviceStatus::Down]);
        $child = Device::factory()->create(['status' => DeviceStatus::Down, 'parent_device_id' => $parent->id]);

        app(EvaluateAlerts::class)();

        // Both fire when suppression is off (the original always-alert behaviour).
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$parent->id}", 'status' => 'firing']);
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$child->id}", 'status' => 'firing']);
    }

    public function test_sustained_device_down_waits_for_the_duration_before_firing(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['duration_minutes' => 10]);
        $device = Device::factory()->create(['status' => DeviceStatus::Down]);

        // First tick: the breach starts -> pending, no fire, no delivery.
        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$device->id}", 'status' => 'pending']);
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());
        Http::assertNothingSent();

        // Still inside the 10-minute window -> stays pending.
        app(EvaluateAlerts::class)();
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());

        // Back-date the breach past the window -> next tick promotes to firing + notifies.
        AlertEvent::query()->update(['breach_started_at' => now()->subMinutes(11)]);
        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::where('status', 'firing')->count());
        Http::assertSentCount(1);
        // The delivered text carries how long it was actually sustained before firing.
        Http::assertSent(fn ($req) => str_contains((string) ($req->data()['text'] ?? ''), 'sustained 11 min'));
    }

    public function test_a_device_that_recovers_before_the_duration_never_fires(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['duration_minutes' => 10]);
        $device = Device::factory()->create(['status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)(); // pending
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$device->id}", 'status' => 'pending']);

        $device->update(['status' => DeviceStatus::Up]); // recovers before sustaining
        app(EvaluateAlerts::class)(); // pending dropped - never fired, no recovery message either
        $this->assertSame(0, AlertEvent::count());
        Http::assertNothingSent();
    }

    public function test_recovery_waits_for_the_duration_before_resolving_and_notifying(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['duration_minutes' => 10]);
        $device = Device::factory()->create(['status' => DeviceStatus::Down]);

        // Sustain past the window -> fires. Back-date the breach further than the recovery
        // window we'll use below (21 vs 11 min) so the two backdated timestamps - set at
        // different real moments a few ms apart - leave a real ~10-minute gap between them,
        // not cancel out to ~0.
        app(EvaluateAlerts::class)();
        AlertEvent::query()->update(['breach_started_at' => now()->subMinutes(21)]);
        app(EvaluateAlerts::class)();
        Http::assertSentCount(1);

        // Recovers -> doesn't resolve immediately, starts the recovery clock.
        $device->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$device->id}", 'status' => 'resolving']);
        Http::assertSentCount(1); // still just the down alert - no recovery message yet

        // Still inside the 10-minute recovery window -> stays resolving.
        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$device->id}", 'status' => 'resolving']);
        Http::assertSentCount(1);

        // Back-date the recovery past the window -> next tick resolves + notifies once,
        // with the real total outage length (breach_started_at -> recovery_started_at).
        AlertEvent::query()->update(['recovery_started_at' => now()->subMinutes(11)]);
        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$device->id}", 'status' => 'resolved']);
        Http::assertSentCount(2);
        Http::assertSent(fn ($req) => str_contains((string) ($req->data()['text'] ?? ''), 'is back up (down ')
            && str_contains((string) ($req->data()['text'] ?? ''), 'min'));
    }

    public function test_a_flap_during_the_recovery_window_reverts_to_firing_without_notifying(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['duration_minutes' => 10]);
        $device = Device::factory()->create(['status' => DeviceStatus::Down]);

        // Sustain past the window -> fires.
        app(EvaluateAlerts::class)();
        AlertEvent::query()->update(['breach_started_at' => now()->subMinutes(11)]);
        app(EvaluateAlerts::class)();
        Http::assertSentCount(1);

        // Recovers -> starts the recovery clock (resolving).
        $device->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', ['status' => 'resolving']);

        // Drops again before the recovery window elapses - never really recovered.
        $device->update(['status' => DeviceStatus::Down]);
        app(EvaluateAlerts::class)();
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$device->id}", 'status' => 'firing']);
        $this->assertSame(1, AlertEvent::count()); // still one event, not a new one
        Http::assertSentCount(1); // no new down message, no recovery message for the blip
    }

    public function test_device_down_scoped_to_a_device_type_only_fires_for_that_type(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, [], ['type' => 'device_type', 'device_type' => 'router']);
        $router = Device::factory()->create(['status' => DeviceStatus::Down, 'device_type' => DeviceType::Router]);
        $switch = Device::factory()->create(['status' => DeviceStatus::Down, 'device_type' => DeviceType::Switch]);

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$router->id}", 'status' => 'firing']);
        $this->assertDatabaseMissing('alert_events', ['dedupe_key' => "device:{$switch->id}"]);
        $this->assertSame(1, AlertEvent::count());
    }

    public function test_device_down_scoped_to_a_specific_device_list(): void
    {
        Http::fake();
        $a = Device::factory()->create(['status' => DeviceStatus::Down]);
        $b = Device::factory()->create(['status' => DeviceStatus::Down]);
        $this->policyWithSlack(AlertCondition::DeviceDown, [], ['type' => 'devices', 'device_ids' => [$a->id]]);

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$a->id}"]);
        $this->assertDatabaseMissing('alert_events', ['dedupe_key' => "device:{$b->id}"]);
    }

    public function test_device_down_scoped_to_a_map_only_fires_for_members(): void
    {
        Http::fake();
        $on = Device::factory()->create(['status' => DeviceStatus::Down]);
        $off = Device::factory()->create(['status' => DeviceStatus::Down]);
        $map = Map::create(['name' => 'Edge']);
        DeviceMapPosition::create(['device_id' => $on->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        $this->policyWithSlack(AlertCondition::DeviceDown, [], ['type' => 'map', 'map_id' => $map->id]);

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$on->id}"]);
        $this->assertDatabaseMissing('alert_events', ['dedupe_key' => "device:{$off->id}"]);
    }

    public function test_high_util_respects_device_scope(): void
    {
        Http::fake();
        $inScope = $this->linkAtBps(950_000_000); // 95% - would breach
        $outScope = $this->linkAtBps(950_000_000);
        // Scope to the in-scope link's A-end device only.
        $this->policyWithSlack(AlertCondition::HighUtil, ['threshold' => 90], ['type' => 'devices', 'device_ids' => [$inScope->a_device_id]]);

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "link:{$inScope->id}", 'status' => 'firing']);
        $this->assertDatabaseMissing('alert_events', ['dedupe_key' => "link:{$outScope->id}"]);
    }

    public function test_recovery_alert_is_sent_when_the_condition_clears(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown);
        $device = Device::factory()->create(['name' => 'CPE1', 'status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)(); // fires -> 1 delivery
        Http::assertSentCount(1);

        $device->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)(); // resolves -> recovery delivery

        Http::assertSentCount(2);
        Http::assertSent(fn ($req) => str_contains((string) ($req->data()['text'] ?? ''), 'is back up. The original alert was: '));
        $this->assertSame('resolved', AlertEvent::firstOrFail()->status);
    }

    public function test_recovery_alert_can_be_disabled_per_policy(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['notify_recovery' => false]);
        $device = Device::factory()->create(['status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();
        $device->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();

        Http::assertSentCount(1); // firing only - no recovery notification
        $this->assertSame('resolved', AlertEvent::firstOrFail()->status);
    }

    /** A link whose A->B throughput is `$bpsOut` on a `$speedMbps` link (both ends that speed). */
    private function linkAtBps(int $bpsOut, int $speedMbps = 1000): Link
    {
        $a = Device::factory()->create();
        $b = Device::factory()->create();
        $aIf = NetworkInterface::factory()->for($a)->create(['speed_mbps' => $speedMbps, 'bps_out' => $bpsOut]);
        $bIf = NetworkInterface::factory()->for($b)->create(['speed_mbps' => $speedMbps, 'bps_out' => 0]);

        return Link::create([
            'a_device_id' => $a->id, 'a_interface_id' => $aIf->id,
            'b_device_id' => $b->id, 'b_interface_id' => $bIf->id,
        ]);
    }

    public function test_high_util_fires_over_threshold_and_resolves_under(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::HighUtil, ['threshold' => 90]); // duration omitted = instant
        $link = $this->linkAtBps(950_000_000); // 95% of a 1 Gbps link

        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::where('status', 'firing')->where('dedupe_key', "link:{$link->id}")->count());

        $link->aInterface->update(['bps_out' => 200_000_000]); // 20% -> clears
        app(EvaluateAlerts::class)();
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());
    }

    public function test_low_throughput_fires_below_the_floor_and_resolves_above_it(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::LowThroughput, ['threshold' => 1]); // 1 Mbps floor
        $link = $this->linkAtBps(200_000); // 0.2 Mbps -> below the floor

        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::where('status', 'firing')->where('dedupe_key', "link:{$link->id}")->count());

        $link->aInterface->update(['bps_out' => 5_000_000]); // 5 Mbps -> back above the floor
        app(EvaluateAlerts::class)();
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());
    }

    public function test_interface_down_fires_for_a_down_port_on_an_up_device_and_resolves(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::InterfaceDown);
        $device = Device::factory()->create(['status' => \App\Enums\DeviceStatus::Up]);
        $port = NetworkInterface::factory()->for($device)->create(['name' => 'ether5', 'oper_status' => 'down']);

        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::where('status', 'firing')->where('dedupe_key', "device:{$device->id}:iface:{$port->id}")->count());

        $port->update(['oper_status' => 'up']); // port comes back
        app(EvaluateAlerts::class)();
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());
    }

    public function test_interface_down_ignores_ports_on_a_down_device(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::InterfaceDown);
        $device = Device::factory()->create(['status' => \App\Enums\DeviceStatus::Down]);
        NetworkInterface::factory()->for($device)->create(['oper_status' => 'down']);

        app(EvaluateAlerts::class)();

        // The whole device is down - device-down covers it, no per-port storm.
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());
    }

    public function test_interface_down_never_fires_for_an_unpolled_port(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::InterfaceDown);
        $device = Device::factory()->create(['status' => \App\Enums\DeviceStatus::Up]);
        NetworkInterface::factory()->for($device)->create(['oper_status' => null]); // never polled

        app(EvaluateAlerts::class)();

        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());
    }

    public function test_low_throughput_ignores_a_link_with_a_down_end(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::LowThroughput, ['threshold' => 1]);
        $link = $this->linkAtBps(0); // idle, would be "low"...
        $link->aDevice->update(['status' => \App\Enums\DeviceStatus::Down]); // ...but its end is down

        app(EvaluateAlerts::class)();

        // Device-down covers a down device; low-throughput must not double-alert on it.
        $this->assertSame(0, AlertEvent::where('dedupe_key', "link:{$link->id}")->count());
    }

    public function test_sustained_high_util_waits_for_the_duration_before_firing(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::HighUtil, ['threshold' => 90, 'duration_minutes' => 10]);
        $this->linkAtBps(950_000_000);

        // First tick: the breach starts -> pending, no fire, no delivery.
        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::where('status', 'pending')->count());
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());
        Http::assertNothingSent();

        // Still inside the 10-minute window -> stays pending.
        app(EvaluateAlerts::class)();
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());

        // Back-date the breach past the window -> next tick promotes to firing + notifies.
        AlertEvent::query()->update(['breach_started_at' => now()->subMinutes(11)]);
        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::where('status', 'firing')->count());
        Http::assertSentCount(1);
    }

    public function test_a_breach_that_clears_before_the_duration_never_fires(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::HighUtil, ['threshold' => 90, 'duration_minutes' => 10]);
        $link = $this->linkAtBps(950_000_000);

        app(EvaluateAlerts::class)(); // pending
        $this->assertSame(1, AlertEvent::where('status', 'pending')->count());

        $link->aInterface->update(['bps_out' => 100_000_000]); // drops to 10% before sustaining
        app(EvaluateAlerts::class)(); // pending dropped - never fired
        $this->assertSame(0, AlertEvent::count());
        Http::assertNothingSent();
    }

    public function test_upgrade_failed_and_new_discovery_fire(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::UpgradeFailed);
        $this->policyWithSlack(AlertCondition::NewDiscovery);
        Device::factory()->create(['upgrade_status' => UpgradeStatus::Failed, 'upgrade_at' => now(), 'upgrade_message' => 'boom']);
        DiscoveryCandidate::factory()->create(['status' => DiscoveryStatus::New]);

        app(EvaluateAlerts::class)();

        $this->assertSame(2, AlertEvent::where('status', 'firing')->count());
    }

    public function test_agent_down_fires_when_an_agent_stops_heart_beating_and_resolves_on_return(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::AgentDown);
        // Connected once, last heard 5 minutes ago - well past the ~90s heartbeat window.
        $agent = Agent::factory()->create(['name' => 'DEPOT', 'status' => AgentStatus::Offline, 'last_seen_at' => now()->subMinutes(5)]);
        Device::factory()->count(2)->create(['agent_id' => $agent->id]);

        app(EvaluateAlerts::class)();

        $this->assertDatabaseHas('alert_events', [
            'dedupe_key' => "agent:{$agent->id}", 'status' => 'firing', 'delivered' => true,
        ]);
        // The umbrella message names how many devices went dark with it.
        $this->assertStringContainsString('2 devices', AlertEvent::firstOrFail()->message);
        Http::assertSentCount(1);

        // Re-run while still silent: dedupe, no second delivery.
        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::count());
        Http::assertSentCount(1);

        // Agent reconnects (fresh heartbeat) -> the alert resolves.
        $agent->forceFill(['status' => AgentStatus::Online, 'last_seen_at' => now()])->save();
        app(EvaluateAlerts::class)();
        $this->assertSame('resolved', AlertEvent::firstOrFail()->status);
    }

    public function test_a_never_connected_agent_does_not_fire_agent_down(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::AgentDown);
        // Enrolled but never wired up (no last_seen_at) - must not page anyone.
        Agent::factory()->create(['status' => AgentStatus::Enrolled, 'last_seen_at' => null]);

        app(EvaluateAlerts::class)();

        $this->assertSame(0, AlertEvent::count());
        Http::assertNothingSent();
    }

    public function test_device_down_behind_a_down_agent_is_suppressed_while_an_unrelated_device_still_alerts(): void
    {
        Http::fake();
        // Both policies live together, the realistic setup: agent-down covers the fleet behind
        // an offline agent, device-down covers everything else (suppress_dependent defaults on).
        $this->policyWithSlack(AlertCondition::AgentDown);
        $this->policyWithSlack(AlertCondition::DeviceDown);

        $agent = Agent::factory()->create(['status' => AgentStatus::Offline, 'last_seen_at' => now()->subMinutes(5)]);
        $behind = Device::factory()->create(['name' => 'BEHIND', 'status' => DeviceStatus::Down, 'agent_id' => $agent->id]);
        $unrelated = Device::factory()->create(['name' => 'DIRECT', 'status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();

        // The agent's own alert fires...
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "agent:{$agent->id}", 'status' => 'firing']);
        // ...and rolls up the device behind it - no separate device-down storm.
        $this->assertDatabaseMissing('alert_events', ['dedupe_key' => "device:{$behind->id}"]);
        // A device not behind the agent is a genuine, unrelated outage - it still alerts.
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$unrelated->id}", 'status' => 'firing']);
    }

    public function test_device_down_behind_a_down_agent_still_fires_when_suppression_is_off(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown, ['suppress_dependent' => false]);
        $agent = Agent::factory()->create(['status' => AgentStatus::Offline, 'last_seen_at' => now()->subMinutes(5)]);
        $behind = Device::factory()->create(['status' => DeviceStatus::Down, 'agent_id' => $agent->id]);

        app(EvaluateAlerts::class)();

        // Suppression off -> the device alerts on its own, agent roll-up disabled.
        $this->assertDatabaseHas('alert_events', ['dedupe_key' => "device:{$behind->id}", 'status' => 'firing']);
    }

    public function test_email_transport_delivers_without_error(): void
    {
        Mail::fake();
        $transport = AlertTransport::factory()->email()->create();
        $policy = AlertPolicy::factory()->create(['condition' => AlertCondition::DeviceDown]);
        $policy->transports()->attach($transport);
        Device::factory()->create(['status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();

        $this->assertTrue((bool) AlertEvent::firstOrFail()->delivered);
    }

    public function test_disabled_policy_does_not_fire(): void
    {
        Http::fake();
        $transport = AlertTransport::factory()->create();
        $policy = AlertPolicy::factory()->create(['condition' => AlertCondition::DeviceDown, 'enabled' => false]);
        $policy->transports()->attach($transport);
        Device::factory()->create(['status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();

        $this->assertSame(0, AlertEvent::count());
        Http::assertNothingSent();
    }

    public function test_alert_message_carries_the_device_ip_alongside_the_name(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::DeviceDown);
        Device::factory()->create(['name' => 'CPE1', 'mgmt_ip' => '10.20.30.40', 'status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();

        $message = AlertEvent::firstOrFail()->message;
        $this->assertStringContainsString('CPE1', $message);
        $this->assertStringContainsString('10.20.30.40', $message); // GitHub #32
    }

    public function test_a_scoped_policy_suppresses_the_fleet_wide_policy_for_its_devices(): void
    {
        Http::fake();
        $onMap = Device::factory()->create(['name' => 'ONMAP', 'status' => DeviceStatus::Down]);
        $offMap = Device::factory()->create(['name' => 'OFFMAP', 'status' => DeviceStatus::Down]);

        $map = Map::factory()->create();
        DeviceMapPosition::create(['device_id' => $onMap->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);

        $global = $this->policyWithSlack(AlertCondition::DeviceDown); // scope null = fleet-wide
        $mapPolicy = $this->policyWithSlack(AlertCondition::DeviceDown, [], ['type' => 'map', 'map_id' => $map->id]);
        // A second policy on the same map must still fire - specific policies don't suppress each other.
        $mapPolicy2 = $this->policyWithSlack(AlertCondition::DeviceDown, [], ['type' => 'map', 'map_id' => $map->id]);

        app(EvaluateAlerts::class)();

        // The on-map device alerts from both map policies, but NOT the fleet-wide one.
        $this->assertDatabaseHas('alert_events', ['alert_policy_id' => $mapPolicy->id, 'dedupe_key' => "device:{$onMap->id}", 'status' => 'firing']);
        $this->assertDatabaseHas('alert_events', ['alert_policy_id' => $mapPolicy2->id, 'dedupe_key' => "device:{$onMap->id}", 'status' => 'firing']);
        $this->assertDatabaseMissing('alert_events', ['alert_policy_id' => $global->id, 'dedupe_key' => "device:{$onMap->id}"]);

        // The off-map device is not covered by any scoped policy, so the fleet-wide one still fires.
        $this->assertDatabaseHas('alert_events', ['alert_policy_id' => $global->id, 'dedupe_key' => "device:{$offMap->id}", 'status' => 'firing']);
    }

    /** An up device with a few down ports, one of them the end of a map link. */
    private function deviceWithDownPorts(): array
    {
        $device = Device::factory()->create(['status' => DeviceStatus::Up]);
        $uplink = NetworkInterface::factory()->for($device)->create(['name' => 'sfp-sfpplus1', 'oper_status' => 'down']);
        $access = NetworkInterface::factory()->for($device)->create(['name' => 'ether7', 'oper_status' => 'down']);
        $commented = NetworkInterface::factory()->for($device)->create(['name' => 'ether8', 'description' => 'Customer UPLINK', 'oper_status' => 'down']);

        $far = Device::factory()->create();
        Link::create([
            'a_device_id' => $device->id, 'a_interface_id' => $uplink->id,
            'b_device_id' => $far->id, 'b_interface_id' => NetworkInterface::factory()->for($far)->create()->id,
        ]);

        return [$device, $uplink, $access, $commented];
    }

    /** @return list<string> */
    private function firingKeys(): array
    {
        return AlertEvent::where('status', 'firing')->orderBy('dedupe_key')->pluck('dedupe_key')->all();
    }

    public function test_interface_down_with_no_filter_still_watches_every_port(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::InterfaceDown, ['interfaces' => ['mode' => 'all']]);
        $this->deviceWithDownPorts();

        app(EvaluateAlerts::class)();

        $this->assertCount(3, $this->firingKeys());
    }

    public function test_interface_down_can_be_limited_to_linked_interfaces(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::InterfaceDown, ['interfaces' => ['mode' => 'linked']]);
        [$device, $uplink] = $this->deviceWithDownPorts();

        app(EvaluateAlerts::class)();

        $this->assertSame(["device:{$device->id}:iface:{$uplink->id}"], $this->firingKeys());
    }

    public function test_interface_down_can_match_names_and_descriptions_by_glob(): void
    {
        Http::fake();
        // "SFP*" matches the uplink by name (case-insensitive), "*uplink*" the commented port.
        $this->policyWithSlack(AlertCondition::InterfaceDown, ['interfaces' => ['mode' => 'match', 'match' => 'SFP*, *uplink*']]);
        [$device, $uplink, , $commented] = $this->deviceWithDownPorts();

        app(EvaluateAlerts::class)();

        $this->assertEqualsCanonicalizing([
            "device:{$device->id}:iface:{$uplink->id}",
            "device:{$device->id}:iface:{$commented->id}",
        ], $this->firingKeys());
    }

    public function test_an_interface_glob_is_literal_apart_from_its_wildcards(): void
    {
        Http::fake();
        // "." must not act as a regex wildcard, and a blank pattern matches nothing.
        $this->policyWithSlack(AlertCondition::InterfaceDown, ['interfaces' => ['mode' => 'match', 'match' => 'ether.']]);
        $this->policyWithSlack(AlertCondition::InterfaceDown, ['interfaces' => ['mode' => 'match', 'match' => ' , ']]);
        $this->deviceWithDownPorts();

        app(EvaluateAlerts::class)();

        $this->assertSame([], $this->firingKeys());
    }

    public function test_interface_down_can_watch_hand_picked_interfaces(): void
    {
        Http::fake();
        $device = Device::factory()->create(['status' => DeviceStatus::Up]);
        $picked = NetworkInterface::factory()->for($device)->create(['oper_status' => 'down']);
        NetworkInterface::factory()->for($device)->create(['oper_status' => 'down']);
        $this->policyWithSlack(
            AlertCondition::InterfaceDown,
            ['interfaces' => ['mode' => 'selected', 'interface_ids' => [$picked->id]]],
            ['type' => 'devices', 'device_ids' => [$device->id]],
        );

        app(EvaluateAlerts::class)();

        $this->assertSame(["device:{$device->id}:iface:{$picked->id}"], $this->firingKeys());
    }

    public function test_a_scoped_uplinks_only_policy_owns_its_devices_over_the_fleet_wide_one(): void
    {
        Http::fake();
        [$device, $uplink] = $this->deviceWithDownPorts();
        $global = $this->policyWithSlack(AlertCondition::InterfaceDown);
        $scoped = $this->policyWithSlack(
            AlertCondition::InterfaceDown,
            ['interfaces' => ['mode' => 'linked']],
            ['type' => 'devices', 'device_ids' => [$device->id]],
        );

        app(EvaluateAlerts::class)();

        // For this device the narrower policy decides, so only its uplink alerts.
        $this->assertSame(1, AlertEvent::where('alert_policy_id', $scoped->id)->count());
        $this->assertDatabaseHas('alert_events', ['alert_policy_id' => $scoped->id, 'dedupe_key' => "device:{$device->id}:iface:{$uplink->id}"]);
        $this->assertSame(0, AlertEvent::where('alert_policy_id', $global->id)->count());
    }

    public function test_low_throughput_can_watch_a_vlan_interface_that_is_not_on_a_link(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::LowThroughput, [
            'threshold' => 1, 'target' => 'interfaces', 'interfaces' => ['mode' => 'match', 'match' => 'vlan*'],
        ]);
        $device = Device::factory()->create(['name' => 'BNG1', 'status' => DeviceStatus::Up]);
        $vlan = NetworkInterface::factory()->for($device)->create(['name' => 'vlan90', 'bps_in' => 300_000, 'bps_out' => 100_000]);
        // Busy VLAN and an idle non-VLAN port - neither should fire.
        NetworkInterface::factory()->for($device)->create(['name' => 'vlan91', 'bps_in' => 50_000_000, 'bps_out' => 0]);
        NetworkInterface::factory()->for($device)->create(['name' => 'ether3', 'bps_in' => 0, 'bps_out' => 0]);
        // No reading yet - can't be judged.
        NetworkInterface::factory()->for($device)->create(['name' => 'vlan92', 'bps_in' => null, 'bps_out' => null]);

        app(EvaluateAlerts::class)();

        $this->assertSame(["device:{$device->id}:iface:{$vlan->id}:low"], $this->firingKeys());
        $this->assertStringContainsString('vlan90', AlertEvent::firstOrFail()->message);
        Http::assertSentCount(1);

        $vlan->update(['bps_in' => 8_000_000]); // traffic's back
        app(EvaluateAlerts::class)();
        $this->assertSame([], $this->firingKeys());
    }

    public function test_per_interface_low_throughput_skips_a_down_device_and_never_watches_every_port(): void
    {
        Http::fake();
        $this->policyWithSlack(AlertCondition::LowThroughput, [
            'threshold' => 1, 'target' => 'interfaces', 'interfaces' => ['mode' => 'match', 'match' => 'vlan*'],
        ]);
        // Bypasses validation on purpose - the evaluator must still refuse to page for every port.
        $this->policyWithSlack(AlertCondition::LowThroughput, ['threshold' => 1, 'target' => 'interfaces']);
        $down = Device::factory()->create(['status' => DeviceStatus::Down]);
        NetworkInterface::factory()->for($down)->create(['name' => 'vlan90', 'bps_in' => 0, 'bps_out' => 0]);
        $up = Device::factory()->create(['status' => DeviceStatus::Up]);
        NetworkInterface::factory()->for($up)->create(['name' => 'ether1', 'bps_in' => 0, 'bps_out' => 0]);

        app(EvaluateAlerts::class)();

        $this->assertSame(0, AlertEvent::count());
    }

    public function test_a_scoped_link_low_throughput_policy_does_not_swallow_a_fleet_wide_vlan_one(): void
    {
        Http::fake();
        $device = Device::factory()->create(['status' => DeviceStatus::Up]);
        NetworkInterface::factory()->for($device)->create(['name' => 'vlan90', 'bps_in' => 0, 'bps_out' => 0]);
        $vlanPolicy = $this->policyWithSlack(AlertCondition::LowThroughput, [
            'threshold' => 1, 'target' => 'interfaces', 'interfaces' => ['mode' => 'match', 'match' => 'vlan*'],
        ]);
        // Claims the same device, but for links - a different thing to watch.
        $this->policyWithSlack(AlertCondition::LowThroughput, ['threshold' => 1], ['type' => 'devices', 'device_ids' => [$device->id]]);

        app(EvaluateAlerts::class)();

        $this->assertSame(1, AlertEvent::where('alert_policy_id', $vlanPolicy->id)->where('status', 'firing')->count());
    }

    /**
     * Every condition the UI offers "Sustained for" on must actually hold its breach as
     * pending until the window passes (GitHub #22 - a flapping port shouldn't page).
     *
     * @return array<string, array{0: string}>
     */
    public static function sustainableConditions(): array
    {
        return [
            'interface_down' => ['interface_down'],
            'low_throughput link' => ['low_throughput'],
            'low_throughput interface' => ['low_throughput_iface'],
            'high_util' => ['high_util'],
            'high_metric' => ['high_metric'],
            'probe_down' => ['probe_down'],
            'probe_slow' => ['probe_slow'],
            'agent_down' => ['agent_down'],
            'device_down' => ['device_down'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sustainableConditions')]
    public function test_sustained_for_holds_every_condition_until_the_window_passes(string $case): void
    {
        Http::fake();
        [$condition, $params] = match ($case) {
            'low_throughput' => [AlertCondition::LowThroughput, ['threshold' => 1]],
            'low_throughput_iface' => [AlertCondition::LowThroughput, ['threshold' => 1, 'target' => 'interfaces', 'interfaces' => ['mode' => 'match', 'match' => 'vlan*']]],
            'high_util' => [AlertCondition::HighUtil, ['threshold' => 90]],
            'high_metric' => [AlertCondition::HighMetric, ['metric' => 'cpu', 'threshold' => 90]],
            'probe_slow' => [AlertCondition::ProbeSlow, ['threshold' => 1000]],
            default => [AlertCondition::from($case), []],
        };
        $this->policyWithSlack($condition, $params + ['duration_minutes' => 5]);

        // A blip that clears inside the window never notifies.
        $clear = $this->breachFor($case);
        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::where('status', 'pending')->count(), 'breach should start pending');
        $clear();
        app(EvaluateAlerts::class)();
        $this->assertSame(0, AlertEvent::count());
        Http::assertNothingSent();

        // One that holds past the window fires, once.
        $this->breachFor($case);
        app(EvaluateAlerts::class)();
        $this->assertSame(0, AlertEvent::where('status', 'firing')->count());
        AlertEvent::query()->update(['breach_started_at' => now()->subMinutes(6)]);
        app(EvaluateAlerts::class)();
        $this->assertSame(1, AlertEvent::where('status', 'firing')->count());
        Http::assertSentCount(1);
    }

    /** Set up a fresh breach for one of the sustainableConditions() cases; returns a closure that clears it. */
    private function breachFor(string $case): \Closure
    {
        switch ($case) {
            case 'interface_down':
                $d = Device::factory()->create(['status' => DeviceStatus::Up]);
                $p = NetworkInterface::factory()->for($d)->create(['oper_status' => 'down']);

                return fn () => $p->update(['oper_status' => 'up']);
            case 'low_throughput':
                $l = $this->linkAtBps(100_000);

                return fn () => $l->aInterface->update(['bps_out' => 50_000_000]);
            case 'low_throughput_iface':
                $d = Device::factory()->create(['status' => DeviceStatus::Up]);
                $v = NetworkInterface::factory()->for($d)->create(['name' => 'vlan5', 'bps_in' => 0, 'bps_out' => 0]);

                return fn () => $v->update(['bps_in' => 50_000_000]);
            case 'high_util':
                $l = $this->linkAtBps(950_000_000);

                return fn () => $l->aInterface->update(['bps_out' => 1_000]);
            case 'high_metric':
                $d = Device::factory()->create(['cpu_pct' => 99, 'metrics_at' => now()]);

                return fn () => $d->update(['cpu_pct' => 5]);
            case 'probe_down':
            case 'probe_slow':
                $pr = \App\Models\Probe::factory()->create($case === 'probe_down'
                    ? ['status' => DeviceStatus::Down]
                    : ['status' => DeviceStatus::Up, 'latency_ms' => 5000]);

                return fn () => $pr->forceFill(['status' => DeviceStatus::Up, 'latency_ms' => 5])->save();
            case 'agent_down':
                $a = Agent::factory()->create(['status' => AgentStatus::Offline, 'last_seen_at' => now()->subMinutes(5)]);

                return fn () => $a->forceFill(['status' => AgentStatus::Online, 'last_seen_at' => now()])->save();
            default: // device_down
                $d = Device::factory()->create(['status' => DeviceStatus::Down]);

                return fn () => $d->update(['status' => DeviceStatus::Up]);
        }
    }
}
