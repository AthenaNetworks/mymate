<?php

namespace Tests\Feature;

use App\Actions\Alerts\Graphs\SvgToPng;
use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\Messages\CardMarkdown;
use App\Actions\Alerts\Messages\DiscordMessage;
use App\Actions\Alerts\Messages\RenderedMessage;
use App\Actions\Alerts\Messages\TeamsCard;
use App\Actions\Alerts\SendAlert;
use App\Actions\History\ManageHistoryPartitions;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\MessageFormat;
use App\Jobs\DeliverAlertEmailJob;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTemplate;
use App\Models\AlertTransport;
use App\Models\Device;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AlertTeamsCardTest extends TestCase
{
    use RefreshDatabase;

    private const HOOK = 'https://example.westus.logic.azure.com/workflows/x';

    private Device $device;

    private AlertPolicy $policy;

    private AlertEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Carbon::setTestNow('2026-12-21 14:05:00');
        config(['app.url' => 'https://mm.example.test']);
        $this->picture("\x89PNG small");
        $this->device = Device::factory()->create(['name' => 'core-sw-01', 'mgmt_ip' => '10.20.0.2', 'status' => DeviceStatus::Down]);
        $this->policy = AlertPolicy::factory()->create(['name' => 'Core down', 'condition' => AlertCondition::DeviceDown]);
        $this->event = AlertEvent::create([
            'alert_policy_id' => $this->policy->id, 'dedupe_key' => "device:{$this->device->id}", 'status' => 'firing',
            'message' => 'Device core-sw-01 (10.20.0.2) is down.', 'delivered' => false,
            'breach_started_at' => now()->subMinutes(3), 'fired_at' => now(),
        ]);
    }

    /** What every graph is drawn as (a test machine may have no resvg). */
    private function picture(string $png): void
    {
        $this->app->instance(SvgToPng::class, new class($png) extends SvgToPng
        {
            public function __construct(private string $png) {}

            public function available(): bool
            {
                return true;
            }

            public function __invoke(string $svg): ?string
            {
                return $this->png;
            }
        });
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

    private function transport(?string $format, ?string $body = null): AlertTransport
    {
        $template = $body === null ? null : AlertTemplate::create(['name' => 'T', 'content' => ['versions' => ['general' => [
            'alert' => ['subject' => 'My {{ device.name }}', 'body' => $body, 'short' => ''],
        ]]]]);
        $t = AlertTransport::factory()->create(['type' => 'teams', 'format' => $format, 'alert_template_id' => $template?->id, 'config' => ['webhook_url' => self::HOOK]]);
        $this->policy->transports()->attach($t->id);

        return $t;
    }

    /** Send, and return the bodies posted. @return list<array<string, mixed>> */
    private function send(bool $recovery = false): array
    {
        app(SendAlert::class)->{$recovery ? 'sendRecovery' : 'send'}($this->policy->fresh(), $this->event->fresh());

        return Http::recorded()->map(fn ($pair) => $pair[0]->data())->values()->all();
    }

    /** @return array<string, mixed> */
    private static function card(array $payload): array
    {
        return $payload['attachments'][0]['content'];
    }

    /** @return list<array<string, mixed>> */
    private static function ofType(array $card, string $type): array
    {
        return array_values(array_filter($card['body'], fn ($e) => $e['type'] === $type));
    }

    public function test_the_detail_card_has_title_facts_graph_and_one_button(): void
    {
        Http::fake();
        $this->pings();
        $this->transport('card');

        $payload = $this->send()[0];
        $card = self::card($payload);

        $this->assertSame('message', $payload['type']);
        $this->assertSame('⚠️ [DOWN] core-sw-01 (10.20.0.2)', $payload['text']);
        $this->assertSame('attention', $card['body'][0]['style']);
        $this->assertSame('⚠️ [DOWN] core-sw-01 (10.20.0.2)', $card['body'][0]['items'][0]['text']);
        $this->assertContains('- Alert Policy: Core down', array_column(self::ofType($card, 'TextBlock'), 'text'));
        $image = self::ofType($card, 'Image')[0];
        $this->assertSame('data:image/png;base64,'.base64_encode("\x89PNG small"), $image['url']);
        $this->assertStringContainsString('Latency to core-sw-01', $image['altText']);
        $this->assertStringContainsString("/devices/{$this->device->id}?tab=graphs", $image['selectAction']['url']);
        $this->assertSame(['Device Overview'], array_column($card['actions'], 'title'));
        $this->assertSame("https://mm.example.test/devices/{$this->device->id}", $card['actions'][0]['url']);
        $this->assertStringContainsString('- [Overview](https://mm.example.test/devices/'.$this->device->id.') · [Events](', json_encode($card['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $this->assertTrue($this->event->fresh()->delivered);
    }

    public function test_the_summary_card_is_short(): void
    {
        Http::fake();
        $this->pings();
        $this->transport('summary');
        $this->event->update(['resolved_at' => now(), 'recovery_started_at' => now(), 'status' => 'firing']);

        $this->send();
        $sent = $this->send(true);
        [$down, $up] = [self::card($sent[0]), self::card($sent[1])];

        $this->assertSame(['Container', 'TextBlock'], array_column($down['body'], 'type'));
        $this->assertStringStartsWith('Down since 14:02 UTC', $down['body'][1]['text']);
        $this->assertSame(['Device Overview'], array_column($down['actions'], 'title'));
        $this->assertSame('good', $up['body'][0]['style']);
        $this->assertSame('✅ [UP] core-sw-01 (10.20.0.2), 3 min', $up['body'][0]['items'][0]['text']);
        $this->assertStringStartsWith('Down 14:02 to 14:05 UTC', $up['body'][1]['text']);
    }

    public function test_without_a_format_the_message_is_the_email_subject(): void
    {
        Http::fake();
        $this->transport(null);

        $down = self::card($this->send()[0]);
        $this->assertSame(['⚠️ [DOWN] core-sw-01 (10.20.0.2)'], array_column($down['body'], 'text'));

        // Other alerts keep their message, which has the figures.
        $this->policy->update(['condition' => AlertCondition::HighMetric, 'params' => ['metric' => 'cpu', 'threshold' => 90]]);
        $this->event->update(['message' => 'core-sw-01 CPU is 97%.']);
        $cpu = self::card($this->send()[1]);
        $this->assertStringContainsString('core-sw-01 (10.20.0.2)', $cpu['body'][0]['text']);
        $this->assertSame('core-sw-01 CPU is 97%. (sustained 3 min)', $cpu['body'][1]['text']);
    }

    public function test_names_from_the_network_cannot_format_or_link(): void
    {
        Http::fake();
        $this->device->update(['name' => '**x** [click](https://bad.example) `y`']);
        $this->transport('card');

        $card = self::card($this->send()[0]);

        $this->assertSame('⚠️ [DOWN] \*\*x\*\* [click]\(https://bad.example) \`y\` (10.20.0.2)', $card['body'][0]['items'][0]['text']);
        $this->assertStringNotContainsString('[click](', json_encode($card, JSON_UNESCAPED_SLASHES));
    }

    public function test_markdown_becomes_what_a_card_has(): void
    {
        $body = CardMarkdown::convert(<<<'MD'
            ## Big *title*

            Some **bold** and [a link](https://ok.example/a_(b)), [bad](javascript:alert(1)).

            - Site: North
            - Seen: 14:02

            1. one
            2. two

            - plain
            - Site: mixed

            ---

            > quoted

            | A | B |
            |---|---|
            | 1 | 2 |

            <b>raw</b> ![logo](http://plain.example/x.png)

            [One](https://ok.example/1) · [Two](https://ok.example/2)
            MD);

        $this->assertSame(['Big _title_', 'Bolder'], [$body[0]['text'], $body[0]['weight']]);
        $this->assertSame('Some **bold** and [a link](https://ok.example/a_%28b%29), bad.', $body[1]['text']);
        $this->assertSame([['title' => 'Site', 'value' => 'North'], ['title' => 'Seen', 'value' => '14:02']], $body[2]['facts']);
        $this->assertSame("1. one\n2. two", $body[3]['text']);
        $this->assertSame("- plain\n- Site: mixed", $body[4]['text']);
        $this->assertSame(['quoted', true, true], [$body[5]['text'], $body[5]['isSubtle'], $body[5]['separator']]);
        $this->assertSame(['A · B', '1 · 2'], [$body[6]['text'], $body[7]['text']]);
        $this->assertSame('<b>raw</b>', $body[8]['text']);
        $this->assertSame('[One](https://ok.example/1) · [Two](https://ok.example/2)', $body[9]['text']);
        $this->assertCount(10, $body);
    }

    public function test_a_card_stays_within_the_limit(): void
    {
        $context = app(AlertContext::class)->sample(null, false);
        $build = fn (string $md) => app(TeamsCard::class)->build(MessageFormat::Card, new RenderedMessage('T', $md, 'T'), $context, false);
        $graphs = "Body\n\n![latency](graph:latency)\n\n![bandwidth](graph:bandwidth)";

        $this->picture(str_repeat('x', 8_000)); // both fit
        $this->assertCount(2, self::ofType(self::card($build($graphs)), 'Image'));

        $this->picture(str_repeat('x', 15_000)); // one does
        $payload = $build($graphs);
        $this->assertCount(1, self::ofType(self::card($payload), 'Image'));
        $this->assertSame(['Device Overview'], array_column(self::card($payload)['actions'], 'title'));
        $this->assertMatchesRegularExpression('#^\[Traffic graph\]\(https://\S+\) \(too large to show in Teams\)$#', last(self::card($payload)['body'])['text']); // where it was
        $this->assertLessThanOrEqual(TeamsCard::LIMIT, TeamsCard::bytes($payload));

        // Too much text: cut from the end, and said so. Emoji count as they're sent.
        $payload = $build(implode("\n\n", array_fill(0, 400, str_repeat('⚠️ long ', 20))));
        $this->assertLessThanOrEqual(TeamsCard::LIMIT, TeamsCard::bytes($payload));
        $this->assertGreaterThan(20_000, TeamsCard::bytes($payload));
        $this->assertSame('Shortened to fit in Teams.', last(self::card($payload)['body'])['text']);
    }

    public function test_a_refused_card_falls_back_and_an_outage_is_retried(): void
    {
        $t = $this->transport('card');
        Http::fakeSequence(self::HOOK)->push('too large', 413)->push('', 202)->push('', 503);

        $sent = $this->send();
        $this->assertCount(2, $sent);
        $this->assertSame(['⚠️ [DOWN] core-sw-01 (10.20.0.2)'], array_column(self::card($sent[1])['body'], 'text'));
        $this->assertTrue($this->event->fresh()->delivered);

        $this->expectException(RequestException::class);
        (new DeliverAlertEmailJob($t->id, $this->event->id, false))->handle(app(SendAlert::class));
    }

    public function test_a_template_writes_the_card(): void
    {
        Http::fake();
        $this->transport('card', "Hello {{ device.name }}\n\n[Go]({{ device.url }})");

        $card = self::card($this->send()[0]);

        $this->assertSame('My core-sw-01', $card['body'][0]['items'][0]['text']);
        $this->assertSame('Hello core-sw-01', $card['body'][1]['text']);
        $this->assertSame("[Go](https://mm.example.test/devices/{$this->device->id})", $card['body'][2]['text']);
        $this->assertSame(['Device Overview'], array_column($card['actions'], 'title'));
    }

    public function test_an_alert_without_a_device_has_no_button(): void
    {
        $context = ['device' => null] + app(AlertContext::class)->sample(AlertCondition::AgentDown, false);
        foreach ([MessageFormat::Card, MessageFormat::Summary] as $format) {
            $message = new RenderedMessage('T', "Gone\n\n[Alerts](https://mm.example.test/alerts)", 'T');
            $card = self::card(app(TeamsCard::class)->build($format, $message, $context, false));
            $this->assertArrayNotHasKey('actions', $card);
            $this->assertSame('[Alerts](https://mm.example.test/alerts)', last($card['body'])['text']);
            $body = app(DiscordMessage::class)->build($format, $message, $context, false)->body;
            $this->assertArrayNotHasKey('components', $body);
            $this->assertStringEndsWith('[Alerts](https://mm.example.test/alerts)', $body['embeds'][0]['description']);
        }
    }

    public function test_the_api_takes_each_types_own_formats(): void
    {
        $this->actingAsUser();
        $make = ['name' => 'Teams', 'type' => 'teams', 'webhook_url' => 'https://93.184.216.34/hook'];
        $id = $this->postJson('/api/alert-transports', $make + ['format' => 'card'])->assertCreated()->assertJsonPath('data.format', 'card')->json('data.id');
        $this->postJson('/api/alert-transports', $make + ['format' => 'rich'])->assertJsonValidationErrors('format');
        $this->putJson("/api/alert-transports/{$id}", ['format' => 'short'])->assertJsonValidationErrors('format');
        $this->putJson("/api/alert-transports/{$id}", ['format' => 'summary'])->assertOk()->assertJsonPath('data.format', 'summary');
        // To email without saying a format: Teams' own doesn't come along.
        $this->putJson("/api/alert-transports/{$id}", ['type' => 'email', 'email' => 'a@example.test'])->assertOk()->assertJsonPath('data.format', null);
    }

    public function test_the_test_button_and_the_preview(): void
    {
        Http::fake();
        $this->actingAsUser();
        $t = $this->transport('card');

        $this->postJson("/api/alert-transports/{$t->id}/test")->assertOk();
        $this->assertStringStartsWith('[TEST] ⚠️ [DOWN]', Http::recorded()[0][0]->data()['text']);

        $data = $this->postJson('/api/alert-templates/preview', ['format' => 'card'])->assertOk()->json('data');
        $this->assertStringContainsString('Overview', $data['html']);
        $this->assertSame(2, substr_count($data['html'], 'src="data:image/png'));
        $this->assertGreaterThan(1000, $data['bytes']);
        $this->assertNull($this->postJson('/api/alert-templates/preview', ['format' => 'rich'])->json('data.bytes'));
    }

    public function test_the_preview_page_colours_every_kind_of_title(): void
    {
        foreach (['attention', 'warning', 'good'] as $style) {
            $card = TeamsCard::envelope('Title', [['type' => 'Container', 'style' => $style, 'items' => [['type' => 'TextBlock', 'text' => 'Title']]]])['attachments'][0]['content'];
            $html = view('mail.teams-preview', ['card' => $card])->render();
            $this->assertStringContainsString("<div class=\"head {$style}\">", $html);
            $this->assertMatchesRegularExpression("/^\\.{$style} \\{ background: /m", $html);
        }
    }

    public function test_small_pictures_fit_two_to_a_card(): void
    {
        $this->app->forgetInstance(SvgToPng::class);
        if (! app(SvgToPng::class)->available() || ! function_exists('imagecreate')) {
            $this->markTestSkipped('resvg or gd is not installed here.');
        }
        $context = app(AlertContext::class)->sample(null, false);
        $payload = app(TeamsCard::class)->build(MessageFormat::Card, new RenderedMessage('T', "![latency](graph:latency)\n\n![bandwidth](graph:bandwidth)", 'T'), $context, false);

        $this->assertCount(2, self::ofType(self::card($payload), 'Image'));
        $this->assertLessThan(20_000, TeamsCard::bytes($payload));
    }
}
