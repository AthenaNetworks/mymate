<?php

namespace Tests\Feature;

use App\Actions\Alerts\Graphs\SvgToPng;
use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\Messages\DiscordMessage;
use App\Actions\Alerts\Messages\DiscordPost;
use App\Actions\Alerts\Messages\RenderedMessage;
use App\Actions\Alerts\SendAlert;
use App\Actions\History\ManageHistoryPartitions;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\MessageFormat;
use App\Jobs\DeliverAlertEmailJob;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AlertDiscordTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK = 'https://discord.example.test/api/webhooks/1/x';

    private const ROLE = '123456789012345678';

    private Device $device;

    private AlertPolicy $policy;

    private AlertEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow('2026-12-21 14:05:00');
        config(['app.url' => 'https://mm.example.test']);
        $this->app->instance(SvgToPng::class, new class extends SvgToPng
        {
            public function __construct() {}

            public function available(): bool
            {
                return true;
            }

            public function __invoke(string $svg): ?string
            {
                return "\x89PNG full";
            }
        });
        $this->device = Device::factory()->create(['name' => 'core-sw-01', 'mgmt_ip' => '10.20.0.2', 'status' => DeviceStatus::Down]);
        $this->policy = AlertPolicy::factory()->create(['name' => 'Core down', 'condition' => AlertCondition::DeviceDown]);
        $this->event = AlertEvent::create([
            'alert_policy_id' => $this->policy->id, 'dedupe_key' => "device:{$this->device->id}", 'status' => 'firing',
            'message' => 'Device core-sw-01 (10.20.0.2) is down.', 'delivered' => false,
            'breach_started_at' => now()->subMinutes(3), 'fired_at' => now(),
        ]);
    }

    private function pings(): void
    {
        $rows = [];
        for ($s = 5400; $s > 0; $s -= 60) {
            $rows[] = ['device_id' => $this->device->id, 'ts' => now()->subSeconds($s), 'rtt_ms' => 3, 'loss_pct' => 0];
        }
        // The migrations only make partitions around today's date, not the day the clock is pinned to.
        app(ManageHistoryPartitions::class)->ensure('ping_samples', 'day', now());
        DB::table('ping_samples')->insert($rows);
    }

    private function transport(?string $format, ?string $mention = null): AlertTransport
    {
        $t = AlertTransport::factory()->create([
            'type' => 'discord', 'format' => $format, 'config' => ['webhook_url' => self::HOOK],
            'message_options' => $mention !== null ? ['mention' => $mention] : null,
        ]);
        $this->policy->transports()->attach($t->id);

        return $t;
    }

    /** Send, and return the JSON of every message posted so far. @return list<array<string, mixed>> */
    private function send(bool $recovery = false): array
    {
        app(SendAlert::class)->{$recovery ? 'sendRecovery' : 'send'}($this->policy->fresh(), $this->event->fresh());

        return Http::recorded()->map(fn ($pair) => self::sent($pair[0]))->values()->all();
    }

    /** @return array<string, mixed> */
    private static function sent(Request $request): array
    {
        if (! $request->isMultipart()) {
            return $request->data();
        }
        $part = collect($request->data())->firstWhere('name', 'payload_json');

        return json_decode($part['contents'], true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed>|null $context */
    private function build(string $markdown, ?array $context = null, string $title = 'T'): DiscordPost
    {
        return app(DiscordMessage::class)->build(
            MessageFormat::Card, new RenderedMessage($title, $markdown, 'T'), $context ?? app(AlertContext::class)->sample(null, false), false,
        );
    }

    public function test_the_detail_card_has_title_fields_uploaded_graph_and_one_button(): void
    {
        Http::fake();
        $this->pings();
        $this->transport('card');

        $body = $this->send()[0];
        $request = Http::recorded()[0][0];

        $this->assertSame(self::HOOK.'?wait=true&with_components=true', $request->url());
        $file = collect($request->data())->firstWhere('name', 'files[0]');
        $this->assertSame(["\x89PNG full", 'graph-1.png'], [$file['contents'], $file['filename']]);

        $embed = $body['embeds'][0];
        $this->assertSame('⚠️ [DOWN] core-sw-01 (10.20.0.2)', $embed['title']);
        $this->assertSame("https://mm.example.test/devices/{$this->device->id}", $embed['url']);
        $this->assertSame(0xDC2626, $embed['color']);
        $this->assertStringContainsString('**Device core-sw-01 (10.20.0.2) is down.**', $embed['description']);
        $this->assertStringContainsString('- Alert Policy: Core down', $embed['description']);
        $this->assertContains('attachment://graph-1.png', array_column(array_column($body['embeds'], 'image'), 'url'));
        $buttons = $body['components'][0]['components'];
        $this->assertSame(['Device Overview'], array_column(array_merge(...array_column($body['components'], 'components')), 'label'));
        $text = implode("\n", array_column($body['embeds'], 'description'));
        $this->assertStringContainsString('**Device Links**', $text);
        $this->assertStringContainsString('[Latency graph](https://', $text); // a picture can't be clicked
        $this->assertSame([5], array_values(array_unique(array_column($buttons, 'style'))));
        $this->assertSame(['parse' => []], $body['allowed_mentions']);
        $this->assertArrayNotHasKey('content', $body);
        $this->assertTrue($this->event->fresh()->delivered);
    }

    public function test_the_summary_card_and_its_recovery(): void
    {
        Http::fake();
        $this->pings();
        $this->transport('summary', self::ROLE);
        $this->event->update(['resolved_at' => now(), 'recovery_started_at' => now()]);

        $this->send();
        [$down, $up] = $this->send(true);

        $this->assertCount(1, $down['embeds']);
        $this->assertStringStartsWith('Down since 14:02 UTC', $down['embeds'][0]['description']);
        $this->assertSame(['Device Overview'], array_column($down['components'][0]['components'], 'label'));
        $this->assertSame('<@&'.self::ROLE.'>', $down['content']);
        $this->assertSame(['parse' => [], 'roles' => [self::ROLE]], $down['allowed_mentions']);

        $this->assertSame('✅ [UP] core-sw-01 (10.20.0.2), 3 min', $up['embeds'][0]['title']);
        $this->assertSame(0x16A34A, $up['embeds'][0]['color']);
        $this->assertArrayNotHasKey('content', $up); // a recovery pings nobody
        $this->assertSame(['parse' => []], $up['allowed_mentions']);
    }

    public function test_without_a_format_the_message_is_the_email_subject(): void
    {
        Http::fake();
        $this->transport(null);

        $this->assertSame('⚠️ [DOWN] core-sw-01 (10.20.0.2)', $this->send()[0]['content']);
        $this->assertTrue($this->event->fresh()->delivered);

        $this->policy->update(['condition' => AlertCondition::HighMetric, 'params' => ['metric' => 'cpu', 'threshold' => 90]]);
        $this->event->update(['message' => 'core-sw-01 CPU is 97%.']);
        $this->assertStringEndsWith("\ncore-sw-01 CPU is 97%. (sustained 3 min)", $this->send()[1]['content']);
    }

    public function test_names_from_the_network_cannot_format_link_or_ping(): void
    {
        Http::fake();
        $this->device->update(['name' => '@everyone <@&'.self::ROLE.'> **x** ||y|| [z](https://bad.example)']);
        $simple = $this->transport(null, 'here');

        $body = $this->send()[0];
        $this->assertStringStartsWith('@here ⚠️ [DOWN] ', $body['content']);
        $this->assertSame(['parse' => ['everyone']], $body['allowed_mentions']);
        $this->assertStringNotContainsString('@everyone', $body['content']);
        $this->assertStringContainsString('\<@&'.self::ROLE.'>', $body['content']);
        $this->assertStringContainsString('\*\*x\*\* \|\|y\|\| [z]\(https', $body['content']);

        $simple->update(['format' => 'card']);
        $card = $this->send()[1];
        $this->assertSame('@here', $card['content']);
        $this->assertStringNotContainsString('[z](', json_encode($card['embeds'], JSON_UNESCAPED_SLASHES));
    }

    public function test_the_body_keeps_its_order_across_embeds(): void
    {
        $post = $this->build(<<<'MD'
            Intro

            - Site: North
            - Seen: 14:02

            ![latency](graph:latency)

            ![bandwidth](graph:bandwidth)

            ### Dependents

            - ap-01
            - ap-02

            > quoted
            > twice

            ```
            a *b* <c>
            ```
            MD);
        $embeds = $post->body['embeds'];

        $this->assertCount(4, $embeds);
        $this->assertSame(['Intro', 2], [$embeds[0]['description'], count($embeds[0]['fields'])]);
        foreach ([1 => 'Latency graph', 2 => 'Traffic graph'] as $i => $label) {
            $this->assertMatchesRegularExpression("#^\\[{$label}\\]\\(https://\\S+\\)$#", $embeds[$i]['description']);
            $this->assertSame("attachment://graph-{$i}.png", $embeds[$i]['image']['url']);
        }
        $this->assertSame("### Dependents\n- ap-01\n- ap-02\n\n> quoted twice\n\n```\na *b* <c>\n```", $embeds[3]['description']);
        $this->assertSame(['graph-1.png', 'graph-2.png'], array_keys($post->files));
    }

    public function test_a_message_stays_within_discords_limits(): void
    {
        $long = implode("\n\n", array_fill(0, 400, str_repeat('⚠️ long ', 20)));
        $facts = implode("\n", array_map(fn ($i) => "- Fact {$i}: ".str_repeat('v', 30), range(1, 60)));
        foreach (["{$long}\n\n![latency](graph:latency)", "{$facts}\n\n![latency](graph:latency)", str_repeat('x', 20_000), "{$facts}\n\n{$long}"] as $markdown) {
            $body = $this->build($markdown, title: str_repeat('🔥', 300))->body;
            $this->assertLessThanOrEqual(6000, DiscordMessage::characters($body));
            $this->assertLessThanOrEqual(10, count($body['embeds']));
            foreach ($body['embeds'] as $e) {
                $this->assertLessThanOrEqual(4096, mb_strlen($e['description'] ?? ''));
                $this->assertLessThanOrEqual(25, count($e['fields'] ?? []));
                $this->assertLessThanOrEqual(256, mb_strlen($e['title'] ?? ''));
            }
        }

        // The text is cut and says so, but the graph after it is kept.
        $embeds = $this->build("{$long}\n\n![latency](graph:latency)")->body['embeds'];
        $this->assertSame('Shortened to fit in Discord.', last($embeds)['footer']['text']);
        $this->assertSame('attachment://graph-1.png', last($embeds)['image']['url']);
        $this->assertGreaterThan(5000, DiscordMessage::characters(['embeds' => $embeds]));
    }

    public function test_addresses_discord_refuses_go_in_the_text(): void
    {
        config(['app.url' => 'https://localhost:9443']);
        Http::fake();
        $this->transport('summary');

        $body = $this->send()[0];

        $this->assertArrayNotHasKey('components', $body);
        $this->assertArrayNotHasKey('url', $body['embeds'][0]);
        $this->assertStringContainsString("[Device Overview](https://localhost:9443/devices/{$this->device->id})", $body['embeds'][0]['description']);
    }

    public function test_a_refused_card_is_sent_without_its_button_then_as_the_simple_message(): void
    {
        $this->transport('card');
        Http::fakeSequence('*')->push('bad url', 400)->push('', 200)->push('bad', 400)->push('bad', 400)->push('', 200);

        $sent = $this->send();
        $this->assertCount(2, $sent);
        $this->assertArrayHasKey('components', $sent[0]);
        $this->assertArrayNotHasKey('components', $sent[1]);
        $this->assertStringContainsString('[Device Overview](', json_encode($sent[1], JSON_UNESCAPED_SLASHES));

        $sent = $this->send();
        $this->assertCount(5, $sent);
        $this->assertSame('⚠️ [DOWN] core-sw-01 (10.20.0.2)', $sent[4]['content']);
        $this->assertTrue($this->event->fresh()->delivered);
    }

    public function test_when_discord_is_busy_it_waits_without_using_up_a_try(): void
    {
        $t = $this->transport('card');
        Http::fake(['*' => Http::response(['retry_after' => 7.2], 429, ['Retry-After' => '7.2'])]);
        Bus::fake();
        $run = function (int $waits) use ($t): void {
            $job = new DeliverAlertEmailJob($t->id, $this->event->id, false);
            $job->waits = $waits;
            $job->handle(app(SendAlert::class));
        };

        $run(0);
        Bus::assertDispatched(DeliverAlertEmailJob::class, fn ($job) => $job->waits === 1 && $job->delay >= 8 && $job->delay <= 10 && $job->queue === 'poll');
        $this->assertFalse($this->event->fresh()->delivered);

        try {
            $run(30);
            $this->fail('It should give up waiting.');
        } catch (RequestException) {
        }

        // It recovered in the meantime: a late "down" would only confuse.
        $this->event->update(['status' => 'resolved']);
        $count = Http::recorded()->count();
        $run(1);
        $this->assertCount($count, Http::recorded());
    }

    public function test_an_outage_is_retried(): void
    {
        $t = $this->transport(null);
        Http::fake(['*' => Http::response('', 503)]);

        $this->expectException(RequestException::class);
        (new DeliverAlertEmailJob($t->id, $this->event->id, false))->handle(app(SendAlert::class));
    }

    public function test_the_api_takes_the_formats_and_a_mention(): void
    {
        $this->actingAsUser();
        $make = ['name' => 'Discord', 'type' => 'discord', 'webhook_url' => 'https://93.184.216.34/hook'];
        $this->postJson('/api/alert-transports', $make + ['format' => 'card', 'message_options' => ['mention' => 'here']])
            ->assertCreated()->assertJsonPath('data.format', 'card')->assertJsonPath('data.message_options.mention', 'here');
        $this->postJson('/api/alert-transports', $make + ['message_options' => ['mention' => self::ROLE]])
            ->assertCreated()->assertJsonPath('data.message_options.mention', self::ROLE);
        $this->postJson('/api/alert-transports', $make + ['format' => 'rich'])->assertJsonValidationErrors('format');
        foreach (['everyone', '<@&1>', '12'] as $bad) {
            $this->postJson('/api/alert-transports', $make + ['message_options' => ['mention' => $bad]])->assertJsonValidationErrors('message_options.mention');
        }
    }

    public function test_the_test_button_and_the_preview(): void
    {
        Http::fake();
        $this->actingAsUser();
        $t = $this->transport('card');

        $this->postJson("/api/alert-transports/{$t->id}/test")->assertOk();
        $this->assertStringStartsWith('[TEST] ⚠️ [DOWN]', self::sent(Http::recorded()[0][0])['embeds'][0]['title']);

        $data = $this->postJson('/api/alert-templates/preview', ['format' => 'card', 'transport' => 'discord'])->assertOk()->json('data');
        $this->assertStringContainsString('Overview', $data['html']);
        $this->assertSame(2, substr_count($data['html'], 'src="data:image/png'));
        $this->assertGreaterThan(100, $data['characters']);
        $this->assertNull($data['bytes']);
        $this->assertNull($this->postJson('/api/alert-templates/preview', ['format' => 'card'])->json('data.characters'));
    }
}
