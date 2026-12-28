<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Events\AlertStateChanged;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Shadow mode (a policy on trial records alerts but never delivers, announces or lists them) and
 * the detail columns the connection health alerts will fill: evidence, cause, root event.
 */
class AlertShadowAndDetailTest extends TestCase
{
    use RefreshDatabase;

    private function policy(array $params): AlertPolicy
    {
        $transport = AlertTransport::factory()->create(); // slack webhook
        $policy = AlertPolicy::factory()->create(['condition' => AlertCondition::DeviceDown, 'params' => $params]);
        $policy->transports()->attach($transport);

        return $policy;
    }

    public function test_a_policy_on_trial_records_its_alerts_but_sends_and_announces_nothing(): void
    {
        Http::fake();
        Event::fake([AlertStateChanged::class]);
        $policy = $this->policy(['shadow' => true]);
        $device = Device::factory()->create(['status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();
        app(EvaluateAlerts::class)(); // a second pass must find the open event, not add another

        $events = AlertEvent::shadowOnly()->get();
        $this->assertCount(1, $events);
        $this->assertSame('firing', $events[0]->status);
        $this->assertSame("device:{$device->id}", $events[0]->dedupe_key);
        $this->assertSame($policy->id, $events[0]->alert_policy_id);
        $this->assertFalse($events[0]->delivered);

        $device->update(['status' => DeviceStatus::Up]);
        app(EvaluateAlerts::class)();

        $this->assertSame('resolved', AlertEvent::shadowOnly()->sole()->status);
        Http::assertNothingSent();
        Event::assertNotDispatched(AlertStateChanged::class);
    }

    public function test_a_sustained_policy_on_trial_stays_silent_when_it_promotes(): void
    {
        Http::fake();
        $this->policy(['shadow' => true, 'duration_minutes' => 5]);
        Device::factory()->create(['status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();
        $this->assertSame('pending', AlertEvent::shadowOnly()->sole()->status);

        $this->travel(6)->minutes();
        app(EvaluateAlerts::class)();

        $this->assertSame('firing', AlertEvent::shadowOnly()->sole()->status);
        Http::assertNothingSent();
    }

    public function test_shadow_alerts_stay_out_of_every_ordinary_query_and_the_alert_list(): void
    {
        Http::fake();
        $this->policy(['shadow' => true]);
        $live = $this->policy([]);
        Device::factory()->create(['status' => DeviceStatus::Down]);

        app(EvaluateAlerts::class)();

        // the live policy fired and was delivered as usual
        $this->assertSame(1, AlertEvent::count());
        $this->assertSame($live->id, AlertEvent::sole()->alert_policy_id);
        $this->assertFalse(AlertEvent::sole()->shadow);
        $this->assertSame(1, $live->events()->count());
        $this->assertSame(2, AlertEvent::withShadow()->count());
        Http::assertSentCount(1);

        $this->actingAsUser();
        $this->getJson('/api/alert-events')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.policy_id', $live->id)
            ->assertJsonPath('data.0.shadow', false);
        $this->getJson('/api/alert-events?status=firing')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/alert-events?shadow=only')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.shadow', true);
    }

    public function test_a_policy_can_be_put_on_trial_through_the_api(): void
    {
        $this->actingAsUser();
        $id = $this->postJson('/api/alert-policies', [
            'name' => 'Down, on trial', 'condition' => 'device_down', 'params' => ['shadow' => true],
        ])->assertCreated()->json('data.id');

        $this->assertTrue(AlertPolicy::findOrFail($id)->params['shadow']);

        $this->putJson("/api/alert-policies/{$id}", ['params' => ['shadow' => 'sometimes']])
            ->assertUnprocessable()->assertJsonValidationErrors('params.shadow');
        $this->putJson("/api/alert-policies/{$id}", ['params' => ['shadow' => false]])->assertOk();
        $this->assertFalse(AlertPolicy::findOrFail($id)->params['shadow']);
    }

    public function test_events_carry_evidence_cause_and_their_root_alert(): void
    {
        $policy = $this->policy([]);
        $root = AlertEvent::create([
            'alert_policy_id' => $policy->id, 'dedupe_key' => 'device:1:wan', 'status' => 'firing',
            'message' => 'ISP2 latency up', 'fired_at' => now(), 'cause' => 'provider',
            'evidence' => ['floor_ms' => 24.1, 'usual_floor_ms' => 17.4, 'windows' => [17.5, 23.9, 24.2]],
        ]);
        $child = AlertEvent::create([
            'alert_policy_id' => $policy->id, 'dedupe_key' => 'device:2', 'status' => 'firing',
            'message' => 'switch latency up', 'fired_at' => now(), 'root_event_id' => $root->id,
        ]);

        $agent = AlertEvent::create([
            'alert_policy_id' => $policy->id, 'dedupe_key' => 'agent:5', 'status' => 'firing',
            'message' => 'agent down', 'fired_at' => now(),
        ]);

        $root->refresh();
        $this->assertSame('provider', $root->cause);
        // jsonb keeps its own key order, so compare without it
        $this->assertEquals(['floor_ms' => 24.1, 'usual_floor_ms' => 17.4, 'windows' => [17.5, 23.9, 24.2]], $root->evidence);
        $this->assertTrue($child->root->is($root));
        $this->assertSame([$child->id], $root->grouped()->pluck('id')->all());

        $this->actingAsUser();
        $this->getJson('/api/alert-events')->assertOk()
            ->assertJsonFragment(['id' => $root->id, 'cause' => 'provider', 'root_event_id' => null])
            ->assertJsonFragment(['id' => $child->id, 'root_event_id' => $root->id, 'cause' => null, 'evidence' => null])
            // the device it's about, read from the key, for the alert's graphs
            ->assertJsonFragment(['id' => $root->id, 'device_id' => 1])
            ->assertJsonFragment(['id' => $child->id, 'device_id' => 2])
            ->assertJsonFragment(['id' => $agent->id, 'device_id' => null]);

        // deleting the root leaves the grouped alert standing on its own
        $root->delete();
        $this->assertNull($child->refresh()->root_event_id);
    }
}
