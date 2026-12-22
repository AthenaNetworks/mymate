<?php

namespace Tests\Feature;

use App\Actions\Agent\DispatchAgentJobs;
use App\Actions\Alerts\EvaluateAlerts;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Jobs\PollProbesBatchJob;
use App\Models\Agent;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\Probe;
use App\Services\Polling\PollDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A paused device's service probes aren't run, so their last result is frozen: it doesn't alert, and
 * it's cleared when the device is resumed.
 */
class PausedDeviceProbesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response('ok')]);
    }

    /**
     * A probe that last answered an hour ago, so it's due.
     *
     * @param  array<string, mixed>  $device
     * @param  array<string, mixed>  $result
     */
    private function probe(array $device = [], array $result = []): Probe
    {
        $probe = Probe::factory()->create(['device_id' => Device::factory()->create(['monitored' => false, ...$device])->id]);
        $probe->forceFill(['status' => DeviceStatus::Down, 'message' => 'HTTP 500', 'fail_streak' => 2, 'checked_at' => now()->subHour(), ...$result])->save();

        return $probe;
    }

    private function policy(AlertCondition $condition = AlertCondition::ProbeDown, array $params = []): void
    {
        AlertPolicy::factory()->create(['condition' => $condition, 'params' => $params])
            ->transports()->attach(AlertTransport::factory()->create(['config' => ['webhook_url' => 'https://slack.example.test/s']]));
    }

    private function evaluate(): void
    {
        app(EvaluateAlerts::class)();
    }

    /** @return list<int> the devices whose probes were dispatched */
    private function dispatched(): array
    {
        Queue::fake();
        app(PollDispatcher::class)->dispatchProbes();

        return Queue::pushed(PollProbesBatchJob::class)->flatMap(fn ($job) => $job->deviceIds)->sort()->values()->all();
    }

    public function test_a_paused_devices_probes_are_not_run(): void
    {
        $agent = Agent::factory()->create();
        $this->probe();
        $live = $this->probe(['monitored' => true]);
        $this->probe(['agent_id' => $agent->id]);
        $remote = $this->probe(['agent_id' => $agent->id, 'monitored' => true]);

        $this->assertSame([$live->device_id], $this->dispatched());
        $this->assertSame([$remote->id], array_column(app(DispatchAgentJobs::class)->buildJob($agent->id)['poll']['probes'], 'probe_id'));
    }

    public function test_a_stopped_probe_does_not_alert(): void
    {
        $this->policy();
        $this->policy(AlertCondition::ProbeSlow, ['threshold' => 100]);
        $this->probe();
        $this->probe(result: ['status' => DeviceStatus::Up, 'latency_ms' => 900]);

        $this->evaluate();

        $this->assertSame(0, AlertEvent::count());
    }

    public function test_pausing_closes_the_probe_alert_with_the_paused_message(): void
    {
        $this->policy();
        $probe = $this->probe(['name' => 'Portal', 'mgmt_ip' => '10.0.0.1', 'monitored' => true]);
        $this->evaluate();

        $probe->device->update(['monitored' => false]);
        $this->evaluate();

        $this->assertSame('resolved', AlertEvent::sole()->status);
        $this->assertSame(
            '⏸ Portal (10.0.0.1) is paused. Its open alert is closed: Probe "Web check" is down on Portal (10.0.0.1) (HTTP 500).',
            Http::recorded()->last()[0]['text'],
        );
    }

    public function test_resuming_forgets_what_a_stopped_probe_last_said(): void
    {
        $this->policy();
        $probe = $this->probe();

        $probe->device->update(['monitored' => true]);
        $this->evaluate();

        $probe->refresh();
        $this->assertSame(DeviceStatus::Unknown, $probe->status);
        $this->assertSame(0, $probe->fail_streak);
        $this->assertNull($probe->message);
        $this->assertTrue($probe->isDue());
        $this->assertSame(0, AlertEvent::count());
    }
}
