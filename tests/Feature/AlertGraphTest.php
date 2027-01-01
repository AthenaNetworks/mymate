<?php

namespace Tests\Feature;

use App\Actions\Alerts\Graphs\AlertGraphs;
use App\Actions\Alerts\Graphs\ChartSvg;
use App\Actions\Alerts\Graphs\SvgToPng;
use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\SendAlert;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Jobs\DeliverAlertEmailJob;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTemplate;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\Link;
use App\Models\NetworkInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class AlertGraphTest extends TestCase
{
    use RefreshDatabase;

    private Device $gateway;

    private Device $device;

    private AlertPolicy $policy;

    private AlertEvent $event;

    /** Stands in for resvg, which a test machine may not have. */
    private SvgToPng $drawer;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        RateLimiter::clear('alert-graphs');
        config(['app.url' => 'https://mm.example.test']);
        $this->drawer = new class extends SvgToPng
        {
            /** @var list<string> */
            public array $svgs = [];

            public bool $on = true;

            public function available(): bool
            {
                return $this->on;
            }

            public function __invoke(string $svg): ?string
            {
                $this->svgs[] = $svg;

                return "\x89PNG picture ".count($this->svgs);
            }
        };
        $this->app->instance(SvgToPng::class, $this->drawer);

        $this->gateway = Device::factory()->create(['name' => 'gw-01', 'status' => DeviceStatus::Up]);
        $this->device = Device::factory()->create(['name' => 'core <sw>', 'mgmt_ip' => '10.20.0.2', 'status' => DeviceStatus::Down, 'parent_device_id' => $this->gateway->id]);
        $this->policy = AlertPolicy::factory()->create();
        $this->event = AlertEvent::create([
            'alert_policy_id' => $this->policy->id, 'dedupe_key' => "device:{$this->device->id}", 'status' => 'firing',
            'message' => 'core is down.', 'delivered' => false, 'breach_started_at' => now()->subMinutes(5), 'fired_at' => now()->subMinutes(2),
        ]);
    }

    private function pings(Device $device): void
    {
        $rows = [];
        // One a minute, which is how often the poller saves them, and a second late now and then.
        for ($s = 5400, $i = 0; $s > 0; $s -= ++$i % 4 === 0 ? 61 : 60) {
            $down = $s <= 300;
            $rows[] = ['device_id' => $device->id, 'ts' => now()->subSeconds($s), 'rtt_ms' => $down ? null : 3 + ($s % 7) / 7, 'loss_pct' => $down ? 100 : 0];
        }
        DB::table('ping_samples')->insert($rows);
    }

    /** gw-01 ether2 to the device; the device's own port has no readings. */
    private function uplink(): NetworkInterface
    {
        $far = NetworkInterface::factory()->create(['device_id' => $this->gateway->id, 'name' => 'ether2']);
        $own = NetworkInterface::factory()->create(['device_id' => $this->device->id, 'name' => 'sfp1']);
        Link::create(['a_device_id' => $this->gateway->id, 'a_interface_id' => $far->id, 'b_device_id' => $this->device->id, 'b_interface_id' => $own->id]);
        $this->traffic($far, in: 40e6, out: 900e6);

        return $far;
    }

    private function traffic(NetworkInterface $if, float $in, float $out): void
    {
        $rows = [];
        for ($s = 3900; $s > 0; $s -= 15) {
            $rows[] = ['interface_id' => $if->id, 'ts' => now()->subSeconds($s), 'bps_in' => $in, 'bps_out' => $out];
        }
        DB::table('interface_samples')->insert($rows);
    }

    private function transport(string $format = 'rich', ?string $body = null): AlertTransport
    {
        $template = $body === null ? null : AlertTemplate::create(['name' => 'T'.AlertTemplate::count(), 'content' => ['versions' => ['general' => [
            'alert' => ['subject' => 's', 'body' => $body, 'short' => ''], 'recovery' => ['subject' => 's', 'body' => $body, 'short' => ''],
        ]]]]);
        $t = AlertTransport::factory()->email()->create(['format' => $format, 'alert_template_id' => $template?->id]);
        $this->policy->transports()->attach($t->id);

        return $t;
    }

    /** @return list<Email> */
    private function send(bool $recovery = false): array
    {
        $method = $recovery ? 'sendRecovery' : 'send';
        app(SendAlert::class)->{$method}($this->policy->fresh(), $this->event);

        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->values()->all();
    }

    public function test_a_rich_email_carries_its_graphs_inside_it(): void
    {
        $this->pings($this->device);
        $port = $this->uplink();
        $this->transport();

        $mail = $this->send()[0];
        $html = (string) $mail->getHtmlBody();

        $this->assertCount(2, $mail->getAttachments());
        foreach (['graph-1@mymate', 'graph-2@mymate'] as $i => $cid) {
            $this->assertStringContainsString("src=\"cid:{$cid}\"", $html);
            $this->assertSame($cid, $mail->getAttachments()[$i]->getContentId());
        }
        $raw = $mail->toString();
        $this->assertStringContainsString('multipart/related', $raw);
        $this->assertStringContainsString('Content-Disposition: inline', $raw);

        $this->assertStringContainsString("/devices/{$this->device->id}?tab=graphs&amp;from=", $html);
        $this->assertStringContainsString("/devices/{$this->gateway->id}/ports/{$port->id}?from=", $html);
        $this->assertStringContainsString('alt="Latency to core &lt;sw&gt; (10.20.0.2): usually about', $html);
        $this->assertStringContainsString('90% of its 1 Gbps capacity', $html);
        $this->assertStringNotContainsString('graph:latency', $html);

        $text = (string) $mail->getTextBody();
        $this->assertStringContainsString("Latency graph: https://mm.example.test/devices/{$this->device->id}?tab=graphs&from=", $text);
        $this->assertStringContainsString('Traffic graph: ', $text);
    }

    public function test_the_drawings_are_valid_and_say_what_they_show(): void
    {
        $this->pings($this->device);
        $this->uplink();
        $this->transport();
        $this->send();

        [$latency, $traffic] = $this->drawer->svgs;
        foreach ([$latency, $traffic] as $svg) {
            $this->assertNotFalse(simplexml_load_string($svg));
            $this->assertStringContainsString('down '.now()->subMinutes(5)->format('H:i'), $svg);
            $this->assertStringNotContainsString('NAN', strtoupper($svg));
        }
        $this->assertStringContainsString('core &lt;sw&gt;', $latency);
        // Read from the gateway's port, so what it sends out is what goes to the device.
        $this->assertStringContainsString('Upstream link · gw-01 ether2', $traffic);
        $this->assertStringContainsString('to device', $traffic);
        $this->assertStringContainsString('capacity 1 Gbps', $traffic);
    }

    public function test_a_plain_email_links_to_the_graphs_and_draws_nothing(): void
    {
        $this->pings($this->device);
        $this->transport('plain');

        $mail = $this->send()[0];

        $this->assertStringContainsString('Latency graph: https://', (string) $mail->getTextBody());
        $this->assertStringNotContainsString('Traffic graph', (string) $mail->getTextBody()); // no link, no graph
        $this->assertSame([], $this->drawer->svgs);
        $this->assertSame([], $mail->getAttachments());
    }

    public function test_a_short_message_leaves_graphs_out(): void
    {
        $this->pings($this->device);
        $t = $this->transport('short', 'x');
        $t->template->update(['content' => ['versions' => ['general' => ['alert' => ['subject' => 's', 'body' => 'b', 'short' => 'DOWN {% graph "latency" %} now']]]]]);

        $this->assertSame('DOWN now', $this->send()[0]->getTextBody());
    }

    public function test_without_resvg_or_over_the_limit_a_rich_email_links_instead(): void
    {
        $this->pings($this->device);
        $this->transport();
        $this->drawer->on = false;

        $mail = $this->send()[0];
        $this->assertSame([], $mail->getAttachments());
        $this->assertStringContainsString('>Latency graph</a>', (string) $mail->getHtmlBody());

        $this->drawer->on = true;
        config(['mymate.alert_graphs.per_minute' => 0]);
        $this->assertSame([], $this->send()[1]->getAttachments());
        config(['mymate.alert_graphs.per_minute' => 5]);
        $this->assertCount(1, $this->send()[2]->getAttachments());
    }

    public function test_a_device_with_no_readings_has_no_graphs(): void
    {
        $this->transport();

        $html = (string) $this->send()[0]->getHtmlBody();

        $this->assertStringNotContainsString('cid:', $html);
        $this->assertStringNotContainsString(' graph', strtolower($html)); // the Graphs tab's link is still there
    }

    public function test_one_alert_to_two_transports_draws_its_graphs_once(): void
    {
        $this->pings($this->device);
        $this->transport();
        $this->transport();

        $mails = $this->send();

        $this->assertCount(2, $mails);
        $this->assertCount(1, $this->drawer->svgs);
        $this->assertCount(1, $mails[1]->getAttachments());
    }

    public function test_the_tag_takes_a_window_and_refuses_what_it_does_not_know(): void
    {
        $this->pings($this->device);
        $this->transport('plain', '{% graph "latency" window: "3h" %}');
        $text = (string) $this->send()[0]->getTextBody();
        preg_match('/from=(\d+)&to=(\d+)/', $text, $m);
        $this->assertEqualsWithDelta(180 * 60 + 300, $m[2] - $m[1], 5);

        $this->actingAsUser();
        foreach (['{% graph "cpu" %}', '{% graph "latency" window: "soon" %}', '{% graph latency %}', '{% graph "latency" size: "2" %}'] as $body) {
            $this->postJson('/api/alert-templates', ['name' => 'X', 'content' => ['versions' => ['general' => ['alert' => ['subject' => 's', 'body' => $body]]]]])
                ->assertJsonValidationErrors(['content.versions.general.alert.body']);
        }
    }

    public function test_a_recovery_shades_the_outage_and_ends_it(): void
    {
        $this->pings($this->device);
        $this->transport('rich', '{% graph "latency" %}');
        $this->event->update(['status' => 'resolved', 'recovery_started_at' => now()->subMinutes(2), 'resolved_at' => now()]);

        $this->send(true);

        // 35 minutes across 504 units: 3 minutes of outage, not running on to the edge.
        preg_match('/<rect x="([\d.]+)" y="44" width="([\d.]+)"/', $this->drawer->svgs[0], $m);
        $this->assertEqualsWithDelta(504 * 3 / 35, (float) $m[2], 2);
        $this->assertLessThan(552 - 20, $m[1] + $m[2]);
    }

    public function test_link_and_port_alerts_graph_their_own_port_with_the_threshold(): void
    {
        $port = $this->uplink();
        $this->policy->update(['condition' => AlertCondition::HighUtil, 'params' => ['threshold' => 80]]);
        $this->transport('rich', '{{ link.name | default: interface.name }} {% graph "bandwidth" %}');

        $this->event->update(['dedupe_key' => 'link:'.Link::sole()->id]);
        $html = (string) $this->send()[0]->getHtmlBody();
        $this->assertStringContainsString('gw-01 to core &lt;sw&gt;', $html);
        $this->assertStringContainsString('alert at 800 Mbps', $this->drawer->svgs[0]);

        Cache::flush();
        $this->event->update(['dedupe_key' => "device:{$this->gateway->id}:iface:{$port->id}:low"]);
        $this->policy->update(['condition' => AlertCondition::LowThroughput, 'params' => ['threshold' => 5]]);
        $this->send();
        $this->assertStringContainsString('Traffic · gw-01 ether2', $this->drawer->svgs[1]);
        $this->assertStringContainsString('alert below 5 Mbps', $this->drawer->svgs[1]);
    }

    public function test_with_several_links_and_no_parent_there_is_no_upstream_to_guess(): void
    {
        $this->uplink();
        $other = Device::factory()->create();
        Link::create(['a_device_id' => $this->device->id, 'b_device_id' => $other->id]);
        $this->transport('plain', '{% graph "bandwidth" %}');
        $this->assertStringContainsString('Traffic graph', (string) $this->send()[0]->getTextBody()); // to its parent

        $this->device->update(['parent_device_id' => null]);
        $this->assertStringNotContainsString('Traffic graph', (string) $this->send()[1]->getTextBody());
    }

    /** The traffic graph's title in a fresh alert, or null without one. */
    private function trafficTitle(): ?string
    {
        Cache::flush();
        RateLimiter::clear('alert-graphs');
        $this->drawer->svgs = [];
        $this->send();

        return preg_match('/(?:Upstream link|Link|WAN port) · [^<]+/u', $this->drawer->svgs[0] ?? '', $m) ? $m[0] : null;
    }

    /** A port on the alert's router, with readings unless it carries nothing. */
    private function own(string $name, ?string $description, float $bps): NetworkInterface
    {
        $if = NetworkInterface::factory()->create(['device_id' => $this->device->id, 'name' => $name, 'description' => $description]);
        if ($bps > 0) {
            $this->traffic($if, in: $bps, out: $bps / 10);
        }

        return $if;
    }

    public function test_a_router_is_never_graphed_by_a_link_to_something_behind_it(): void
    {
        $this->device->update(['name' => 'rtr', 'device_type' => DeviceType::Router, 'parent_device_id' => null]);
        $printer = Device::factory()->create(['name' => 'printer', 'device_type' => DeviceType::Unknown, 'parent_device_id' => $this->device->id]);
        $lan = $this->own('ether3', null, 5e6);
        $link = Link::create(['a_device_id' => $this->device->id, 'a_interface_id' => $lan->id, 'b_device_id' => $printer->id]);
        $this->transport('rich', '{% graph "bandwidth" %}');
        $this->assertNull($this->trafficTitle());

        // Nor when nobody recorded which of the two is behind the other.
        $printer->update(['parent_device_id' => null]);
        $this->assertNull($this->trafficTitle());

        // The port labelled as its WAN: the busiest, and not one that only sounds like it.
        $this->own('ether1', 'wan', 20e6);
        $this->own('ether2', 'WAN2 - backup', 1e6);
        $this->own('ether4', 'wanted', 90e6);
        $this->own('ether5', 'wan3', 0);
        $this->assertSame('WAN port · rtr ether1', $this->trafficTitle());

        // A link that leads to the internet comes before a label.
        $isp = Device::factory()->create(['name' => 'isp', 'device_type' => DeviceType::Internet]);
        $up = Link::create(['a_device_id' => $printer->id, 'b_device_id' => $isp->id]);
        $this->assertSame('Upstream link · rtr ether3', $this->trafficTitle());
        $up->delete();
        $link->update(['b_device_id' => $isp->id]);
        $this->assertSame('Upstream link · rtr ether3', $this->trafficTitle());
    }

    public function test_of_two_links_to_the_parent_the_one_with_readings_is_graphed(): void
    {
        // As an import can leave it: older, on a port nothing polls.
        $stub = NetworkInterface::factory()->create(['device_id' => $this->gateway->id, 'name' => '-> core', 'if_index' => 1_000_000]);
        Link::create(['a_device_id' => $this->device->id, 'b_device_id' => $this->gateway->id, 'b_interface_id' => $stub->id]);
        $far = $this->uplink();
        $this->transport('rich', '{% graph "bandwidth" %}');
        $this->assertSame('Upstream link · gw-01 ether2', $this->trafficTitle());

        // With none on the parent's side, the device's own port.
        DB::table('interface_samples')->where('interface_id', $far->id)->delete();
        $this->traffic(NetworkInterface::where('name', 'sfp1')->sole(), in: 1e6, out: 1e6);
        $this->assertSame('Upstream link · core &lt;sw&gt; sfp1', $this->trafficTitle());
    }

    public function test_an_internet_device_is_graphed_by_the_router_port_below_it(): void
    {
        $this->uplink();
        $this->device->update(['device_type' => DeviceType::Internet, 'parent_device_id' => null]);
        $this->gateway->update(['parent_device_id' => $this->device->id]);
        $this->transport('rich', '{% graph "bandwidth" %}');
        $this->assertSame('Link · gw-01 ether2', $this->trafficTitle());
    }

    /** The parts of the latency line, as [x where it starts, x where it ends]. @return list<array{float, float}> */
    private function line(string $svg): array
    {
        $parts = [];
        foreach (ChartSvg::LOSS as $colour) {
            preg_match('/<path d="([^"]+)" fill="none" stroke="'.$colour.'" stroke-width="2"/', $svg, $d);
            preg_match_all('/M([\d.]+) [\d.]+L[\d.]+ [\d.]+L([\d.]+) /', $d[1] ?? '', $m, PREG_SET_ORDER);
            array_push($parts, ...array_map(fn ($p) => [(float) $p[1], (float) $p[2]], $m));
        }
        sort($parts);

        return $parts;
    }

    public function test_readings_once_a_minute_make_an_unbroken_line(): void
    {
        $this->pings($this->device);
        $this->transport('rich', '{% graph "latency" %} {% graph "latency" window: "10m" %} {% graph "latency" window: "1d" %}');

        $this->send();

        $this->assertCount(3, $this->drawer->svgs);
        foreach ($this->drawer->svgs as $svg) {
            $parts = $this->line($svg);
            $this->assertGreaterThan(5, count($parts));
            foreach (array_slice($parts, 1) as $i => $part) {
                $this->assertEqualsWithDelta($parts[$i][1], $part[0], 0.11, 'each part starts where the last one ended');
            }
        }
        // The line stops where the outage starts: no step has readings from both sides.
        preg_match('/<path d="M([\d.]+) 44V188"/', $this->drawer->svgs[0], $mark);
        $parts = $this->line($this->drawer->svgs[0]);
        $this->assertEqualsWithDelta((float) $mark[1], end($parts)[1], 0.11);
    }

    public function test_a_device_that_keeps_dropping_out_shows_its_lost_pings(): void
    {
        $rows = [];
        for ($s = 3900, $i = 0; $s > 0; $s -= 60, $i++) {
            $lost = $i % 20 >= 13; // seven minutes in every twenty
            $rows[] = ['device_id' => $this->device->id, 'ts' => now()->subSeconds($s), 'rtt_ms' => $lost ? null : 50, 'loss_pct' => $lost ? 100 : 0, 'jitter_ms' => $lost ? null : 20];
        }
        DB::table('ping_samples')->insert($rows);
        $this->transport('rich', '{% graph "latency" %}');

        $html = (string) $this->send()[0]->getHtmlBody();
        $svg = $this->drawer->svgs[0];

        $this->assertStringContainsString('fill="#fda4af" fill-opacity="0.35"', $svg); // shaded top to bottom
        $this->assertStringContainsString('stroke-dasharray="1.5 3"', $svg); // and the line picked up after
        $this->assertStringContainsString('no reply', $svg);
        $this->assertMatchesRegularExpression('/with [23]\d% packet loss before the alert/', $html);
        // The smoke is each reading's own spread: 40 to 60 of a 60 ms axis.
        $this->assertStringContainsString('V44.0H', $svg);
        $this->assertStringContainsString('V92.0H', $svg);
    }

    public function test_a_long_title_fits(): void
    {
        $this->pings($this->device);
        $this->device->update(['name' => 'edge-router-10.20.77-Northern Distribution Yard']);
        $this->transport('rich', '{% graph "latency" %}');

        $this->send();

        $this->assertStringContainsString('Northern Distribution Yard (10.20.0.2)<', $this->drawer->svgs[0]);
    }

    public function test_a_very_long_polling_interval_still_leaves_a_graph(): void
    {
        config(['mymate.ping.history_interval' => 999999]);
        $this->pings($this->device);
        $this->transport('rich', '{% graph "latency" %}');

        $this->send();

        // The median line: 65 minutes in 10 steps, less the one that's all outage.
        $this->assertGreaterThanOrEqual(9, substr_count($this->drawer->svgs[0], 'L'));
    }

    public function test_the_preview_shows_sample_graphs_inside_the_html(): void
    {
        config(['mymate.ping.interval' => 999999, 'mymate.poll.interval' => 999999]); // polling off
        $this->actingAsUser();

        $data = $this->postJson('/api/alert-templates/preview', ['format' => 'rich'])->assertOk()
            ->assertJsonPath('data.graphs_available', true)->assertJsonPath('data.errors', [])->json('data');

        $this->assertSame(2, substr_count($data['html'], 'src="data:image/png;base64,'));
        $this->assertStringNotContainsString('cid:', $data['html']);
        $this->assertMatchesRegularExpression('/traffic peaked at (8|9)\d\d Mbps/', $data['html']); // the run-up shows
        $this->assertStringContainsString('/devices/0?tab=graphs', $data['text']);
    }

    public function test_formatted_emails_are_queued_and_a_mail_failure_is_retried(): void
    {
        Queue::fake();
        $t = $this->transport();
        app(SendAlert::class)->send($this->policy->fresh(), $this->event);
        Queue::assertPushedOn('poll', DeliverAlertEmailJob::class);
        $this->assertFalse($this->event->fresh()->delivered);

        Mail::shouldReceive('mailer')->andThrow(new \RuntimeException('smtp down'));
        $job = new DeliverAlertEmailJob($t->id, $this->event->id, false);
        try {
            $job->handle(app(SendAlert::class));
            $this->fail('the failure has to reach the queue, so it retries');
        } catch (\RuntimeException) {
        }
        $this->assertFalse($this->event->fresh()->delivered);
        $this->assertSame([15, 60, 300], $job->backoff());

        // A "down" still being retried when the device is back isn't sent any more.
        $this->event->update(['status' => 'resolved']);
        $late = (new DeliverAlertEmailJob($t->id, $this->event->id, false))->withFakeQueueInteractions();
        $late->job->attempts = 2;
        $late->handle(app(SendAlert::class));
        $this->assertFalse($this->event->fresh()->delivered);
    }

    public function test_odd_readings_still_draw(): void
    {
        $chart = new ChartSvg(1_800_000_000, 1_800_003_600, 1_800_003_000, null, 'Asia/Kathmandu', 'down 10:00');
        $flat = ['t' => 1_800_000_000, 'min' => 0.0, 'p10' => 0.0, 'p50' => 0.0, 'p90' => 0.0, 'max' => 0.0, 'loss' => 0.0];
        foreach ([$chart->latency('x', [$flat], 60), $chart->traffic("a\x00b & \xFF", [['t' => 1_800_000_000, 'in' => 0.0, 'out' => null]], 60, ['in', 'out'])] as $svg) {
            $this->assertNotFalse(simplexml_load_string($svg));
            $this->assertStringNotContainsString('INF', strtoupper($svg));
        }
    }

    public function test_resvg_draws_a_png(): void
    {
        $png = new SvgToPng;
        if (! $png->available()) {
            $this->markTestSkipped('resvg is not installed here.');
        }
        $chart = new ChartSvg(1_800_000_000, 1_800_003_600, 1_800_003_000, null, 'UTC', 'down');
        $out = $png($chart->traffic('Traffic', [['t' => 1_800_000_000, 'in' => 1e6, 'out' => 2e6], ['t' => 1_800_000_060, 'in' => 2e6, 'out' => 2e6]], 60, ['in', 'out']));

        $this->assertSame([1120, 432], array_slice(getimagesizefromstring((string) $out), 0, 2));
        $this->assertNull($png('not svg'));
    }

    public function test_numbers_keep_their_zeros(): void
    {
        $this->assertSame(['800 Mbps', '1 Gbps', '250 M', '1.25 Gbps', '0 bps'], [
            ChartSvg::bps(800e6), ChartSvg::bps(1e9), ChartSvg::bps(250e6, short: true), ChartSvg::bps(1.25e9), ChartSvg::bps(0),
        ]);
        $this->assertSame(['3.2', '10', '12.5', '140'], array_map(ChartSvg::num(...), [3.2, 10.0, 12.5, 140.2]));
    }

    public function test_strip_and_place_only_touch_our_placeholders(): void
    {
        $md = '![logo](https://x.example/a.png) ![latency](graph:latency) ![x](graph:other)';

        $this->assertSame('![logo](https://x.example/a.png)  ![x](graph:other)', AlertGraphs::strip($md));
        $this->assertNotNull(app(AlertContext::class)->sample(null, false)['alert']['started_at']);
    }
}
