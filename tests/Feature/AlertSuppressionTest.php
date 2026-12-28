<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\TransportType;
use App\Events\AlertStateChanged;
use App\Events\DeviceStatusChanged;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertSuppression;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\MaintenanceWindow;
use App\Models\Map;
use App\Models\MapShare;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Alert suppressed devices: alerts recorded but not sent, and what is still sent anyway. */
class AlertSuppressionTest extends TestCase
{
    use RefreshDatabase;

    private AlertPolicy $policy;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
        $this->travelTo(now()->startOfSecond());
        $this->policy = AlertPolicy::factory()->create(['condition' => AlertCondition::DeviceDown, 'params' => []]);
        $this->policy->transports()->attach(AlertTransport::factory()->create());
    }

    private function device(string $name = 'EDGE', array $with = []): Device
    {
        return Device::factory()->create($with + ['name' => $name, 'status' => DeviceStatus::Up, 'monitored' => true]);
    }

    private function goes(Device $device, DeviceStatus $status): void
    {
        $device->forceFill(['status' => $status, 'last_change' => now()])->save();
    }

    private function evaluate(): void
    {
        app(EvaluateAlerts::class)();
    }

    /** @return list<string> what was sent, oldest first */
    private function sent(): array
    {
        return Http::recorded()->map(fn (array $r) => (string) $r[0]['text'])->values()->all();
    }

    public function test_a_held_alert_is_recorded_but_nothing_is_sent_or_announced(): void
    {
        Event::fake([AlertStateChanged::class]);
        $device = $this->device();
        $entry = AlertSuppression::factory()->create(['device_id' => $device->id]);

        for ($i = 0; $i < 3; $i++) {
            $this->goes($device, DeviceStatus::Down);
            $this->evaluate();
            $this->travel(2)->minutes();
            $this->goes($device, DeviceStatus::Up);
            $this->evaluate();
            $this->travel(2)->minutes();
        }

        $this->assertSame([], $this->sent());
        Event::assertNotDispatched(AlertStateChanged::class);
        $this->assertSame(3, $entry->events()->where('status', 'resolved')->count());
        $this->assertFalse((bool) AlertEvent::firstOrFail()->delivered);
    }

    public function test_a_policy_that_waits_before_alerting_is_held_too(): void
    {
        $this->policy->update(['params' => ['duration_minutes' => 5]]);
        $device = $this->device();
        $entry = AlertSuppression::factory()->create(['device_id' => $device->id]);

        $this->goes($device, DeviceStatus::Down);
        $this->evaluate();
        $this->travel(6)->minutes();
        $this->evaluate();
        $this->assertSame('firing', $entry->events()->sole()->status);

        $this->goes($device, DeviceStatus::Up);
        $this->evaluate();
        $this->travel(6)->minutes();
        $this->evaluate();
        $this->assertSame('resolved', $entry->events()->sole()->status);
        $this->assertSame([], $this->sent());
    }

    public function test_only_the_listed_types_are_held_and_an_entry_can_have_its_own_list(): void
    {
        $device = $this->device();
        $other = $this->device('OTHER');
        AlertSuppression::factory()->create(['device_id' => $device->id, 'conditions' => ['probe_down']]);
        AlertSuppression::factory()->create(['device_id' => $other->id]);
        $this->goes($device, DeviceStatus::Down);
        $this->goes($other, DeviceStatus::Down);

        $this->evaluate();

        $this->assertCount(1, $this->sent());
        $this->assertStringContainsString('EDGE', $this->sent()[0]);
    }

    public function test_a_device_that_was_down_before_still_gets_its_recovery(): void
    {
        $device = $this->device();
        $this->goes($device, DeviceStatus::Down);
        $this->evaluate();
        $this->travel(1)->minutes();
        AlertSuppression::factory()->create(['device_id' => $device->id]);

        // Already down when it was added: known about, so no outage message for this one.
        $this->travel(20)->minutes();
        $this->evaluate();
        $this->assertCount(1, $this->sent());

        $this->goes($device, DeviceStatus::Up);
        $this->evaluate();
        $this->assertCount(2, $this->sent());
        $this->assertStringContainsString('Resolved', $this->sent()[1]);
    }

    public function test_devices_that_stay_down_are_reported_once_together_and_then_recover_normally(): void
    {
        Event::fake([AlertStateChanged::class]);
        $a = $this->device('ALPHA', ['mgmt_ip' => '10.0.0.1']);
        $b = $this->device('BRAVO', ['mgmt_ip' => '10.0.0.2']);
        foreach ([$a, $b] as $d) {
            AlertSuppression::factory()->create(['device_id' => $d->id]);
        }
        $this->travel(1)->minutes();
        $this->goes($a, DeviceStatus::Down);
        $this->goes($b, DeviceStatus::Down);
        $this->evaluate();
        $this->travel(14)->minutes();
        $this->evaluate();
        $this->assertSame([], $this->sent());

        $this->travel(1)->minutes();
        $this->evaluate();
        $this->evaluate();
        $this->assertSame(['🔴 2 alert suppressed devices have been down for 15 minutes: ALPHA (10.0.0.1), BRAVO (10.0.0.2).'], $this->sent());
        Event::assertDispatchedTimes(AlertStateChanged::class, 2);

        $this->goes($a, DeviceStatus::Up);
        $this->evaluate();
        $this->assertCount(2, $this->sent());

        // The next short drop is held again.
        $this->goes($a, DeviceStatus::Down);
        $this->evaluate();
        $this->assertCount(2, $this->sent());
    }

    public function test_emails_about_suppressed_devices_say_what_happened_in_the_subject(): void
    {
        $this->policy->transports()->detach();
        $this->policy->transports()->attach(AlertTransport::factory()->create(['type' => TransportType::Email, 'config' => ['email' => 'ops@example.test']]));
        $a = $this->device('ALPHA', ['mgmt_ip' => '10.0.0.1']);
        $b = $this->device('BRAVO', ['mgmt_ip' => '10.0.0.2']);

        // One device, then the end of its suppression.
        AlertSuppression::factory()->create(['device_id' => $a->id, 'expires_at' => now()->addMinutes(60)]);
        $this->travel(1)->minutes();
        $this->goes($a, DeviceStatus::Down);
        $this->evaluate();
        $this->travel(15)->minutes();
        $this->evaluate();
        $this->assertSame(['🔴 ALPHA (10.0.0.1) has been down for 15 minutes'], $this->subjects());

        AlertSuppression::factory()->create(['device_id' => $b->id, 'expires_at' => now()->addMinutes(10)]);
        $this->goes($b, DeviceStatus::Down);
        $this->evaluate();
        $this->travel(11)->minutes();
        $this->evaluate();
        $this->assertSame('🔔 Alert suppression ended for BRAVO (10.0.0.2), it still has a problem', $this->subjects()[1]);
    }

    /** @return list<string> the subjects of the emails sent, oldest first */
    private function subjects(): array
    {
        return collect(Mail::mailer()->getSymfonyTransport()->messages())
            ->map(fn ($m) => (string) $m->getOriginalMessage()->getSubject())->values()->all();
    }

    public function test_short_drops_that_share_one_alert_dont_add_up_to_an_outage(): void
    {
        $this->policy->update(['params' => ['duration_minutes' => 5]]);
        $device = $this->device();
        AlertSuppression::factory()->create(['device_id' => $device->id]);
        $this->travel(1)->minutes();
        $this->goes($device, DeviceStatus::Down);
        $this->evaluate();
        $this->travel(6)->minutes();
        $this->evaluate();

        for ($i = 0; $i < 5; $i++) { // never up long enough for the alert to resolve
            $this->goes($device, DeviceStatus::Up);
            $this->evaluate();
            $this->travel(2)->minutes();
            $this->goes($device, DeviceStatus::Down);
            $this->evaluate();
            $this->travel(4)->minutes();
            $this->evaluate();
        }

        $this->assertSame(1, AlertEvent::count());
        $this->assertSame([], $this->sent());
    }

    public function test_the_outage_message_can_be_switched_off(): void
    {
        $device = $this->device();
        AlertSuppression::factory()->create(['device_id' => $device->id, 'outage_alert' => false]);
        $this->travel(1)->minutes();
        $this->goes($device, DeviceStatus::Down);
        $this->evaluate();
        $this->travel(60)->minutes();
        $this->evaluate();

        $this->assertSame([], $this->sent());
    }

    public function test_when_it_ends_only_what_is_still_wrong_is_sent_in_one_message(): void
    {
        $devices = collect(['ALPHA', 'BRAVO', 'CHARLIE'])->map(fn ($n) => $this->device($n, ['mgmt_ip' => null]));
        foreach ($devices as $d) {
            AlertSuppression::factory()->create(['device_id' => $d->id, 'expires_at' => now()->addMinutes(10)]);
            $this->goes($d, DeviceStatus::Down);
        }
        $this->evaluate();
        $this->goes($devices[0], DeviceStatus::Up);
        $this->goes($devices[1], DeviceStatus::Up);
        $this->evaluate();
        $this->travel(11)->minutes();
        $this->evaluate();
        $this->evaluate();

        $this->assertSame(['🔔 Alert suppression ended for 3 devices. 1 still has a problem: Device CHARLIE is down.'], $this->sent());
        $this->assertSame(3, AlertSuppression::where('end_reason', 'expired')->count());

        $this->goes($devices[2], DeviceStatus::Up);
        $this->evaluate();
        $this->assertStringContainsString('Resolved', $this->sent()[1]);
    }

    public function test_a_webhook_gets_each_released_alert_on_its_own(): void
    {
        $this->policy->transports()->sync([AlertTransport::factory()->create(['type' => 'webhook', 'config' => ['webhook_url' => 'https://hook.example.test/w']])->id]);
        foreach (['ALPHA', 'BRAVO'] as $n) {
            $d = $this->device($n);
            AlertSuppression::factory()->create(['device_id' => $d->id, 'expires_at' => now()->addMinute()]);
            $this->goes($d, DeviceStatus::Down);
        }
        $this->evaluate();
        $this->travel(2)->minutes();
        $this->evaluate();

        $keys = Http::recorded()->map(fn (array $r) => $r[0]['alert']['dedupe_key'])->sort()->values()->all();
        $this->assertSame(AlertEvent::orderBy('dedupe_key')->pluck('dedupe_key')->sort()->values()->all(), $keys);
        $this->assertCount(2, $keys);
    }

    public function test_ending_during_maintenance_waits_for_the_window_to_close(): void
    {
        $device = $this->device();
        AlertSuppression::factory()->create(['device_id' => $device->id, 'expires_at' => now()->addMinutes(10)]);
        $this->goes($device, DeviceStatus::Down);
        $this->evaluate();
        MaintenanceWindow::factory()->create(['ends_at' => now()->addMinutes(30)]);
        $this->travel(15)->minutes();
        $this->evaluate();
        $this->assertSame([], $this->sent());

        $this->travel(20)->minutes();
        $this->evaluate();
        $this->assertCount(1, $this->sent());
    }

    public function test_pausing_a_device_ends_its_entry_quietly(): void
    {
        $device = $this->device();
        $entry = AlertSuppression::factory()->create(['device_id' => $device->id]);
        $this->goes($device, DeviceStatus::Down);
        $this->evaluate();
        $device->update(['monitored' => false]);
        $this->evaluate();
        $this->evaluate();

        $this->assertSame('paused', $entry->refresh()->end_reason);
        $this->assertSame([], $this->sent());
    }

    public function test_a_device_going_down_tells_the_browser_its_alerts_are_suppressed(): void
    {
        $device = $this->device();
        $this->assertFalse((new DeviceStatusChanged($device))->broadcastWith()['alerts_suppressed']);
        $entry = AlertSuppression::factory()->create(['device_id' => $device->id]);
        $this->assertTrue((new DeviceStatusChanged($device))->broadcastWith()['alerts_suppressed']);
        $entry->update(['conditions' => ['probe_down']]);
        $this->assertFalse((new DeviceStatusChanged($device))->broadcastWith()['alerts_suppressed']);
    }

    public function test_a_public_wallboard_shows_the_bell_and_stays_quiet_without_saying_why(): void
    {
        $map = Map::factory()->create();
        $share = MapShare::create(['map_id' => $map->id, 'token' => MapShare::newToken(), 'enabled' => true]);
        $devices = collect(['HELD', 'PORTS ONLY', 'OVER', 'NORMAL'])->mapWithKeys(fn (string $n) => [$n => $this->device($n)]);
        foreach ($devices as $d) {
            DeviceMapPosition::create(['device_id' => $d->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        }
        AlertSuppression::factory()->create(['device_id' => $devices['HELD']->id, 'reason' => 'Private reason']);
        AlertSuppression::factory()->create(['device_id' => $devices['PORTS ONLY']->id, 'conditions' => [AlertCondition::InterfaceDown->value]]);
        AlertSuppression::factory()->create(['device_id' => $devices['OVER']->id, 'starts_at' => now()->subHours(2), 'expires_at' => now()->subMinute()]);

        $res = $this->getJson("/api/public/wall/{$share->token}/devices")->assertOk();

        $this->assertEquals([
            'HELD' => [true, true],
            'PORTS ONLY' => [true, false], // it going down is still announced
            'OVER' => [false, false],
            'NORMAL' => [false, false],
        ], collect($res->json('data'))->mapWithKeys(fn (array $d) => [$d['name'] => [$d['alerts_suppressed'], $d['sounds_off']]])->all());
        $this->assertStringNotContainsString('Private reason', $res->getContent());
        $this->assertStringNotContainsString('expires_at', $res->getContent());
    }

    public function test_adding_several_devices_skips_the_unmonitored_and_updates_the_listed(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $a = $this->device('ALPHA');
        $b = $this->device('BRAVO');
        $paused = $this->device('PAUSED', ['monitored' => false]);
        $old = AlertSuppression::factory()->create(['device_id' => $a->id, 'starts_at' => now()->subHour()]);

        $this->actingAs($admin)->postJson('/api/alert-suppressions', [
            'device_ids' => [$a->id, $b->id, $paused->id], 'minutes' => 60, 'reason' => 'Storm',
        ])->assertCreated()->assertJsonPath('data.added', 2)->assertJsonPath('data.skipped.0.name', 'PAUSED');

        $this->assertSame(2, AlertSuppression::count());
        $old->refresh();
        $this->assertSame('Storm', $old->reason);
        $this->assertEquals(now()->subHour(), $old->starts_at);
        $this->assertEquals(now()->addHour(), $old->expires_at);

        // An entry whose time is up but hasn't been closed yet doesn't get in the way.
        $this->travel(2)->hours();
        $this->postJson('/api/alert-suppressions', ['device_ids' => [$a->id], 'minutes' => 60, 'reason' => 'Again'])->assertCreated();
        $this->assertSame(2, AlertSuppression::where('device_id', $a->id)->count());

        $this->postJson('/api/alert-suppressions', ['device_ids' => [$paused->id], 'minutes' => 60, 'reason' => 'x'])->assertUnprocessable();
    }

    public function test_a_reason_and_a_duration_of_at_most_30_days_are_required(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $id = $this->device()->id;
        $this->postJson('/api/alert-suppressions', ['device_ids' => [$id], 'minutes' => 60])->assertJsonValidationErrors('reason');
        $this->postJson('/api/alert-suppressions', ['device_ids' => [$id], 'reason' => 'x'])->assertJsonValidationErrors('minutes');
        $this->postJson('/api/alert-suppressions', ['device_ids' => [$id], 'reason' => 'x', 'minutes' => 43201])->assertJsonValidationErrors('minutes');
        $this->postJson('/api/alert-suppressions', ['device_ids' => [$id], 'reason' => 'x', 'minutes' => 60, 'conditions' => ['agent_down']])->assertJsonValidationErrors('conditions.0');
    }

    public function test_list_extend_stop_and_history(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'name' => 'Pat']);
        $this->actingAs($admin);
        $device = $this->device();
        $entry = AlertSuppression::factory()->create(['device_id' => $device->id, 'created_by' => $admin->id]);
        $this->goes($device, DeviceStatus::Down);
        $this->evaluate();

        $this->getJson('/api/alert-suppressions')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_name', 'EDGE')->assertJsonPath('data.0.created_by_name', 'Pat')->assertJsonPath('data.0.held_count', 1);
        $this->getJson('/api/alert-suppressions/summary')->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.devices.0.held_24h', 1);
        $this->getJson("/api/alert-suppressions/{$entry->id}/events")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/alert-events')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/alert-policies')->assertOk()->assertJsonPath('data.0.firing_count', 0);
        $this->getJson("/api/devices/{$device->id}")->assertOk()->assertJsonPath('data.alert_suppression.id', $entry->id);
        $this->getJson("/api/devices/{$device->id}/summary")->assertOk()->assertJsonPath('data.open_alerts.0.held', true);

        $this->patchJson('/api/alert-suppressions', ['ids' => [$entry->id], 'minutes' => 1440])->assertOk()->assertJsonPath('data.updated', 1);
        $this->assertEquals(now()->addDay(), $entry->refresh()->expires_at);
        $this->assertSame('Bad power at the tower', $entry->reason);

        $this->postJson('/api/alert-suppressions/stop', ['ids' => [$entry->id]])->assertOk()->assertJsonPath('data.stopped', 1);
        $this->getJson('/api/alert-suppressions')->assertJsonCount(0, 'data');
        $this->getJson('/api/alert-suppressions?state=ended')->assertJsonPath('data.0.end_reason', 'stopped')->assertJsonPath('data.0.ended_by_name', 'Pat');
        $this->getJson("/api/devices/{$device->id}")->assertJsonPath('data.alert_suppression', null);

        $this->evaluate();
        $this->getJson('/api/alert-events')->assertJsonCount(1, 'data');
    }

    public function test_defaults_are_shared_and_used_by_entries_without_their_own_list(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        $this->getJson('/api/alert-suppressions/settings')->assertOk()->assertJsonPath('data.outage_minutes', 15);
        $this->putJson('/api/alert-suppressions/settings', ['conditions' => ['probe_down'], 'outage_minutes' => 30])->assertOk();

        $device = $this->device();
        AlertSuppression::factory()->create(['device_id' => $device->id]);
        $this->goes($device, DeviceStatus::Down);
        $this->evaluate();
        $this->assertCount(1, $this->sent());
    }

    public function test_an_operator_can_look_but_not_change(): void
    {
        $entry = AlertSuppression::factory()->create(['device_id' => $this->device()->id]);
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->getJson('/api/alert-suppressions')->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/alert-suppressions', ['device_ids' => [$entry->device_id], 'minutes' => 60, 'reason' => 'x'])->assertForbidden();
        $this->patchJson('/api/alert-suppressions', ['ids' => [$entry->id], 'minutes' => 60])->assertForbidden();
        $this->postJson('/api/alert-suppressions/stop', ['ids' => [$entry->id]])->assertForbidden();
        $this->putJson('/api/alert-suppressions/settings', ['conditions' => ['probe_down'], 'outage_minutes' => 30])->assertForbidden();
    }

    public function test_a_policy_on_trial_holds_nothing(): void
    {
        $this->policy->update(['params' => ['shadow' => true]]);
        $device = $this->device();
        AlertSuppression::factory()->create(['device_id' => $device->id, 'expires_at' => now()->addMinute()]);
        $this->goes($device, DeviceStatus::Down);
        $this->evaluate();
        $this->travel(2)->minutes();
        $this->evaluate();

        $this->assertNull(AlertEvent::withShadow()->sole()->alert_suppression_id);
        $this->assertSame([], $this->sent());
    }
}
