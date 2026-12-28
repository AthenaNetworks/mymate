<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\Outages\RecordOutage;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\Link;
use App\Models\MaintenanceWindow;
use App\Models\Outage;
use App\Support\CutOffHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Device-down alerts for devices behind an upstream that has just come back. */
class RecoveryWaitTest extends TestCase
{
    use RefreshDatabase;

    private Carbon $start;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->start = Carbon::parse('2026-01-10 09:00:00');
        Carbon::setTestNow($this->start);
    }

    /** @param  array<string, mixed>  $params */
    private function policy(array $params = []): AlertPolicy
    {
        $policy = AlertPolicy::factory()->create(['condition' => AlertCondition::DeviceDown, 'params' => $params + ['duration_minutes' => 1]]);
        $policy->transports()->attach(AlertTransport::factory()->create());

        return $policy;
    }

    private function device(string $name, ?Device $parent = null, ?DeviceType $type = null): Device
    {
        return Device::factory()->create(array_filter([
            'name' => $name, 'status' => DeviceStatus::Up, 'parent_device_id' => $parent?->id, 'device_type' => $type,
        ]));
    }

    /** Take devices down or bring them back as the ping sweep does: status and outage together. */
    private function down(Device ...$devices): void
    {
        foreach ($devices as $d) {
            $d->update(['status' => DeviceStatus::Down, 'last_change' => now()]);
            app(RecordOutage::class)->open($d);
        }
    }

    private function up(Device ...$devices): void
    {
        foreach ($devices as $d) {
            $d->update(['status' => DeviceStatus::Up, 'last_change' => now()]);
            app(RecordOutage::class)->close($d);
        }
    }

    /** Evaluate every 12 seconds, like the loop, until this many seconds after the start. */
    private function runUntil(int $seconds): void
    {
        while (now()->lt($this->start->copy()->addSeconds($seconds))) {
            app(EvaluateAlerts::class)();
            Carbon::setTestNow(now()->addSeconds(12));
        }
        Carbon::setTestNow($this->start->copy()->addSeconds($seconds));
        app(EvaluateAlerts::class)();
    }

    /** @return list<string> the text of every message sent so far */
    private function sent(): array
    {
        return collect(Http::recorded())->map(fn ($r) => (string) $r[0]['text'])->values()->all();
    }

    private function eventFor(Device $d): ?AlertEvent
    {
        return AlertEvent::where('dedupe_key', "device:{$d->id}")->latest('id')->first();
    }

    public function test_devices_still_booting_after_a_power_loss_dont_alert(): void
    {
        $this->policy();
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);
        $ap = $this->device('AP-01', $switch);

        $this->down($router, $switch, $ap);
        $this->runUntil(1200);
        $this->up($router);
        $this->runUntil(1200 + 240);  // the switch takes 4 minutes
        $this->up($switch);
        $this->runUntil(1440 + 240);  // and the access point 4 more: 8 after the router
        $this->up($ap);
        $this->runUntil(1680 + 600);

        $sent = $this->sent();
        $this->assertCount(2, $sent);
        $this->assertStringContainsString('MDF-RTR-01', $sent[0]);
        $this->assertStringContainsString('MDF-RTR-01', $sent[1]);
        $this->assertSame(1, AlertEvent::count()); // the ones that waited leave nothing behind
    }

    public function test_a_device_that_outlasts_its_wait_alerts_once_and_says_why(): void
    {
        $this->policy();
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-02', $router);
        $ap = $this->device('AP-04', $switch);

        $this->down($router, $switch, $ap);
        $this->runUntil(600);
        $this->up($router);
        $this->runUntil(720);
        $this->up($switch);
        $this->runUntil(720 + 290);
        $this->assertSame('pending', $this->eventFor($ap)->status);
        $this->assertCount(2, $this->sent());

        $this->runUntil(720 + 1200);
        $sent = $this->sent();
        $this->assertCount(3, $sent);
        $this->assertStringContainsString('AP-04', $sent[2]);
        $this->assertStringContainsString('is still down, 5 minutes after SW-02 came back.', $sent[2]);
        $event = $this->eventFor($ap);
        $this->assertSame('firing', $event->status);
        $this->assertTrue($event->breach_started_at->equalTo($this->start)); // down since the outage began

        $this->up($ap);
        $this->runUntil(720 + 1200 + 120);
        $this->assertCount(4, $this->sent());
        $this->assertSame('resolved', $this->eventFor($ap)->status);
    }

    public function test_a_switch_as_the_top_device_works_the_same(): void
    {
        $this->policy();
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);
        $ap = $this->device('AP-01', $switch);

        $this->down($switch, $ap);
        $this->runUntil(300);
        $this->up($switch);
        $this->runUntil(300 + 180);
        $this->up($ap);
        $this->runUntil(1200);

        $this->assertCount(2, $this->sent());
        $this->assertNull($this->eventFor($ap));
    }

    public function test_an_internet_connection_as_the_top_device_through_map_links(): void
    {
        $this->policy(['use_links' => true]);
        $isp = $this->device('ISP', null, DeviceType::Internet);
        $router = $this->device('MDF-RTR-01', null, DeviceType::Router);
        $switch = $this->device('SW-01', null, DeviceType::Switch);
        Link::create(['a_device_id' => $isp->id, 'b_device_id' => $router->id]);
        Link::create(['a_device_id' => $router->id, 'b_device_id' => $switch->id]);

        $this->down($isp, $router, $switch);
        $this->runUntil(600);
        $this->up($isp, $router);
        $this->runUntil(600 + 240);
        $this->assertCount(2, $this->sent());
        $this->runUntil(600 + 360);

        $this->assertCount(3, $this->sent());
        // Both came back together: the one it's directly behind is named.
        $this->assertStringContainsString('SW-01', $this->sent()[2]);
        $this->assertStringContainsString('after MDF-RTR-01 came back', $this->sent()[2]);
    }

    public function test_with_several_ways_up_the_clock_starts_when_the_first_one_is_back(): void
    {
        $this->policy(['use_links' => true]);
        $a = $this->device('ISP-A', null, DeviceType::Internet);
        $b = $this->device('ISP-B', null, DeviceType::Internet);
        $router = $this->device('MDF-RTR-01', null, DeviceType::Router);
        Link::create(['a_device_id' => $a->id, 'b_device_id' => $router->id]);
        Link::create(['a_device_id' => $b->id, 'b_device_id' => $router->id]);

        $this->down($a, $b, $router);
        $this->runUntil(600);
        $this->up($a);
        $this->runUntil(600 + 200);
        $this->up($b); // doesn't start it again
        $this->runUntil(600 + 290);
        $this->assertSame('pending', $this->eventFor($router)->status);
        $this->runUntil(600 + 312);

        $this->assertSame('firing', $this->eventFor($router)->status);
        $this->assertStringContainsString('after ISP-A came back', $this->eventFor($router)->message);
    }

    public function test_a_clock_already_running_when_the_upstream_drops_doesnt_carry_on(): void
    {
        $this->policy();
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);

        // The switch is seen down one sweep before its router, so its hold has started.
        $this->down($switch);
        $this->runUntil(24);
        $this->assertSame('pending', $this->eventFor($switch)->status);
        $this->down($router);
        $this->runUntil(624);
        $this->up($router);
        $this->runUntil(624 + 240);

        $this->assertSame('pending', $this->eventFor($switch)->status);
        $this->up($switch);
        $this->runUntil(1200);
        $this->assertNull($this->eventFor($switch));
        $this->assertCount(2, $this->sent()); // the router's two
    }

    public function test_an_upstream_that_flaps_pauses_the_clock_and_doesnt_restart_it(): void
    {
        $this->policy();
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);

        $this->down($router, $switch);
        $this->runUntil(120);
        // Up 2 minutes, down 2 minutes, over and over: 5 minutes of way up are complete at 120 + 9 * 60.
        foreach ([120, 360, 600] as $t) {
            $this->up($router);
            if ($t < 600) {
                $this->runUntil($t + 120);
                $this->assertNotSame('firing', $this->eventFor($switch)?->status);
                $this->down($router);
                $this->runUntil($t + 240);
            }
        }
        $this->runUntil(600 + 48);
        $this->assertSame('pending', $this->eventFor($switch)->status);
        $this->runUntil(600 + 72);
        $this->assertSame('firing', $this->eventFor($switch)->status);
    }

    public function test_the_longer_of_the_wait_and_the_hold_applies_not_the_sum(): void
    {
        $this->policy(['duration_minutes' => 10]);
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);

        $this->down($router, $switch);
        $this->runUntil(1200);
        $this->up($router);
        $this->runUntil(1200 + 588);
        $this->assertSame('pending', $this->eventFor($switch)->status);
        $this->runUntil(1200 + 612);
        $this->assertSame('firing', $this->eventFor($switch)->status);
    }

    public function test_a_policy_that_notifies_at_once_still_waits(): void
    {
        $this->policy(['duration_minutes' => 0]);
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);

        $this->down($router, $switch);
        $this->runUntil(120);
        $this->up($router);
        $this->runUntil(120 + 240);
        $this->assertSame('pending', $this->eventFor($switch)->status);
        $this->assertCount(2, $this->sent());
        $this->runUntil(120 + 312);
        $this->assertCount(3, $this->sent());
    }

    public function test_a_wait_of_0_leaves_only_the_hold(): void
    {
        $this->policy(['recovery_wait_minutes' => 0]);
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);

        $this->down($router, $switch);
        $this->runUntil(600);
        $this->up($router);
        $this->runUntil(600 + 84);

        $this->assertSame('firing', $this->eventFor($switch)->status);
        $this->assertStringContainsString('is down.', $this->eventFor($switch)->message);
    }

    public function test_a_device_that_was_never_cut_off_keeps_the_ordinary_hold(): void
    {
        $this->policy();
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);

        // The router's outage is over before the switch goes down.
        $this->down($router);
        $this->runUntil(300);
        $this->up($router);
        $this->runUntil(312);
        $this->down($switch);
        $this->runUntil(312 + 84);

        $this->assertSame('firing', $this->eventFor($switch)->status);
        $this->assertStringContainsString('is down.', $this->eventFor($switch)->message);
    }

    public function test_an_alert_already_open_isnt_changed_by_its_upstream_coming_and_going(): void
    {
        $this->policy();
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);

        $this->down($switch);
        $this->runUntil(120);
        $this->assertCount(1, $this->sent());
        $this->down($router);
        $this->runUntil(600);
        $this->up($router);
        $this->runUntil(1500);

        $this->assertSame('firing', $this->eventFor($switch)->status);
        $this->assertStringContainsString('is down.', $this->eventFor($switch)->message);
        $this->assertCount(3, $this->sent()); // the switch's own, and the router's two
    }

    public function test_there_is_no_wait_when_dependents_arent_suppressed(): void
    {
        $this->policy(['suppress_dependent' => false]);
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);

        $this->down($router, $switch);
        $this->runUntil(84);
        $this->assertCount(2, $this->sent());
    }

    public function test_a_maintenance_window_still_holds_the_alert(): void
    {
        $this->policy();
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);
        MaintenanceWindow::factory()->create([
            'starts_at' => $this->start, 'ends_at' => $this->start->copy()->addMinutes(20), 'scope' => ['type' => 'devices', 'device_ids' => [$switch->id]],
        ]);

        $this->down($router, $switch);
        $this->runUntil(300);
        $this->up($router);
        $this->runUntil(1140);
        $this->assertNull($this->eventFor($switch));
        $this->runUntil(1500);
        $this->assertSame('firing', $this->eventFor($switch)->status);
    }

    public function test_an_old_outage_seen_by_a_new_policy_is_an_ordinary_alert(): void
    {
        $router = $this->device('MDF-RTR-01');
        $switch = $this->device('SW-01', $router);
        $this->down($router, $switch);
        Carbon::setTestNow($this->start->copy()->addMinutes(10));
        $this->up($router);
        Carbon::setTestNow($this->start->copy()->addDay());

        $this->policy();
        $this->runUntil(86400 + 84);

        $this->assertStringContainsString('is down.', $this->eventFor($switch)->message);
        $this->assertSame('firing', $this->eventFor($switch)->status);
    }

    public function test_history_ignores_a_stale_outage_and_survives_a_loop(): void
    {
        $a = $this->device('A');
        $b = $this->device('B');
        $t = $this->start->getTimestamp();
        $this->down($a, $b);
        $upstreams = fn (int $id): array => [$id === $a->id ? $b->id : $a->id]; // each behind the other

        // B's outage was never closed, but B isn't down: it cut nothing off.
        $this->assertNull((new CutOffHistory($upstreams, [$a->id => true], [$a->id], $t + 600))->of($a->id));

        Outage::where('device_id', $b->id)->update(['ended_at' => $this->start->copy()->addSeconds(400)]);
        $this->assertSame(
            ['since' => $t, 'reachable' => 200, 'back_at' => $t + 400, 'back' => $b->id],
            (new CutOffHistory($upstreams, [$a->id => true], [$a->id], $t + 600))->of($a->id),
        );
    }
}
