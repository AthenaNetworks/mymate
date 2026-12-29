<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\History\ManageHistoryPartitions;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\InterfaceSpeedChange;
use App\Models\Link;
use App\Models\NetworkInterface;
use App\Models\Outage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The connection_health condition: latency, loss and flapping on internet connections compared
 * with each device's baseline, plus WAN port speed drops. Policies here run in shadow mode, the
 * way the condition is first switched on in production.
 */
class ConnectionHealthAlertTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-12-18 15:00:00');
        $this->travelTo($this->now);
        Http::fake();
    }

    /** @param  array<string, mixed>  $params */
    private function policy(array $params = [], ?array $scope = null): AlertPolicy
    {
        $policy = AlertPolicy::factory()->create([
            'condition' => AlertCondition::ConnectionHealth,
            'params' => $params + ['shadow' => true],
            'scope' => $scope,
        ]);
        $policy->transports()->attach(AlertTransport::factory()->create());

        return $policy;
    }

    /** A router with a WAN port ("WAN - isp1 - ..."): the usual connection health target. */
    private function router(array $attrs = []): Device
    {
        $router = Device::factory()->create($attrs + ['status' => DeviceStatus::Up, 'device_type' => DeviceType::Router, 'name' => 'Site Router']);
        NetworkInterface::factory()->create([
            'device_id' => $router->id, 'name' => 'ether1', 'description' => 'WAN - isp1 - Fibre', 'speed_mbps' => 100, 'oper_status' => 'up',
        ]);

        return $router;
    }

    private function baseline(Device $device, float $p10 = 20.0, float $p50 = 22.0, float $p90 = 25.0, float $loss = 0.0): void
    {
        DB::table('device_baselines')->insert([
            'device_id' => $device->id,
            'window_from' => $this->now->copy()->subDays(7), 'window_to' => $this->now->copy()->subHours(6),
            'samples' => 10000, 'down_samples' => 0,
            'rtt_p10' => $p10, 'rtt_p50' => $p50, 'rtt_p90' => $p90,
            'windows' => 1000, 'floor_p50' => $p10, 'floor_p95' => $p10 + 2, 'floor_mad' => 0.5,
            'loss_pct' => $loss, 'jitter_p50' => 1.0,
            'computed_at' => $this->now->copy()->subHours(6),
        ]);
    }

    /**
     * One sample a minute for the last $minutes. $rtt(i) is the round trip at minute i counted
     * back from now (0 = the latest), null = no reply; $loss(i) the loss %.
     */
    private function pings(Device $device, callable $rtt, ?callable $loss = null, int $minutes = 70): void
    {
        $partitions = app(ManageHistoryPartitions::class);
        $rows = [];
        for ($i = 1; $i <= $minutes; $i++) {
            $ts = $this->now->copy()->subMinutes($i);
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
        DB::table('ping_samples')->insert($rows);
    }

    /**
     * Outages that began so many minutes ago (negative = still to come), over within the minute.
     *
     * @param  list<int>  $ago
     */
    private function outages(Device $device, array $ago): void
    {
        foreach ($ago as $i) {
            $at = $this->now->copy()->subMinutes($i);
            Outage::factory()->create([
                'device_id' => $device->id, 'started_at' => $at, 'ended_at' => $at->copy()->addSeconds(40), 'duration_s' => 40,
            ]);
        }
    }

    private function traffic(NetworkInterface $port, float $bps, int $minutes = 10): void
    {
        $partitions = app(ManageHistoryPartitions::class);
        for ($i = 1; $i <= $minutes; $i++) {
            $ts = $this->now->copy()->subMinutes($i);
            $partitions->ensure('interface_samples', 'day', $ts);
            DB::table('interface_samples')->insert([
                'interface_id' => $port->id, 'ts' => $ts->format('Y-m-d H:i:s'),
                'bps_in' => $bps, 'bps_out' => $bps / 10, 'util_in' => null, 'util_out' => null,
            ]);
        }
    }

    private function evaluate(): void
    {
        app(EvaluateAlerts::class)();
    }

    public function test_a_latency_step_on_a_wan_router_fires_a_shadow_alert_with_its_evidence(): void
    {
        $this->policy();
        $router = $this->router();
        $this->baseline($router);
        // usually 20-25 ms; the last 10 minutes sit at 40 ms with no loss
        $this->pings($router, fn (int $i): float => $i <= 10 ? 40.0 : 21.0);
        $steady = $this->router(['name' => 'Steady Router']);
        $this->baseline($steady);
        $this->pings($steady, fn (int $i): float => 21.0);

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame("device:{$router->id}:health", $event->dedupe_key);
        $this->assertSame('firing', $event->status);
        $this->assertSame('path_change', $event->cause);
        $this->assertSame(['latency'], $event->evidence['signals']);
        $this->assertEqualsWithDelta(40.0, $event->evidence['latency']['p10_ms'], 0.01);
        $this->assertEqualsWithDelta(20.0, $event->evidence['latency']['usual_p10_ms'], 0.01);
        $this->assertStringContainsString('latency 40 ms, usually 22 ms', $event->message);
        $this->assertSame(0, AlertEvent::count(), 'shadow events stay out of the live list');
        Http::assertNothingSent();

        // back to normal -> resolved
        DB::table('ping_samples')->where('device_id', $router->id)->update(['rtt_ms' => 21.0]);
        $this->evaluate();
        $this->assertSame('resolved', AlertEvent::shadowOnly()->sole()->status);
    }

    public function test_latency_inside_the_usual_spread_or_below_the_ratio_does_not_fire(): void
    {
        $this->policy();
        // a jittery link (p10 20, p90 60): a 30 ms floor is 1.5x its usual but still inside its spread
        $jittery = $this->router();
        $this->baseline($jittery, 20.0, 35.0, 60.0);
        $this->pings($jittery, fn (int $i): float => $i <= 10 ? 30.0 : 21.0);
        // a slow, steady link (p10 100, p90 102): 120 ms is under p90 + 25% of the median (127 ms)
        $slow = $this->router(['name' => 'Slow']);
        $this->baseline($slow, 100.0, 101.0, 102.0);
        $this->pings($slow, fn (int $i): float => $i <= 10 ? 120.0 : 100.0);

        $this->evaluate();

        $this->assertSame(0, AlertEvent::shadowOnly()->count());
    }

    public function test_devices_without_a_wan_port_are_not_watched_but_internet_devices_are(): void
    {
        $this->policy();
        $switch = Device::factory()->create(['status' => DeviceStatus::Up, 'device_type' => DeviceType::Switch]);
        $this->baseline($switch);
        $this->pings($switch, fn (int $i): float => $i <= 10 ? 60.0 : 21.0);
        $isp = Device::factory()->create(['status' => DeviceStatus::Up, 'device_type' => DeviceType::Internet, 'name' => 'ISP gateway']);
        $this->baseline($isp);
        $this->pings($isp, fn (int $i): float => $i <= 10 ? 60.0 : 21.0);

        $this->evaluate();

        $this->assertSame(["device:{$isp->id}:health"], AlertEvent::shadowOnly()->pluck('dedupe_key')->all());
    }

    public function test_loss_over_the_hour_fires_with_a_level_and_a_lossy_link_is_judged_against_itself(): void
    {
        $this->policy();
        // every fifth sweep loses one ping in three: 6.7% over the hour on a link that never loses
        $router = $this->router();
        $this->baseline($router, loss: 0.05);
        $this->pings($router, fn (int $i): float => 21.0, fn (int $i): float => $i % 5 === 0 ? 33.33 : 0.0);
        // the same loss on a link that usually loses 1% is under 10x its usual
        $lossy = $this->router(['name' => 'Lossy']);
        $this->baseline($lossy, loss: 1.0);
        $this->pings($lossy, fn (int $i): float => 21.0, fn (int $i): float => $i % 5 === 0 ? 33.33 : 0.0);

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame("device:{$router->id}:health", $event->dedupe_key);
        $this->assertSame(['loss'], $event->evidence['signals']);
        $this->assertSame('critical', $event->evidence['loss']['level']);
        $this->assertEqualsWithDelta(6.67, $event->evidence['loss']['pct'], 0.01);
        $this->assertEqualsWithDelta(3.0, $event->evidence['loss']['limit_pct'], 0.001); // 3%, as 10x usual is only 0.5%
        $this->assertSame('provider', $event->cause);
        $this->assertStringContainsString('loss 6.7% over 60 min', $event->message);
    }

    public function test_drops_count_as_flapping_and_the_sweeps_around_them_are_not_loss(): void
    {
        $this->policy();
        $router = $this->router();
        $this->baseline($router);
        // three two-minute drops in the last half hour, with a partly lost sweep either side
        $down = [5, 6, 15, 16, 25, 26];
        $this->pings(
            $router,
            fn (int $i): ?float => in_array($i, $down, true) ? null : 21.0,
            fn (int $i): float => in_array($i - 1, $down, true) || in_array($i + 1, $down, true) ? 66.67 : 0.0,
        );
        $this->outages($router, [6, 16, 26, 45]); // the last one is too long ago
        // a link that loses a whole sweep now and then isn't flapping
        $blips = $this->router(['name' => 'Blips']);
        $this->baseline($blips);
        $this->pings($blips, fn (int $i): ?float => in_array($i, [3, 9, 14, 20, 27], true) ? null : 21.0);

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame(['flapping'], $event->evidence['signals']);
        $this->assertSame(3, $event->evidence['drops']);
        $this->assertSame('flapping', $event->cause);
        $this->assertEqualsWithDelta(0.0, $event->evidence['loss']['pct'], 0.001);
    }

    public function test_outages_too_short_for_the_saved_samples_still_count_as_flapping(): void
    {
        $this->policy();
        $router = $this->router();
        $this->baseline($router);
        $this->pings($router, fn (): float => 21.0); // every saved sample got its reply
        $this->outages($router, [4, 11, 22]);

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame(['flapping'], $event->evidence['signals']);
        $this->assertSame(3, $event->evidence['drops']);
    }

    public function test_a_busy_wan_port_makes_the_cause_saturation_also_for_an_internet_device_linked_to_it(): void
    {
        $this->policy();
        $router = $this->router();
        $port = $router->interfaces()->sole();
        $isp = Device::factory()->create(['status' => DeviceStatus::Up, 'device_type' => DeviceType::Internet, 'name' => 'ISP']);
        Link::create(['a_device_id' => $isp->id, 'b_device_id' => $router->id, 'b_interface_id' => $port->id]);
        foreach ([$router, $isp] as $d) {
            $this->baseline($d);
            $this->pings($d, fn (int $i): float => $i <= 10 ? 60.0 : 21.0);
        }
        $this->traffic($port, 95e6); // 95 Mbps on a 100 Mbps port

        $this->evaluate();

        $events = AlertEvent::shadowOnly()->get()->keyBy('dedupe_key');
        $this->assertCount(2, $events);
        foreach ([$router, $isp] as $d) {
            $event = $events["device:{$d->id}:health"];
            $this->assertSame('saturated', $event->cause);
            $this->assertSame('ether1', $event->evidence['traffic']['port']);
            // the port's graph is on the router, also for the internet device that borrows it
            $this->assertSame($port->id, $event->evidence['traffic']['interface_id']);
            $this->assertSame($router->id, $event->evidence['traffic']['device_id']);
            $this->assertTrue($event->evidence['traffic']['saturated']);
            $this->assertStringContainsString('WAN traffic 95 Mbps of 100 Mbps', $event->message);
        }
    }

    public function test_a_wan_port_slower_than_it_was_fires_until_it_is_back(): void
    {
        $this->policy();
        // a gigabit port that dropped to 100M yesterday
        $this->travelTo($this->now->copy()->subDays(3));
        $router = $this->router();
        $port = $router->interfaces()->sole();
        $port->update(['speed_mbps' => 1000]);
        $this->travelTo($this->now->copy()->subDay());
        $port->update(['speed_mbps' => 100]);
        $this->travelTo($this->now);
        $this->assertSame(3, InterfaceSpeedChange::where('interface_id', $port->id)->count());

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame("device:{$router->id}:iface:{$port->id}:speed", $event->dedupe_key);
        $this->assertSame('port_speed', $event->cause);
        $this->assertSame(1000, $event->evidence['usual_speed_mbps']);
        $this->assertStringContainsString('ether1 on Site Router', $event->message);
        $this->assertStringContainsString('is at 100 Mbps, it was 1 Gbps', $event->message);

        $port->update(['speed_mbps' => 1000]);
        $this->evaluate();
        $this->assertSame('resolved', AlertEvent::shadowOnly()->sole()->status);
    }

    public function test_down_devices_and_devices_out_of_scope_are_left_alone(): void
    {
        $in = $this->router();
        $out = $this->router(['name' => 'Elsewhere']);
        $down = $this->router(['name' => 'Down', 'status' => DeviceStatus::Down]);
        foreach ([$in, $out, $down] as $d) {
            $this->baseline($d);
            $this->pings($d, fn (int $i): float => $i <= 10 ? 60.0 : 21.0);
        }
        $this->policy(scope: ['type' => 'devices', 'device_ids' => [$in->id, $down->id]]);

        $this->evaluate();

        $this->assertSame(["device:{$in->id}:health"], AlertEvent::shadowOnly()->pluck('dedupe_key')->all());
    }

    public function test_a_flapping_device_keeps_its_hold_through_the_drops_and_fires_once(): void
    {
        $this->policy(['duration_minutes' => 20]);
        $router = $this->router();
        $this->baseline($router);
        // down for two minutes in every five, for hours
        $this->pings($router, fn (int $i): ?float => $i % 5 < 2 ? null : 21.0, minutes: 90);
        $this->outages($router, range(-40, 90, 5));

        $this->evaluate();
        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame('pending', $event->status);
        $started = $event->breach_started_at;

        // down at one evaluation, up at the next: the same event carries on
        foreach ([DeviceStatus::Down, DeviceStatus::Up, DeviceStatus::Down] as $status) {
            $this->later(5);
            $router->update(['status' => $status]);
            $this->evaluate();
            $this->assertSame($event->id, AlertEvent::shadowOnly()->sole()->id);
        }
        $this->assertSame('pending', $event->refresh()->status);

        $this->later(6);
        $this->evaluate();

        $event->refresh();
        $this->assertSame('firing', $event->status);
        $this->assertSame('flapping', $event->cause);
        $this->assertTrue($started->equalTo($event->breach_started_at));

        // and it doesn't clear while the device is up between drops, or down again
        foreach ([DeviceStatus::Up, DeviceStatus::Down] as $status) {
            $this->later(5);
            $router->update(['status' => $status]);
            $this->evaluate();
            $this->assertSame('firing', AlertEvent::shadowOnly()->sole()->status);
        }
    }

    public function test_a_device_that_went_down_and_stayed_down_is_not_flapping(): void
    {
        $this->policy();
        $router = $this->router(['status' => DeviceStatus::Down]);
        $this->baseline($router);
        // it flapped 40 to 60 minutes ago, then went down for good
        $this->pings($router, fn (int $i): ?float => $i < 40 || in_array($i, [45, 46, 51, 52, 57, 58], true) ? null : 21.0);
        $this->outages($router, [58, 52, 46, 39]);

        $this->evaluate();

        $this->assertSame(0, AlertEvent::shadowOnly()->count());
    }

    public function test_a_down_flapping_device_reports_only_the_flapping(): void
    {
        $this->policy();
        $router = $this->router(['status' => DeviceStatus::Down]);
        $this->baseline($router);
        $port = $router->interfaces()->sole();
        $port->update(['speed_mbps' => 1000]);
        $this->travelTo($this->now->copy()->addSecond());
        $port->update(['speed_mbps' => 100]); // slower than it was, but the device is down
        $down = [1, 2, 13, 14, 25, 26];
        // slow and lossy as well: old news while it's down
        $this->pings($router, fn (int $i): ?float => in_array($i, $down, true) ? null : 60.0, fn (): float => 10.0);
        $this->outages($router, [26, 14, 2]);

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame("device:{$router->id}:health", $event->dedupe_key);
        $this->assertSame(['flapping'], $event->evidence['signals']);

        // back up, the rest counts again
        $router->update(['status' => DeviceStatus::Up]);
        AlertEvent::withShadow()->delete();
        $this->evaluate();
        $this->assertSame(2, AlertEvent::shadowOnly()->count());
        $this->assertSame(
            ['latency', 'loss', 'flapping'],
            AlertEvent::shadowOnly()->where('dedupe_key', "device:{$router->id}:health")->sole()->evidence['signals'],
        );
    }

    public function test_a_sustained_policy_waits_and_records_the_numbers_it_fired_with(): void
    {
        $this->policy(['duration_minutes' => 20]);
        $router = $this->router();
        $this->baseline($router);
        $this->pings($router, fn (int $i): float => $i <= 10 ? 40.0 : 21.0);

        $this->evaluate();
        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame('pending', $event->status);
        $this->assertSame('path_change', $event->cause);

        DB::table('ping_samples')->where('device_id', $router->id)->delete();
        $this->travelTo($this->now->copy()->addMinutes(21));
        $this->now = now()->copy();
        $this->pings($router, fn (int $i): float => $i <= 10 ? 50.0 : 21.0);
        $this->evaluate();

        $event->refresh();
        $this->assertSame('firing', $event->status);
        $this->assertEqualsWithDelta(50.0, $event->evidence['latency']['p10_ms'], 0.01);
    }

    /** An internet device on the router's WAN port, linked the way the topology page links them. */
    private function isp(Device $router, string $name = 'ISP'): Device
    {
        $isp = Device::factory()->create(['status' => DeviceStatus::Up, 'device_type' => DeviceType::Internet, 'name' => $name]);
        Link::create(['a_device_id' => $isp->id, 'b_device_id' => $router->id, 'b_interface_id' => $router->interfaces()->first()->id]);

        return $isp;
    }

    /** Time passes and the pings keep coming in the same pattern: move them along with the clock. */
    private function later(int $minutes): void
    {
        $this->now = $this->now->copy()->addMinutes($minutes);
        $this->travelTo($this->now);
        DB::update('UPDATE ping_samples SET ts = ts + make_interval(mins => ?)', [$minutes]);
    }

    private function slow(Device $device): void
    {
        $this->baseline($device);
        $this->pings($device, fn (int $i): float => $i <= 10 ? 60.0 : 21.0);
    }

    public function test_a_router_behind_a_sick_provider_is_grouped_under_it_and_not_sent_on_its_own(): void
    {
        $this->policy(['shadow' => false]);
        $router = $this->router();
        $isp = $this->isp($router, 'Spectrum');
        $this->slow($router);
        $this->slow($isp);

        $this->evaluate();

        $root = AlertEvent::where('dedupe_key', "device:{$isp->id}:health")->sole();
        $child = AlertEvent::where('dedupe_key', "device:{$router->id}:health")->sole();
        $this->assertNull($root->root_event_id);
        $this->assertSame($root->id, $child->root_event_id);
        $this->assertSame('firing', $root->status);
        $this->assertStringContainsString('Also affected behind it: Site Router', $root->message);
        $this->assertSame(1, $root->evidence['behind']);
        $this->assertStringContainsString('Upstream Spectrum', $child->message);
        // the router waits out the grace period, and then it's grouped: one message in all
        $this->assertSame('pending', $child->status);
        Http::assertSentCount(1);

        $this->later(21);
        $this->evaluate();
        $this->assertSame('firing', $child->fresh()->status);
        Http::assertSentCount(1);

        // both recover: only the root's recovery is sent
        DB::table('ping_samples')->update(['rtt_ms' => 21.0]);
        $this->evaluate();
        $this->assertSame(['resolved', 'resolved'], AlertEvent::orderBy('id')->pluck('status')->all());
        Http::assertSentCount(2);
    }

    public function test_a_device_with_upstreams_holds_for_the_grace_period_and_one_without_fires_at_once(): void
    {
        $this->policy(['shadow' => false]);
        $router = $this->router();
        $this->isp($router); // healthy
        $this->slow($router);
        $alone = $this->router(['name' => 'Alone']);
        $this->slow($alone);

        $this->evaluate();

        $this->assertSame('pending', AlertEvent::where('dedupe_key', "device:{$router->id}:health")->sole()->status);
        $this->assertSame('firing', AlertEvent::where('dedupe_key', "device:{$alone->id}:health")->sole()->status);
        Http::assertSentCount(1);

        $this->later(21);
        $this->evaluate();
        $this->assertSame('firing', AlertEvent::where('dedupe_key', "device:{$router->id}:health")->sole()->status);
        Http::assertSentCount(2);
    }

    public function test_a_grouped_alert_is_sent_once_its_upstream_clears_and_it_carries_on(): void
    {
        $this->policy(['shadow' => false, 'upstream_grace_minutes' => 0]);
        $router = $this->router();
        $isp = $this->isp($router);
        $this->slow($router);
        $this->slow($isp);
        $this->evaluate();
        Http::assertSentCount(1); // the ISP's
        $child = AlertEvent::where('dedupe_key', "device:{$router->id}:health")->sole();
        $this->assertSame('firing', $child->status);
        $this->assertNotNull($child->root_event_id);

        DB::table('ping_samples')->where('device_id', $isp->id)->update(['rtt_ms' => 21.0]);
        $this->evaluate();
        $this->evaluate(); // and not again on the next pass

        $child->refresh();
        $this->assertNull($child->root_event_id);
        $this->assertSame('firing', $child->status);
        $this->assertStringNotContainsString('Upstream', $child->message);
        Http::assertSentCount(3); // + the ISP's recovery, + the router on its own
    }

    public function test_a_router_slower_while_one_of_its_connections_is_down_has_failed_over(): void
    {
        $this->policy();
        $router = $this->router();
        $isp = $this->isp($router, 'Spectrum');
        $isp->update(['status' => DeviceStatus::Down]);
        $this->slow($router);

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame('failover', $event->cause);
        $this->assertSame([$isp->id], $event->evidence['upstream_down']);
        $this->assertMatchesRegularExpression('/Likely cause: failover, Spectrum \\([0-9.]+\\) is down\\.$/', $event->message);
    }

    public function test_a_paused_upstream_that_last_read_down_is_not_a_failover(): void
    {
        $this->policy();
        $router = $this->router();
        $this->isp($router, 'Spectrum')->update(['status' => DeviceStatus::Down, 'monitored' => false]);
        $this->slow($router);

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame('path_change', $event->cause);
        $this->assertArrayNotHasKey('upstream_down', $event->evidence);
        $this->assertStringNotContainsString('failover', $event->message);
    }

    public function test_an_alert_does_not_recover_while_its_device_is_down(): void
    {
        $this->policy(['shadow' => false, 'duration_minutes' => 20]);
        $router = $this->router();
        $this->slow($router);
        $this->evaluate();
        $this->later(21);
        $this->evaluate();
        $event = AlertEvent::sole();
        $this->assertSame('firing', $event->status);
        Http::assertSentCount(1);

        // It goes down for good: no latency to judge any more, but nothing has recovered.
        $router->update(['status' => DeviceStatus::Down]);
        foreach ([1, 21, 60] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->evaluate();
            $this->assertSame('firing', $event->refresh()->status);
        }
        Http::assertSentCount(1);

        // Back up and healthy: the recovery window starts now, not when it went down.
        $router->update(['status' => DeviceStatus::Up]);
        $this->evaluate();
        $this->assertSame('resolving', $event->refresh()->status);
        Http::assertSentCount(1);

        // Another outage inside the window starts it over.
        $router->update(['status' => DeviceStatus::Down]);
        $this->travel(21)->minutes();
        $this->evaluate();
        $this->assertSame('firing', $event->refresh()->status);
        $this->assertNull($event->recovery_started_at);

        $router->update(['status' => DeviceStatus::Up]);
        $this->evaluate();
        $this->travel(21)->minutes();
        $this->evaluate();
        $this->assertSame('resolved', $event->refresh()->status);
        Http::assertSentCount(2);
    }

    public function test_a_pending_alert_is_still_dropped_when_its_device_goes_down(): void
    {
        $this->policy(['duration_minutes' => 20]);
        $router = $this->router();
        $this->slow($router);
        $this->evaluate();
        $this->assertSame('pending', AlertEvent::shadowOnly()->sole()->status);

        $router->update(['status' => DeviceStatus::Down]);
        $this->evaluate();

        $this->assertSame(0, AlertEvent::shadowOnly()->count());
    }

    public function test_a_down_device_that_is_paused_or_out_of_scope_does_not_keep_its_alert_open(): void
    {
        $paused = $this->router();
        $moved = $this->router(['name' => 'Moved']);
        $this->slow($paused);
        $this->slow($moved);
        $policy = $this->policy(scope: ['type' => 'devices', 'device_ids' => [$paused->id, $moved->id]]);
        $this->evaluate();
        $this->assertSame(2, AlertEvent::shadowOnly()->where('status', 'firing')->count());

        $paused->update(['status' => DeviceStatus::Down, 'monitored' => false]);
        $moved->update(['status' => DeviceStatus::Down]);
        $policy->update(['scope' => ['type' => 'devices', 'device_ids' => [$paused->id]]]);
        $this->evaluate();

        $this->assertSame(2, AlertEvent::shadowOnly()->where('status', 'resolved')->count());
    }

    public function test_the_policy_api_accepts_and_checks_the_thresholds(): void
    {
        $this->actingAsUser();
        $base = ['name' => 'Connection health', 'condition' => 'connection_health'];

        $this->postJson('/api/alert-policies', $base + ['params' => ['latency_ratio' => 0.5, 'loss_pct' => 0, 'flap_drops' => 1]])
            ->assertUnprocessable()->assertJsonValidationErrors(['params.latency_ratio', 'params.loss_pct', 'params.flap_drops']);
        $this->postJson('/api/alert-policies', $base + ['params' => [
            'shadow' => true, 'duration_minutes' => 20, 'latency_margin_ms' => 5, 'latency_margin_pct' => 25,
            'latency_ratio' => 1.3, 'loss_pct' => 3, 'loss_critical_pct' => 5, 'loss_ratio' => 10, 'flap_drops' => 3,
            'upstream_grace_minutes' => 20,
        ]])->assertCreated();

        $saved = AlertPolicy::where('condition', 'connection_health')->sole();
        $this->assertTrue($saved->params['shadow']);
        $this->assertEquals(1.3, $saved->params['latency_ratio']);
    }
}
