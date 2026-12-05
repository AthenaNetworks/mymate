<?php

namespace Tests\Feature;

use App\Actions\Alerts\SendAlert;
use App\Jobs\DeliverNocgenieAlertJob;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

/**
 * A failed delivery is logged without the transport's secret. For a webhook the URL is the
 * secret and Telegram's URL carries the bot token, and a connection failure's message ends
 * with the full request URL (Guzzle adds "for <uri>").
 */
class AlertDeliveryFailureLogTest extends TestCase
{
    use RefreshDatabase;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new TestHandler;
        Log::channel('mymate')->getLogger()->pushHandler($this->log);
    }

    /** @param array<string, mixed> $config @return array{AlertPolicy, AlertEvent} */
    private function policyWith(string $type, array $config): array
    {
        $transport = AlertTransport::factory()->create(['type' => $type, 'config' => $config]);
        $policy = AlertPolicy::factory()->create();
        $policy->transports()->attach($transport->id);
        $event = AlertEvent::create([
            'alert_policy_id' => $policy->id, 'dedupe_key' => 'device:1', 'status' => 'firing',
            'message' => 'Device X is down.', 'delivered' => false, 'fired_at' => now(),
        ]);

        return [$policy, $event];
    }

    /** Everything the engine log received, as one string (messages and context). */
    private function logged(): string
    {
        return collect($this->log->getRecords())
            ->map(fn ($r) => $r->message.' '.json_encode($r->context, JSON_UNESCAPED_SLASHES))
            ->implode("\n");
    }

    public function test_a_webhook_connection_failure_is_logged_without_the_webhook_url(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        [$policy, $event] = $this->policyWith('slack', ['webhook_url' => 'https://hooks.slack.example.test/services/T000/B000/SECRETPATH']);

        app(SendAlert::class)->send($policy, $event);

        $this->assertTrue($this->log->hasErrorThatContains('alert: transport failed'));
        $this->assertStringNotContainsString('SECRETPATH', $this->logged());
        $this->assertStringNotContainsString('/services/', $this->logged());
        // Not the host either: some webhook services put the secret in the host name.
        $this->assertStringNotContainsString('hooks.slack.example.test', $this->logged());
        // Still says what went wrong.
        $this->assertStringContainsString('ConnectionException: dns lookup failed (cURL error 6)', $this->logged());
    }

    public function test_a_telegram_connection_failure_is_logged_without_the_bot_token(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        [$policy, $event] = $this->policyWith('telegram', ['telegram_token' => '123456:SECRETBOTTOKEN', 'telegram_chat_id' => '999']);

        app(SendAlert::class)->send($policy, $event);

        $this->assertTrue($this->log->hasErrorThatContains('alert: transport failed'));
        $this->assertStringNotContainsString('SECRETBOTTOKEN', $this->logged());
    }

    public function test_a_failed_recovery_is_logged_without_the_secret_too(): void
    {
        Http::fake(['*' => Http::failedConnection()]);
        [$policy, $event] = $this->policyWith('telegram', ['telegram_token' => '123456:SECRETBOTTOKEN', 'telegram_chat_id' => '999']);

        app(SendAlert::class)->sendRecovery($policy, $event);

        $this->assertTrue($this->log->hasErrorThatContains('alert: recovery transport failed'));
        $this->assertStringNotContainsString('SECRETBOTTOKEN', $this->logged());
    }

    public function test_an_http_error_is_logged_as_its_status_without_the_response_body(): void
    {
        // A web server's error page usually repeats the requested path - which is the secret.
        Http::fake(['*' => Http::response('The requested URL /hooks/SECRETPATH was not found on this server.', 404)]);
        [$policy, $event] = $this->policyWith('webhook', ['webhook_url' => 'https://hook.example.test/hooks/SECRETPATH']);

        app(SendAlert::class)->send($policy, $event);

        $this->assertStringNotContainsString('SECRETPATH', $this->logged());
        $this->assertStringContainsString('HTTP 404', $this->logged());
    }

    public function test_a_nocgenie_delivery_that_gave_up_is_logged_without_the_request_url(): void
    {
        [, $event] = $this->policyWith('nocgenie', ['nocgenie_token' => 'T', 'nocgenie_url' => 'https://noc.example.test/base']);
        $job = new DeliverNocgenieAlertJob(AlertTransport::first()->id, $event->id, 'msg', ['event' => 'alert.firing']);

        $job->failed(new ConnectionException('cURL error 28: Operation timed out (see https://curl.se/libcurl/c/libcurl-errors.html) for https://noc.example.test/base/api/v1/inbound'));

        $this->assertTrue($this->log->hasErrorThatContains('alert: NOCgenie delivery gave up after retrying'));
        $this->assertStringNotContainsString('noc.example.test', $this->logged());
        $this->assertStringContainsString('ConnectionException: timed out (cURL error 28)', $this->logged());
    }
}
