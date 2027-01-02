<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\MaintenanceWindow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pausing a device (monitored = false) freezes its status. Alerts don't read a frozen status: a
 * paused device never alerts, never holds back what's behind it, and its open alerts are closed
 * with one message for the lot.
 */
class PausedDeviceAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const SLACK = 'https://slack.example.test/s';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['message' => 'Accepted.'], 202)]);
    }

    /** @param array<string, mixed> $params */
    private function policy(array $params = [], AlertCondition $condition = AlertCondition::DeviceDown): AlertPolicy
    {
        $policy = AlertPolicy::factory()->create(['condition' => $condition, 'params' => $params]);
        $policy->transports()->attach(AlertTransport::factory()->create(['config' => ['webhook_url' => self::SLACK]]));

        return $policy;
    }

    /** @param array<string, mixed> $attrs */
    private function down(string $name, array $attrs = []): Device
    {
        return Device::factory()->create(['name' => $name, 'mgmt_ip' => null, 'status' => DeviceStatus::Down, 'monitored' => true, ...$attrs]);
    }

    private function evaluate(): void
    {
        app(EvaluateAlerts::class)();
    }

    /** @return list<array<string, mixed>> the bodies sent to $url */
    private function sent(string $url = self::SLACK): array
    {
        return collect(Http::recorded())->map(fn ($r) => $r[0])->filter(fn ($r) => str_starts_with($r->url(), $url))
            ->map(fn ($r) => $r->data())->values()->all();
    }

    public function test_a_device_paused_while_down_does_not_alert(): void
    {
        $this->policy();
        $this->down('Paused', ['monitored' => false]);
        $live = $this->down('Live');

        $this->evaluate();

        $this->assertSame(["device:{$live->id}"], AlertEvent::pluck('dedupe_key')->all());
        $this->assertCount(1, $this->sent());
    }

    public function test_a_paused_device_does_not_hold_back_the_devices_behind_it(): void
    {
        $this->policy();
        $paused = $this->down('Paused', ['monitored' => false]);
        $child = $this->down('Child', ['parent_device_id' => $paused->id]);

        $this->evaluate();

        $this->assertSame(["device:{$child->id}"], AlertEvent::pluck('dedupe_key')->all());
    }

    public function test_a_down_device_above_a_paused_one_still_holds_back_what_is_below(): void
    {
        $this->policy();
        $top = $this->down('Top');
        $paused = $this->down('Paused', ['monitored' => false, 'parent_device_id' => $top->id]);
        $this->down('Child', ['parent_device_id' => $paused->id]);

        $this->evaluate();

        $this->assertSame(["device:{$top->id}"], AlertEvent::pluck('dedupe_key')->all());
    }

    public function test_pausing_a_site_closes_its_alerts_with_one_message(): void
    {
        $this->policy();
        $devices = collect(['AP 10', 'AP 2', 'Router'])->map(fn (string $n) => $this->down($n));
        $other = $this->down('Elsewhere');
        $this->evaluate();
        $this->assertCount(4, $this->sent());

        $this->actingAs(User::factory()->admin()->create());
        $this->patchJson('/api/devices/bulk', ['device_ids' => $devices->pluck('id')->all(), 'changes' => ['monitored' => false]])->assertOk();
        $this->evaluate();
        $this->evaluate(); // said once

        $this->assertCount(5, $this->sent());
        $this->assertSame('⏸ 3 devices are paused: AP 2, AP 10, Router. Their 3 open alerts are closed.', $this->sent()[4]['text']);
        $this->assertSame(["device:{$other->id}"], AlertEvent::where('status', 'firing')->pluck('dedupe_key')->all());
        $this->assertSame(3, AlertEvent::where('status', 'resolved')->whereNotNull('resolved_at')->count());
    }

    public function test_one_paused_device_is_named_with_its_alert_and_does_not_wait_out_the_recovery_window(): void
    {
        $this->policy(['duration_minutes' => 5]);
        $device = $this->down('Router', ['mgmt_ip' => '10.0.0.1']);
        $this->evaluate();
        $this->travel(6)->minutes();
        $this->evaluate();
        $this->assertCount(1, $this->sent());

        $device->update(['monitored' => false]);
        $this->evaluate();

        $this->assertSame('resolved', AlertEvent::sole()->status);
        $this->assertSame('⏸ Router (10.0.0.1) is paused. Its open alert is closed: Device Router (10.0.0.1) is down.', $this->sent()[1]['text']);
    }

    public function test_the_email_subject_says_what_was_paused(): void
    {
        $policy = AlertPolicy::factory()->create(['condition' => AlertCondition::DeviceDown, 'params' => []]);
        $policy->transports()->attach(AlertTransport::factory()->email()->create());
        $subjects = fn (): array => app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage()->getSubject())->all();

        $this->down('Router', ['mgmt_ip' => '10.0.0.1']);
        $this->evaluate();
        Device::query()->update(['monitored' => false]);
        $this->evaluate();
        $this->assertSame(['My Mate alert', '⏸ Router (10.0.0.1) is paused, 1 alert closed'], $subjects());

        $this->down('AP 1');
        $this->down('AP 2');
        $this->evaluate();
        Device::query()->update(['monitored' => false]);
        $this->evaluate();
        $this->assertSame('⏸ 2 devices are paused, 2 alerts closed', $subjects()[4]);
    }

    public function test_an_alert_that_never_fired_is_dropped_quietly(): void
    {
        $this->policy(['duration_minutes' => 5]);
        $device = $this->down('Router');
        $this->evaluate();
        $this->assertSame('pending', AlertEvent::sole()->status);

        $device->update(['monitored' => false]);
        $this->evaluate();

        $this->assertSame(0, AlertEvent::count());
        $this->assertSame([], $this->sent());
    }

    public function test_a_policy_without_recovery_messages_closes_them_quietly(): void
    {
        $this->policy(['notify_recovery' => false]);
        $device = $this->down('Router');
        $this->evaluate();
        $device->update(['monitored' => false]);
        $this->evaluate();

        $this->assertSame('resolved', AlertEvent::sole()->status);
        $this->assertCount(1, $this->sent());
    }

    public function test_webhooks_and_nocgenie_get_a_recovery_for_each_alert(): void
    {
        $policy = $this->policy();
        $hook = AlertTransport::factory()->create(['type' => 'webhook', 'config' => ['webhook_url' => 'https://hook.example.test/w']]);
        $pager = AlertTransport::factory()->create(['type' => 'nocgenie', 'config' => ['nocgenie_token' => 'T']]);
        $policy->transports()->attach([$hook->id, $pager->id]);
        $devices = [$this->down('A'), $this->down('B')];
        $this->evaluate();
        foreach ($devices as $d) {
            $d->update(['monitored' => false]);
        }
        $this->evaluate();

        $keys = array_map(fn (Device $d) => "device:{$d->id}", $devices);
        foreach (['https://hook.example.test/w', 'https://app.nocgenie.com'] as $url) {
            $closed = array_values(array_filter($this->sent($url), fn (array $b) => $b['event'] === 'alert.resolved'));
            $this->assertEqualsCanonicalizing($keys, array_map(fn (array $b) => $b['alert']['dedupe_key'], $closed), $url);
            $this->assertStringStartsWith('⏸ Closed, the device is paused: ', $closed[0]['text']);
        }
        $this->assertCount(3, $this->sent()); // chat: two alerts, one message for both closing
    }

    public function test_an_alert_under_maintenance_is_closed_when_the_window_ends(): void
    {
        $this->policy();
        $device = $this->down('Router');
        $this->evaluate();
        $window = MaintenanceWindow::factory()->create([
            'scope' => ['type' => 'devices', 'device_ids' => [$device->id]],
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
        ]);
        $device->update(['monitored' => false]);

        $this->evaluate();
        $this->assertSame('firing', AlertEvent::sole()->status);

        $window->delete();
        $this->evaluate();
        $this->assertSame('resolved', AlertEvent::sole()->status);
        $this->assertCount(2, $this->sent());
    }

    public function test_a_resumed_device_does_not_alert_on_its_status_from_before_the_pause(): void
    {
        $this->policy();
        $device = $this->down('Router', ['monitored' => false, 'fail_streak' => 3]);

        $device->update(['monitored' => true]);
        $this->evaluate();

        $this->assertSame(DeviceStatus::Unknown, $device->fresh()->status);
        $this->assertSame(0, $device->fresh()->fail_streak);
        $this->assertSame(0, AlertEvent::count());

        // the next pings say it's still down
        $device->update(['status' => DeviceStatus::Down]);
        $this->evaluate();
        $this->assertSame('firing', AlertEvent::sole()->status);
    }

    public function test_demo_devices_still_alert(): void
    {
        config(['mymate.demo.enabled' => true]);
        $this->policy();
        $this->down('Demo', ['monitored' => false]);

        $this->evaluate();

        $this->assertSame(1, AlertEvent::count());
    }
}
