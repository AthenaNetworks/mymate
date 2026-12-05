<?php

namespace Tests\Feature;

use App\Actions\Alerts\NocgenieUnavailable;
use App\Actions\Alerts\SendAlert;
use App\Jobs\DeliverNocgenieAlertJob;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Setting;
use App\Services\Import\LibreNms\LibreNmsApiSource;
use App\Services\Sso\OidcClient;
use App\Services\Sso\SsoException;
use App\Support\MailSettings;
use App\Support\OutboundHostGuard;
use App\Support\SsoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

/**
 * The outbound guard as its callers use it - alert webhooks, NOCgenie, mail, SSO and the
 * LibreNMS import - when a name leads to this machine, when it doesn't resolve, and on the way out:
 * the request goes to the addresses that were checked and never on through a redirect.
 * (The address rules themselves are in Tests\Unit\OutboundHostGuardTest.)
 */
class OutboundDestinationGuardTest extends TestCase
{
    use RefreshDatabase;

    private TestHandler $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new TestHandler;
        Log::channel('mymate')->getLogger()->pushHandler($this->log);
    }

    /** From here on every name resolves to these addresses - or, given none, to nothing. */
    private function namesResolveTo(string ...$ips): void
    {
        OutboundHostGuard::resolveUsing(static fn (): array => $ips);
    }

    /** Everything the engine log received, as one string (messages and context). */
    private function logged(): string
    {
        return collect($this->log->getRecords())
            ->map(fn ($r) => $r->message.' '.json_encode($r->context, JSON_UNESCAPED_SLASHES))
            ->implode("\n");
    }

    /** Fake every request and collect the curl options each one was sent with. */
    private function fakeHttpRecordingPins(int $status = 200): \ArrayObject
    {
        $pins = new \ArrayObject;
        Http::fake(function (Request $request, array $options) use ($pins, $status) {
            $pins[$request->url()] = $options['curl'][CURLOPT_RESOLVE] ?? null;

            return Http::response(['devices' => []], $status);
        });

        return $pins;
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

    /** @return array<string, mixed> */
    private function mail(string $host): array
    {
        return [
            'host' => $host, 'port' => 587, 'encryption' => 'tls', 'username' => 'noc@example.com',
            'password' => 'super-secret', 'from_address' => 'alerts@example.com', 'from_name' => 'My Mate NOC',
        ];
    }

    // --- When it is saved ----------------------------------------------------------------

    /** "localhost" isn't in DNS, so a DNS-only lookup called it unresolvable - and let it through. */
    public function test_a_webhook_on_a_name_for_this_machine_is_refused(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-transports', ['name' => 'Local', 'type' => 'webhook', 'webhook_url' => 'http://localhost:8080/hook'])
            ->assertStatus(422)->assertJsonValidationErrors('webhook_url');

        // Any other name the hosts file maps to this machine, the same.
        OutboundHostGuard::resolveUsing(static fn (string $host): array => $host === 'this-box' ? ['127.0.1.1'] : ['203.0.113.10']);
        $this->postJson('/api/alert-transports', ['name' => 'Local', 'type' => 'webhook', 'webhook_url' => 'http://this-box:8080/hook'])
            ->assertStatus(422)->assertJsonValidationErrors('webhook_url');

        $this->assertSame(0, AlertTransport::count());
    }

    /** IDNA folds these digits to plain ones, so the host is 127.0.0.1 to a client that applies it. */
    public function test_a_webhook_written_in_lookalike_digits_is_refused(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-transports', ['name' => 'Circled', 'type' => 'webhook', 'webhook_url' => 'http://①②⑦.⓪.⓪.①:8080/hook'])
            ->assertStatus(422)->assertJsonValidationErrors('webhook_url');
        $this->postJson('/api/alert-transports', ['name' => 'Metadata', 'type' => 'webhook', 'webhook_url' => 'http://①⑥⑨.②⑤④.①⑥⑨.②⑤④/latest/meta-data/'])
            ->assertStatus(422)->assertJsonValidationErrors('webhook_url');

        $this->assertSame(0, AlertTransport::count());
    }

    public function test_cloud_metadata_addresses_outside_link_local_space_are_refused(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-transports', ['name' => 'AWS v6', 'type' => 'webhook', 'webhook_url' => 'http://[fd00:ec2::254]/latest/meta-data/'])
            ->assertStatus(422)->assertJsonValidationErrors('webhook_url');
        $this->postJson('/api/alert-transports', ['name' => 'Alibaba', 'type' => 'nocgenie', 'nocgenie_token' => 'T', 'nocgenie_url' => 'http://100.100.100.200/'])
            ->assertStatus(422)->assertJsonValidationErrors('nocgenie_url');
        $this->putJson('/api/settings/mail', $this->mail('100.100.100.200'))
            ->assertStatus(422)->assertJsonValidationErrors('host');

        // The rest of 100.64.0.0/10 is an internal network like any other.
        $this->postJson('/api/alert-transports', ['name' => 'Overlay', 'type' => 'webhook', 'webhook_url' => 'http://100.64.0.7:8080/hook'])
            ->assertCreated();
    }

    /** Not "safe because nothing is there": refused, and for the reason it is. */
    public function test_a_name_that_does_not_resolve_is_refused_on_save_and_says_so(): void
    {
        $this->namesResolveTo();
        $this->actingAsUser();

        $res = $this->postJson('/api/alert-transports', ['name' => 'Typo', 'type' => 'webhook', 'webhook_url' => 'https://hook.exmaple.test/x'])
            ->assertStatus(422)->assertJsonValidationErrors('webhook_url');
        $this->assertStringContainsString('could not be resolved', $res->json('errors.webhook_url.0'));
        $this->assertStringNotContainsString('loopback', $res->json('errors.webhook_url.0'));

        $res = $this->putJson('/api/settings/mail', $this->mail('smtp.exmaple.test'))
            ->assertStatus(422)->assertJsonValidationErrors('host');
        $this->assertStringContainsString('could not be resolved', $res->json('errors.host.0'));

        $this->assertSame(0, AlertTransport::count());
        $this->assertNull(Setting::where('key', 'mail.smtp')->first());
    }

    public function test_a_mail_host_naming_this_machine_is_refused(): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings/mail', $this->mail('localhost'))
            ->assertStatus(422)->assertJsonValidationErrors('host');
    }

    // --- When it is used -----------------------------------------------------------------

    /**
     * The check and the request used to look the name up separately, so a name that answers
     * differently each time could be checked on a public address and contacted on loopback.
     */
    public function test_a_webhook_is_sent_to_the_addresses_that_were_checked(): void
    {
        $pins = $this->fakeHttpRecordingPins();
        $this->namesResolveTo('203.0.113.10', '203.0.113.11');
        [$policy, $event] = $this->policyWith('webhook', ['webhook_url' => 'https://hook.example.test/x']);

        app(SendAlert::class)->send($policy, $event);

        $this->assertSame(
            ['hook.example.test:443:203.0.113.10,203.0.113.11', 'hook.example.test.:443:203.0.113.10,203.0.113.11'],
            $pins['https://hook.example.test/x'],
        );
        $this->assertTrue($event->fresh()->delivered);
    }

    public function test_a_webhook_whose_name_now_leads_to_this_machine_is_not_contacted(): void
    {
        Http::fake();
        [$policy, $event] = $this->policyWith('webhook', ['webhook_url' => 'https://hook.example.test/x']);
        $this->namesResolveTo('203.0.113.10', '127.0.0.1'); // one bad address is enough

        app(SendAlert::class)->send($policy, $event);

        Http::assertNothingSent();
        $this->assertStringContainsString('not a safe outbound destination', $this->logged());
        $this->assertFalse($event->fresh()->delivered);
    }

    public function test_a_webhook_whose_name_does_not_resolve_just_now_is_logged_as_that_and_works_again_later(): void
    {
        Http::fake();
        [$policy, $event] = $this->policyWith('webhook', ['webhook_url' => 'https://hook.example.test/x']);

        $this->namesResolveTo(); // DNS is down
        app(SendAlert::class)->send($policy, $event);

        Http::assertNothingSent();
        $this->assertStringContainsString('could not be resolved', $this->logged());
        $this->assertStringNotContainsString('not a safe outbound destination', $this->logged());
        $this->assertStringNotContainsString('hook.example.test', $this->logged()); // still no URL in the log

        $this->namesResolveTo('203.0.113.10'); // and back
        app(SendAlert::class)->send($policy, $event);

        Http::assertSentCount(1);
        $this->assertTrue($event->fresh()->delivered);
    }

    /** A failed lookup is an outage, so the job retries it; only a real refusal is given up on. */
    public function test_nocgenie_retries_a_name_that_does_not_resolve_instead_of_giving_up(): void
    {
        Http::fake(['*' => Http::response([], 202)]);
        [, $event] = $this->policyWith('nocgenie', ['nocgenie_token' => 'T', 'nocgenie_url' => 'https://noc.example.test']);
        $job = fn () => (new DeliverNocgenieAlertJob(AlertTransport::first()->id, $event->id, 'msg', ['event' => 'alert.firing']))->withFakeQueueInteractions();

        $this->namesResolveTo();
        $retry = null;
        try {
            $job()->handle(app(SendAlert::class));
        } catch (NocgenieUnavailable $e) {
            $retry = $e->getMessage(); // thrown on, so the queue's backoff schedules the next try
        }
        $this->assertSame('NOCgenie host name could not be resolved.', $retry);
        Http::assertNothingSent();
        $this->assertFalse($event->fresh()->delivered);
        $this->assertStringNotContainsString('refused the alert', $this->logged());

        $this->namesResolveTo('203.0.113.10');
        $job()->handle(app(SendAlert::class));

        $this->assertTrue($event->fresh()->delivered);
    }

    public function test_nocgenie_is_sent_to_the_addresses_that_were_checked(): void
    {
        $pins = $this->fakeHttpRecordingPins(202);
        $hosted = AlertTransport::factory()->create(['type' => 'nocgenie', 'config' => ['nocgenie_token' => 'T']]);
        $own = AlertTransport::factory()->create(['type' => 'nocgenie', 'config' => ['nocgenie_token' => 'T', 'nocgenie_url' => 'http://noc.internal:8080/base']]);

        app(SendAlert::class)->deliver($hosted, 'msg');
        app(SendAlert::class)->deliver($own, 'msg');

        $hostedHost = (string) parse_url(SendAlert::NOCGENIE_URL, PHP_URL_HOST);
        $this->assertSame(["{$hostedHost}:443:203.0.113.10", "{$hostedHost}.:443:203.0.113.10"], $pins[SendAlert::NOCGENIE_URL.'/api/v1/inbound']);
        $this->assertSame(['noc.internal:8080:203.0.113.10', 'noc.internal.:8080:203.0.113.10'], $pins['http://noc.internal:8080/base/api/v1/inbound']);
    }

    /**
     * Mail can't fall back to the default mailer over a failed lookup - that would send the
     * message somewhere the operator didn't choose, with a log line blaming an unsafe host.
     */
    public function test_mail_fails_the_send_when_its_host_does_not_resolve_and_recovers(): void
    {
        $this->actingAsUser();
        $this->putJson('/api/settings/mail', $this->mail('smtp.example.com'))->assertOk();

        $this->namesResolveTo();
        $failure = null;
        try {
            app(MailSettings::class)->apply();
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertSame('The mail server name could not be resolved.', $failure);
        $this->assertStringNotContainsString('not a safe outbound destination', $this->logged());
        $this->postJson('/api/settings/mail/test', ['to' => 'ops@example.com'])->assertStatus(422)->assertJsonPath('ok', false);

        $this->namesResolveTo('203.0.113.10');
        $this->assertSame('smtp', app(MailSettings::class)->apply());

        // A host that now leads to this machine is still the default-mailer fallback it was.
        $this->namesResolveTo('127.0.0.1');
        $this->assertNull(app(MailSettings::class)->apply());
        $this->assertStringContainsString('mail: configured host is not a safe outbound destination', $this->logged());
    }

    private function enableSso(string $issuer): void
    {
        app(SsoSettings::class)->save([
            'enabled' => true, 'provider' => 'oidc', 'tenant' => '', 'issuer' => $issuer, 'client_id' => 'mymate-client',
            'client_secret' => 'top-secret', 'role_claim' => 'roles', 'admin_role' => 'MyMate.Admin', 'operator_role' => 'MyMate.Operator',
        ]);
    }

    public function test_the_sso_provider_is_contacted_on_the_addresses_that_were_checked(): void
    {
        $pins = new \ArrayObject;
        Http::fake(function (Request $request, array $options) use ($pins) {
            $pins[$request->url()] = $options['curl'][CURLOPT_RESOLVE] ?? null;

            return str_ends_with($request->url(), '/token')
                ? Http::response(['error' => 'invalid_grant'], 400)
                : Http::response(['issuer' => 'https://idp.example.test', 'authorization_endpoint' => 'https://idp.example.test/authorize', 'token_endpoint' => 'https://login.example.test:8443/token']);
        });
        $this->enableSso('https://idp.example.test');

        try {
            app(OidcClient::class)->exchange('code', 'https://mymate.example.test/callback', 'verifier', 'nonce');
        } catch (SsoException) {
            // the faked provider turns the code down - only where the two requests went matters
        }

        $this->assertSame(['idp.example.test:443:203.0.113.10', 'idp.example.test.:443:203.0.113.10'], $pins['https://idp.example.test/.well-known/openid-configuration']);
        $this->assertSame(['login.example.test:8443:203.0.113.10', 'login.example.test.:8443:203.0.113.10'], $pins['https://login.example.test:8443/token']);
    }

    /** DNS failing is the provider being unreachable ("try again shortly"), not a bad configuration. */
    public function test_an_sso_provider_whose_name_does_not_resolve_is_unreachable_not_invalid(): void
    {
        Http::fake(['*' => Http::response(['issuer' => 'https://idp.example.test', 'authorization_endpoint' => 'https://idp.example.test/authorize', 'token_endpoint' => 'https://idp.example.test/token'])]);
        $this->enableSso('https://idp.example.test');
        $this->actingAsUser();

        $this->namesResolveTo();
        $res = $this->postJson('/api/settings/sso/test')->assertStatus(422)->assertJsonPath('reason', 'provider_unreachable');
        $this->assertStringContainsString('could not resolve', $res->json('message'));
        Http::assertNothingSent();

        $this->namesResolveTo('127.0.0.1'); // whereas a name that leads here is a bad provider
        $this->postJson('/api/settings/sso/test')->assertStatus(422)->assertJsonPath('reason', 'provider_invalid');
        Http::assertNothingSent();

        $this->namesResolveTo('203.0.113.10');
        $this->postJson('/api/settings/sso/test')->assertOk()->assertJsonPath('ok', true);
    }

    /** Only the URL that was entered is checked, so the import must not be led on from it. */
    public function test_the_librenms_import_does_not_follow_a_redirect(): void
    {
        Http::fake([
            'librenms.example/*' => Http::response('', 302, ['Location' => 'http://127.0.0.1:9000/api/v0/devices']),
            '*' => Http::response(['devices' => [['hostname' => 'internal', 'ip' => '10.9.9.9']]]),
        ]);
        $this->actingAsUser();

        $res = $this->postJson('/api/imports/librenms/preview', ['driver' => 'api', 'base_url' => 'http://librenms.example', 'token' => 'TOKEN'])
            ->assertStatus(422);

        Http::assertNotSent(fn ($r) => str_contains($r->url(), '127.0.0.1'));
        Http::assertSentCount(1);
        $this->assertStringContainsString('redirect', $res->json('message'));
    }

    public function test_the_librenms_import_is_sent_to_the_addresses_that_were_checked(): void
    {
        $pins = $this->fakeHttpRecordingPins();

        (new LibreNmsApiSource('http://librenms.example', 'TOKEN'))->devices();

        $this->assertSame(['librenms.example:80:203.0.113.10', 'librenms.example.:80:203.0.113.10'], $pins['http://librenms.example/api/v0/devices']);
    }

    public function test_the_librenms_import_says_when_its_host_does_not_resolve_or_is_this_machine(): void
    {
        Http::fake();
        $this->actingAsUser();

        $this->namesResolveTo();
        $this->postJson('/api/imports/librenms/preview', ['driver' => 'api', 'base_url' => 'http://librenms.exmaple', 'token' => 'T'])
            ->assertStatus(422)->assertJsonPath('message', 'LibreNMS: The LibreNMS host name could not be resolved.');

        $this->postJson('/api/imports/librenms/preview', ['driver' => 'api', 'base_url' => 'http://localhost:8000', 'token' => 'T'])
            ->assertStatus(422);
        OutboundHostGuard::resolveUsing(static fn (): array => ['127.0.0.1']);
        $this->postJson('/api/imports/librenms/preview', ['driver' => 'api', 'base_url' => 'http://localhost:8000', 'token' => 'T'])
            ->assertStatus(422)->assertJsonPath('message', 'LibreNMS: The LibreNMS URL is not a safe destination.');

        Http::assertNothingSent();
    }
}
