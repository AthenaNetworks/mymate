<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\Alerts\SiteHealth;
use App\Actions\History\ManageHistoryPartitions;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Enums\UpgradeStatus;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\DeviceUpgrade;
use App\Models\Link;
use App\Models\NetworkInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The site_health condition: restarts, uplink speed drops and slow segments inside a site. The
 * site in most tests is one router with two switches and a printer behind it, three APs behind
 * the first switch and two behind the second, all on 10.4.x.x. Policies run as trial runs.
 */
class SiteHealthAlertTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $now;

    /** @var array<string, Device> */
    private array $site = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = Carbon::parse('2026-12-18 15:00:00');
        $this->travelTo($this->now);
        Http::fake();
        Cache::forget(SiteHealth::SLOW_CACHE_KEY);
    }

    /** @param  array<string, mixed>  $params */
    private function policy(array $params = []): AlertPolicy
    {
        $policy = AlertPolicy::factory()->create([
            'condition' => AlertCondition::SiteHealth,
            'params' => $params + ['shadow' => true],
        ]);
        $policy->transports()->attach(AlertTransport::factory()->create());

        return $policy;
    }

    private function device(string $name, DeviceType $type, string $ip, ?Device $parent = null): Device
    {
        return Device::factory()->create([
            'name' => $name, 'device_type' => $type, 'mgmt_ip' => $ip, 'status' => DeviceStatus::Up,
            'parent_device_id' => $parent?->id,
        ]);
    }

    /** The router, SW1 (AP1-3 behind it), SW2 (AP4-5) and a printer, each with a baseline. */
    private function buildSite(): void
    {
        $r = $this->device('Site Router', DeviceType::Router, '10.4.0.1');
        NetworkInterface::factory()->create([
            'device_id' => $r->id, 'name' => 'ether1', 'description' => 'WAN - isp1', 'speed_mbps' => 100, 'oper_status' => 'up',
        ]);
        $sw1 = $this->device('SW1', DeviceType::Switch, '10.4.0.71', $r);
        $sw2 = $this->device('SW2', DeviceType::Switch, '10.4.0.72', $r);
        $this->site = [
            'router' => $r, 'sw1' => $sw1, 'sw2' => $sw2,
            'ap1' => $this->device('AP1', DeviceType::Ap, '10.4.0.81', $sw1),
            'ap2' => $this->device('AP2', DeviceType::Ap, '10.4.0.82', $sw1),
            'ap3' => $this->device('AP3', DeviceType::Ap, '10.4.0.83', $sw1),
            'ap4' => $this->device('AP4', DeviceType::Ap, '10.4.0.84', $sw2),
            'ap5' => $this->device('AP5', DeviceType::Ap, '10.4.0.85', $sw2),
            'printer' => $this->device('Printer', DeviceType::Unknown, '10.4.7.11', $r),
        ];
        foreach ($this->site as $d) {
            $this->baseline($d);
        }
    }

    private function baseline(Device $device, float $p10 = 20.0, float $p50 = 22.0, float $p90 = 25.0): void
    {
        DB::table('device_baselines')->insert([
            'device_id' => $device->id,
            'window_from' => $this->now->copy()->subDays(7), 'window_to' => $this->now->copy()->subHours(6),
            'samples' => 10000, 'down_samples' => 0,
            'rtt_p10' => $p10, 'rtt_p50' => $p50, 'rtt_p90' => $p90,
            'windows' => 1000, 'floor_p50' => $p10, 'floor_p95' => $p10 + 2, 'floor_mad' => 0.5,
            'loss_pct' => 0.0, 'jitter_p50' => 1.0,
            'computed_at' => $this->now->copy()->subHours(6),
        ]);
    }

    /** Ten minutes of one-minute samples at $rtt ms. */
    private function pings(Device $device, float $rtt): void
    {
        $partitions = app(ManageHistoryPartitions::class);
        $rows = [];
        for ($i = 1; $i <= 10; $i++) {
            $ts = $this->now->copy()->subMinutes($i);
            $partitions->ensure('ping_samples', 'day', $ts);
            $rows[] = ['device_id' => $device->id, 'ts' => $ts->format('Y-m-d H:i:s'), 'rtt_ms' => $rtt, 'loss_pct' => 0.0, 'jitter_ms' => 1.0];
        }
        DB::table('ping_samples')->insert($rows);
    }

    /** Everyone at their usual 21 ms, except $slow at 51 ms (30 ms slower). */
    private function sitePings(array $slow): void
    {
        foreach ($this->site as $key => $d) {
            $this->pings($d, in_array($key, $slow, true) ? 51.0 : 21.0);
        }
    }

    private function reboot(Device $device, Carbon $at): void
    {
        DB::table('device_reboots')->insert([
            'device_id' => $device->id, 'booted_at' => $at->format('Y-m-d H:i:s'), 'previous_uptime_s' => 7200,
            'created_at' => $at->format('Y-m-d H:i:s'),
        ]);
    }

    private function evaluate(): void
    {
        app(EvaluateAlerts::class)();
    }

    // ---- Segment slow ---------------------------------------------------------------------

    public function test_a_switch_and_the_devices_behind_it_slower_than_the_site_fire_one_segment_alert(): void
    {
        $this->policy();
        $this->buildSite();
        $this->sitePings(['sw1', 'ap1', 'ap2', 'ap3']);

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $sw1 = $this->site['sw1'];
        $this->assertSame("device:{$sw1->id}:segment", $event->dedupe_key);
        $this->assertSame('segment', $event->cause);
        $this->assertSame(3, $event->evidence['slow_count']);
        $this->assertSame(3, $event->evidence['checked_count']);
        $this->assertSame('topology', $event->evidence['site']['source']);
        $this->assertSame('Site Router', $event->evidence['site']['label']);
        // the reference leaves SW1's branch out: router, SW2, AP4, AP5, printer, none of them slower
        $this->assertSame(5, $event->evidence['reference']['devices']);
        $this->assertEqualsWithDelta(1.0, $event->evidence['reference']['rise_ms'], 0.01); // 21 ms against a usual 20
        $this->assertEqualsWithDelta(51.0, $event->evidence['latency']['p10_ms'], 0.01);
        $this->assertStringContainsString('SW1 (10.4.0.71) and 3 of 3 devices behind it are slower than the rest of site Site Router, by 30 ms', $event->message);
    }

    public function test_a_device_slow_on_its_own_goes_on_the_slow_to_answer_list_not_out_as_an_alert(): void
    {
        $this->policy();
        $this->buildSite();
        // the printer alone (no sibling end device), and SW2 with nothing behind it slow
        $this->sitePings(['printer', 'sw2']);

        $this->evaluate();

        $this->assertSame(0, AlertEvent::shadowOnly()->count());
        $slow = collect(Cache::get(SiteHealth::SLOW_CACHE_KEY)['devices'])->keyBy('name');
        $this->assertEqualsCanonicalizing(['Printer', 'SW2'], $slow->keys()->all());
        $this->assertSame('alone', $slow['Printer']['reason']);
        $this->assertEqualsWithDelta(30.0, $slow['Printer']['excess_ms'], 0.01);

        $this->actingAsUser();
        $this->getJson('/api/site-health/slow')->assertOk()
            ->assertJsonCount(2, 'data.devices')
            ->assertJsonPath('data.devices.0.site', 'Site Router');
    }

    public function test_two_slow_end_devices_on_one_switch_fire_a_segment_alert_on_the_switch(): void
    {
        $this->policy();
        $this->buildSite();
        $this->sitePings(['ap4', 'ap5']);

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $sw2 = $this->site['sw2'];
        $this->assertSame("device:{$sw2->id}:segment", $event->dedupe_key);
        $this->assertSame(2, $event->evidence['slow_count']);
        $this->assertStringContainsString('Devices behind SW2 (10.4.0.72) (2 of 2) are slower than the rest of site', $event->message);
        $this->assertStringContainsString('AP4 +30 ms', $event->message);
    }

    public function test_a_slow_segment_at_a_site_whose_wan_is_full_is_not_alerted(): void
    {
        $this->policy();
        $this->buildSite();
        $this->sitePings(['sw1', 'ap1', 'ap2', 'ap3']);
        $wan = $this->site['router']->interfaces()->sole();
        $partitions = app(ManageHistoryPartitions::class);
        for ($i = 1; $i <= 10; $i++) {
            $ts = $this->now->copy()->subMinutes($i);
            $partitions->ensure('interface_samples', 'day', $ts);
            DB::table('interface_samples')->insert(['interface_id' => $wan->id, 'ts' => $ts->format('Y-m-d H:i:s'), 'bps_in' => 95e6, 'bps_out' => 5e6]);
        }

        $this->evaluate();

        $this->assertSame(0, AlertEvent::shadowOnly()->count());
        $slow = collect(Cache::get(SiteHealth::SLOW_CACHE_KEY)['devices']);
        $this->assertCount(4, $slow);
        $this->assertSame(['wan_busy'], $slow->pluck('reason')->unique()->values()->all());
    }

    public function test_the_whole_site_slower_is_not_a_segment(): void
    {
        $this->policy();
        $this->buildSite();
        $this->sitePings(array_keys($this->site));

        $this->evaluate();

        $this->assertSame(0, AlertEvent::shadowOnly()->count());
        $this->assertSame([], Cache::get(SiteHealth::SLOW_CACHE_KEY)['devices']);
    }

    // ---- Restarts -------------------------------------------------------------------------

    public function test_a_device_restarting_twice_in_a_day_fires_but_once_or_during_an_upgrade_does_not(): void
    {
        $this->policy();
        $twice = $this->device('AP twice', DeviceType::Ap, '10.9.0.1');
        $once = $this->device('AP once', DeviceType::Ap, '10.9.0.2');
        $upgraded = $this->device('Switch upgraded', DeviceType::Switch, '10.9.0.3');
        $old = $this->device('AP last week', DeviceType::Ap, '10.9.0.4');
        $this->reboot($twice, $this->now->copy()->subHours(5));
        $this->reboot($twice, $this->now->copy()->subMinutes(30));
        $this->reboot($once, $this->now->copy()->subHours(2));
        $this->reboot($upgraded, $this->now->copy()->subHours(3));
        $this->reboot($upgraded, $this->now->copy()->subMinutes(40));
        DeviceUpgrade::create([
            'device_id' => $upgraded->id, 'status' => UpgradeStatus::Done, 'from_version' => '1', 'to_version' => '2',
            'queued_at' => $this->now->copy()->subMinutes(50), 'started_at' => $this->now->copy()->subMinutes(45),
            'finished_at' => $this->now->copy()->subMinutes(35),
        ]);
        $this->reboot($old, $this->now->copy()->subDays(3));
        $this->reboot($old, $this->now->copy()->subDays(2));

        $this->evaluate();

        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame("device:{$twice->id}:restarts", $event->dedupe_key);
        $this->assertSame('restarting', $event->cause);
        $this->assertSame(2, $event->evidence['restarts']);
        $this->assertStringContainsString('AP twice (10.9.0.1): restarted 2 times in the last 24 h, the last at 2026-12-18 14:30 UTC (it had been up 2 h 0 min)', $event->message);
    }

    public function test_an_alert_does_not_recover_while_its_device_is_down(): void
    {
        $this->policy();
        $this->buildSite();
        $this->reboot($this->site['ap1'], $this->now->copy()->subHours(5));
        $this->reboot($this->site['ap1'], $this->now->copy()->subHour());
        $this->evaluate();
        $event = AlertEvent::shadowOnly()->sole();
        $this->assertSame('firing', $event->status);

        $this->site['ap1']->update(['status' => DeviceStatus::Down]);
        $this->travel(25)->hours();
        $this->evaluate();
        $this->assertSame('firing', $event->refresh()->status);

        $this->site['ap1']->update(['status' => DeviceStatus::Up]);
        $this->evaluate();
        $this->assertSame('resolved', $event->refresh()->status);
    }

    public function test_aps_that_restart_with_their_switch_are_grouped_under_it(): void
    {
        $this->policy();
        $sw = $this->device('Office SW2', DeviceType::Switch, '10.9.0.10');
        $ap1 = $this->device('Office AP1', DeviceType::Ap, '10.9.0.11', $sw);
        $ap2 = $this->device('Office AP2', DeviceType::Ap, '10.9.0.12', $sw);
        foreach ([180, 20] as $ago) {
            $this->reboot($sw, $this->now->copy()->subMinutes($ago));
            $this->reboot($ap1, $this->now->copy()->subMinutes($ago - 2));
            $this->reboot($ap2, $this->now->copy()->subMinutes($ago - 2));
        }

        $this->evaluate();

        $events = AlertEvent::shadowOnly()->get()->keyBy('dedupe_key');
        $this->assertCount(3, $events);
        $root = $events["device:{$sw->id}:restarts"];
        $this->assertNull($root->root_event_id);
        $this->assertSame(2, $root->evidence['behind']);
        $this->assertStringContainsString('Restarted with it: Office AP1 (10.9.0.11), Office AP2 (10.9.0.12).', $root->message);
        foreach ([$ap1, $ap2] as $ap) {
            $this->assertSame($root->id, $events["device:{$ap->id}:restarts"]->root_event_id);
        }
    }

    // ---- Uplink speed ---------------------------------------------------------------------

    public function test_an_uplink_slower_than_it_was_fires_on_either_end_of_the_link(): void
    {
        $this->policy();
        $sw = $this->device('SW1', DeviceType::Switch, '10.9.0.20');
        $ap = $this->device('AP1', DeviceType::Ap, '10.9.0.21', $sw);
        $other = $this->device('AP2', DeviceType::Ap, '10.9.0.22', $sw);

        $this->travelTo($this->now->copy()->subDays(3));
        $eth0 = NetworkInterface::factory()->create(['device_id' => $ap->id, 'name' => 'eth0', 'speed_mbps' => 1000, 'oper_status' => 'up']);
        $swPort = NetworkInterface::factory()->create(['device_id' => $sw->id, 'name' => 'port5', 'speed_mbps' => 1000, 'oper_status' => 'up']);
        Link::create(['a_device_id' => $ap->id, 'a_interface_id' => $eth0->id, 'b_device_id' => $sw->id]);
        // AP2's own port isn't known: the switch's end of the link is used
        Link::create(['a_device_id' => $other->id, 'b_device_id' => $sw->id, 'b_interface_id' => $swPort->id]);
        $this->travelTo($this->now->copy()->subDay());
        $eth0->update(['speed_mbps' => 100]);
        $swPort->update(['speed_mbps' => 100]);
        $this->travelTo($this->now);

        $this->evaluate();

        $events = AlertEvent::shadowOnly()->get()->keyBy('dedupe_key');
        $this->assertCount(2, $events);
        $own = $events["device:{$ap->id}:uplink:{$eth0->id}"];
        $this->assertSame('port_speed', $own->cause);
        $this->assertSame(1000, $own->evidence['usual_speed_mbps']);
        $this->assertSame($ap->id, $own->evidence['port_device_id']);
        $this->assertStringContainsString('Uplink eth0 of AP1 (10.9.0.21) is at 100 Mbps, it was 1 Gbps', $own->message);
        $far = $events["device:{$other->id}:uplink:{$swPort->id}"];
        $this->assertSame($sw->id, $far->evidence['port_device_id']);
        $this->assertStringContainsString('The uplink to AP2 (10.9.0.22) (port5 on SW1 (10.9.0.20)) is at 100 Mbps', $far->message);
    }

    // ---- Policy ---------------------------------------------------------------------------

    public function test_the_policy_api_accepts_and_checks_the_site_health_settings(): void
    {
        $this->actingAsUser();
        $this->postJson('/api/alert-policies', [
            'name' => 'Site health', 'condition' => 'site_health',
            'params' => ['restart_count' => 3, 'restart_hours' => 12, 'segment_margin_ms' => 8, 'segment_margin_pct' => 30, 'shadow' => true],
        ])->assertCreated()->assertJsonPath('data.params.restart_count', 3);
        $this->postJson('/api/alert-policies', [
            'name' => 'Bad', 'condition' => 'site_health', 'params' => ['restart_count' => 0, 'restart_hours' => 500],
        ])->assertUnprocessable()->assertJsonValidationErrors(['params.restart_count', 'params.restart_hours']);
    }
}
