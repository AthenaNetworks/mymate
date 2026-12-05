<?php

namespace Tests\Feature;

use App\Actions\Alerts\NocgenieUnavailable;
use App\Actions\Alerts\SendAlert;
use App\Jobs\DeliverNocgenieAlertJob;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DeliverNocgenieAlertJobTest extends TestCase
{
    use RefreshDatabase;

    private AlertTransport $transport;

    private AlertEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transport = AlertTransport::factory()->create(['type' => 'nocgenie', 'config' => ['nocgenie_token' => 'T']]);
        $policy = AlertPolicy::factory()->create();
        $policy->transports()->attach($this->transport->id);
        $this->event = AlertEvent::create([
            'alert_policy_id' => $policy->id, 'dedupe_key' => 'device:1', 'status' => 'firing',
            'message' => 'Device X is down.', 'delivered' => false, 'fired_at' => now(),
        ]);
    }

    private function job(string $kind, ?AlertEvent $event = null): DeliverNocgenieAlertJob
    {
        $id = ($event ?? $this->event)->id;

        return (new DeliverNocgenieAlertJob($this->transport->id, $id, 'msg', ['event' => $kind]))->withFakeQueueInteractions();
    }

    /** The same condition breaching again after $this->event cleared: a new local event, same key. */
    private function nextOutage(string $status = 'firing'): AlertEvent
    {
        $this->event->update(['status' => 'resolved', 'resolved_at' => now()]);

        return AlertEvent::create([
            'alert_policy_id' => $this->event->alert_policy_id, 'dedupe_key' => 'device:1', 'status' => $status,
            'message' => 'Device X is down.', 'delivered' => false, 'fired_at' => $status === 'pending' ? null : now(),
        ]);
    }

    public function test_sending_an_alert_queues_nocgenie_instead_of_posting_inline(): void
    {
        Queue::fake();
        Http::fake();
        $policy = $this->event->policy;

        app(SendAlert::class)->send($policy, $this->event);

        Queue::assertPushedOn('poll', DeliverNocgenieAlertJob::class, fn ($job) => $job->context['event'] === 'alert.firing');
        Http::assertNothingSent();
        $this->assertFalse($this->event->fresh()->delivered); // the job marks it when it lands
    }

    public function test_a_landed_firing_marks_the_event_delivered(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Accepted.'], 202)]);

        $this->job('alert.firing')->handle(app(SendAlert::class));

        $this->assertTrue($this->event->fresh()->delivered);
    }

    public function test_a_server_error_is_thrown_so_the_backoff_retries_it(): void
    {
        Http::fake(['*' => Http::response([], 503)]);

        $this->expectException(NocgenieUnavailable::class);
        $this->job('alert.firing')->handle(app(SendAlert::class));
    }

    public function test_the_backoff_runs_for_about_twenty_minutes(): void
    {
        $job = $this->job('alert.firing');

        $this->assertSame([10, 30, 120, 300, 900], $job->backoff());
        $this->assertEqualsWithDelta(now()->addMinutes(25)->getTimestamp(), $job->retryUntil()->getTimestamp(), 2);
    }

    public function test_a_rate_limit_waits_as_long_as_retry_after_says(): void
    {
        Http::fake(['*' => Http::response([], 429, ['Retry-After' => '60'])]);
        $job = $this->job('alert.firing');

        $job->handle(app(SendAlert::class));

        $job->assertReleased(60);
    }

    public function test_a_rejected_token_stops_without_retrying(): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        $job = $this->job('alert.firing');

        $job->handle(app(SendAlert::class)); // no exception, so no retry

        $job->assertNotReleased();
        $this->assertFalse($this->event->fresh()->delivered);
    }

    public function test_a_recovery_waits_for_its_firing_to_land_first(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::response([], 202)]);
        DeliverNocgenieAlertJob::deliverLater($this->transport, $this->event, 'msg', ['event' => 'alert.firing']);

        $recovery = $this->job('alert.resolved');
        $recovery->handle(app(SendAlert::class));
        $recovery->assertReleased(DeliverNocgenieAlertJob::ORDER_WAIT_S);
        Http::assertNothingSent();

        $this->job('alert.firing')->handle(app(SendAlert::class)); // the firing lands
        $again = $this->job('alert.resolved');
        $again->handle(app(SendAlert::class));
        $again->assertNotReleased();
        Http::assertSentCount(2);
    }

    public function test_a_firing_that_gives_up_lets_its_recovery_go(): void
    {
        Queue::fake();
        DeliverNocgenieAlertJob::deliverLater($this->transport, $this->event, 'msg', ['event' => 'alert.firing']);
        $this->job('alert.firing')->failed(new NocgenieUnavailable('NOCgenie returned HTTP 503.'));

        $this->assertFalse(Cache::has("alert:nocgenie:firing:{$this->transport->id}:{$this->event->id}"));
    }

    public function test_a_retried_recovery_does_not_close_a_newer_outage(): void
    {
        Http::fake(['*' => Http::sequence()->push([], 503)->push([], 202)->whenEmpty(Http::response([], 202))]);
        $this->event->update(['status' => 'resolved', 'resolved_at' => now()]);

        try {
            $this->job('alert.resolved')->handle(app(SendAlert::class)); // NOCgenie is down: back off
            $this->fail('expected a retry');
        } catch (NocgenieUnavailable) {
        }

        $next = $this->nextOutage();
        $this->job('alert.firing', $next)->handle(app(SendAlert::class)); // the new outage lands first
        $this->assertTrue($next->fresh()->delivered);

        $retry = $this->job('alert.resolved');
        $retry->handle(app(SendAlert::class)); // the old recovery comes back round

        $retry->assertNotReleased();
        $retry->assertNotFailed();
        Http::assertSentCount(2); // the failed recovery and the new firing; the stale recovery is dropped
    }

    public function test_a_retried_firing_does_not_reopen_an_alert_after_a_newer_recovery(): void
    {
        Queue::fake();
        Http::fake(['*' => Http::sequence()->push([], 503)->whenEmpty(Http::response([], 202))]);
        DeliverNocgenieAlertJob::deliverLater($this->transport, $this->event, 'msg', ['event' => 'alert.firing']);

        try {
            $this->job('alert.firing')->handle(app(SendAlert::class));
            $this->fail('expected a retry');
        } catch (NocgenieUnavailable) {
        }

        // It clears, breaches again, and that newer outage fires and recovers while the old firing waits.
        $next = $this->nextOutage();
        $this->job('alert.firing', $next)->handle(app(SendAlert::class));
        $next->update(['status' => 'resolved', 'resolved_at' => now()]);
        $this->job('alert.resolved', $next)->handle(app(SendAlert::class));
        Http::assertSentCount(3);

        $retry = $this->job('alert.firing');
        $retry->handle(app(SendAlert::class));

        $retry->assertNotReleased();
        Http::assertSentCount(3); // dropped: it would have reopened an alert nothing will close
        $this->assertFalse(Cache::has("alert:nocgenie:firing:{$this->transport->id}:{$this->event->id}"));

        $recovery = $this->job('alert.resolved'); // its own recovery isn't left waiting on it either
        $recovery->handle(app(SendAlert::class));
        $recovery->assertNotReleased();
        Http::assertSentCount(3);
    }

    public function test_a_newer_breach_that_has_not_fired_yet_does_not_hold_back_a_recovery(): void
    {
        Http::fake(['*' => Http::response([], 202)]);
        $this->nextOutage('pending'); // never sent, so NOCgenie still holds the old alert

        $this->job('alert.resolved')->handle(app(SendAlert::class));

        Http::assertSentCount(1);
    }
}
