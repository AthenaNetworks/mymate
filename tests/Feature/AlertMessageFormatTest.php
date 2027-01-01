<?php

namespace Tests\Feature;

use App\Actions\Alerts\EvaluateAlerts;
use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\Messages\BuiltinTemplate;
use App\Actions\Alerts\Messages\CardMarkdown;
use App\Actions\Alerts\Messages\DiscordMarkdown;
use App\Actions\Alerts\Messages\MarkdownOutput;
use App\Actions\Alerts\Messages\MarkdownSafe;
use App\Actions\Alerts\Messages\RecoveryProgress;
use App\Actions\Alerts\Messages\TemplateContent;
use App\Actions\Alerts\Messages\TemplateRenderer;
use App\Actions\Alerts\SendAlert;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Models\Agent;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTemplate;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\DiscoveryCandidate;
use App\Models\Link;
use App\Models\Map;
use App\Models\NetworkInterface;
use App\Models\Probe;
use App\Models\Site;
use App\Support\AlertMessageSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

class AlertMessageFormatTest extends TestCase
{
    use RefreshDatabase;

    private Device $device;

    private AlertPolicy $policy;

    private AlertEvent $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://mm.example.test']);
        Carbon::setTestNow('2026-12-21 14:16:00');

        $site = Site::factory()->create(['name' => 'North Yard']);
        $gw = Device::factory()->create(['name' => 'gw-01', 'mgmt_ip' => '10.20.0.1', 'status' => DeviceStatus::Up]);
        $this->device = Device::factory()->create([
            'name' => 'core-sw-01', 'mgmt_ip' => '10.20.0.2', 'status' => DeviceStatus::Down,
            'site_id' => $site->id, 'parent_device_id' => $gw->id,
        ]);
        foreach (['ap-01', 'ap-02', 'ap-03'] as $i => $name) {
            Device::factory()->create([
                'name' => $name, 'mgmt_ip' => '10.20.0.2'.($i + 1), 'parent_device_id' => $this->device->id,
                'status' => $i === 2 ? DeviceStatus::Up : DeviceStatus::Down,
            ]);
        }
        $this->policy = AlertPolicy::factory()->create(['name' => 'Core down']);
        $this->event = AlertEvent::create([
            'alert_policy_id' => $this->policy->id, 'dedupe_key' => "device:{$this->device->id}", 'status' => 'firing',
            'message' => 'core-sw-01 (10.20.0.2) is down.', 'delivered' => false,
            'breach_started_at' => now()->subMinutes(14), 'fired_at' => now()->subMinutes(11),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $attrs */
    private function transport(?string $format, array $attrs = []): AlertTransport
    {
        $t = AlertTransport::factory()->email()->create(['config' => ['email' => 'noc@example.test'], 'format' => $format] + $attrs);
        $this->policy->transports()->attach($t->id);

        return $t;
    }

    /** @return list<Email> */
    private function sent(): array
    {
        return app('mailer')->getSymfonyTransport()->messages()->map(fn ($m) => $m->getOriginalMessage())->values()->all();
    }

    private function fire(): Email
    {
        app(SendAlert::class)->send($this->policy->fresh(), $this->event);
        $sent = $this->sent();
        $this->assertCount(1, $sent);

        return $sent[0];
    }

    public function test_a_transport_without_a_format_still_sends_the_one_line_email(): void
    {
        $this->transport(null);

        $mail = $this->fire();

        $this->assertSame('My Mate alert', $mail->getSubject());
        $this->assertSame('core-sw-01 (10.20.0.2) is down. (sustained 3 min)', $mail->getTextBody());
        $this->assertNull($mail->getHtmlBody());
        $this->assertTrue($this->event->fresh()->delivered);
    }

    public function test_rich_sends_html_and_text_from_the_built_in_template(): void
    {
        $this->transport('rich');

        $mail = $this->fire();

        $this->assertSame('⚠️ [DOWN] [+3] core-sw-01 (10.20.0.2) - 3 dependent devices suppressed', $mail->getSubject());
        $html = (string) $mail->getHtmlBody();
        $this->assertStringContainsString('core-sw-01 (10.20.0.2) is down.', $html);
        $this->assertStringContainsString('href="https://mm.example.test/devices/'.$this->device->id.'"', $html);
        $this->assertStringContainsString('North Yard', $html);
        $this->assertMatchesRegularExpression('#<a[^>]+href="https://mm\.example\.test/devices/'.$this->device->parent_device_id.'"[^>]*>gw-01 \(10\.20\.0\.1\)</a>, up#', $html);
        $this->assertStringContainsString('Alert Policy: Core down', $html);
        $this->assertSame(1, substr_count($html, 'https://mm.example.test/alerts')); // only the one at the bottom
        $this->assertStringContainsString('3 dependent devices suppressed', $html);
        $this->assertStringContainsString('#dc2626', $html); // the red bar of a firing alert

        $text = (string) $mail->getTextBody();
        $this->assertStringContainsString('- Overview: https://mm.example.test/devices/'.$this->device->id.' · Events: ', $text);
        $this->assertStringContainsString('- ap-01 (10.20.0.21) · down', $text);
        $this->assertStringContainsString('- ap-03 (10.20.0.23)', $text);
        $this->assertStringNotContainsString('<', $text);
        $this->assertTrue($this->event->fresh()->delivered);
    }

    public function test_plain_sends_text_only(): void
    {
        $this->transport('plain');

        $mail = $this->fire();

        $this->assertSame('⚠️ [DOWN] [+3] core-sw-01 (10.20.0.2) - 3 dependent devices suppressed', $mail->getSubject());
        $this->assertNull($mail->getHtmlBody());
        $this->assertStringContainsString('- Down since 14:02 UTC, 21 Dec (14 min).', (string) $mail->getTextBody());
        $this->assertStringContainsString('Sent by My Mate', (string) $mail->getTextBody());
    }

    public function test_short_sends_one_cut_line_and_can_leave_the_subject_empty(): void
    {
        $this->device->update(['name' => str_repeat('very-long-name-', 12)]);
        $this->transport('short', ['message_options' => ['short_max_length' => 80, 'empty_subject' => true]]);

        $mail = $this->fire();

        $this->assertSame('', (string) $mail->getSubject());
        $text = (string) $mail->getTextBody();
        $this->assertSame(80, mb_strlen($text));
        $this->assertStringStartsWith('DOWN very-long-name-', $text);
        $this->assertStringEndsWith('...', $text);
    }

    public function test_the_short_line_fits_an_sms(): void
    {
        $this->transport('short');

        $text = (string) $this->fire()->getTextBody();

        $this->assertSame('DOWN core-sw-01 (10.20.0.2) North Yard 14:02 +3 deps', $text);
    }

    public function test_recovery_uses_the_recovery_template_and_the_real_outage_length(): void
    {
        $this->transport('rich');
        $this->device->update(['status' => DeviceStatus::Up]);
        $this->event->update(['status' => 'resolved', 'recovery_started_at' => now()->subMinutes(2), 'resolved_at' => now()]);

        app(SendAlert::class)->sendRecovery($this->policy->fresh(), $this->event->fresh());
        $mail = $this->sent()[0];

        $this->assertStringStartsWith("core-sw-01 (10.20.0.2) is back up.\n\n- The original alert was: {$this->event->message}", ltrim((string) $mail->getTextBody()));
        $this->assertSame('✅ [UP] [+1/3] core-sw-01 (10.20.0.2), 12 min - 1 of 3 dependents back up', $mail->getSubject());
        $this->assertStringContainsString('#16a34a', (string) $mail->getHtmlBody());
        $this->assertStringContainsString('The device was down for 12 minutes from 14:02 to 14:14 UTC.', (string) $mail->getTextBody());
        $this->assertStringContainsString('1 of 3 dependents back up', (string) $mail->getTextBody());
    }

    public function test_a_transport_uses_its_template_and_the_version_for_the_alert_kind(): void
    {
        $template = AlertTemplate::create(['name' => 'Ops', 'content' => ['versions' => [
            'general' => ['alert' => ['subject' => 'general {{ device.name }}', 'body' => 'x', 'short' => ''], 'recovery' => ['subject' => 'r', 'body' => 'r', 'short' => '']],
            'device_down' => ['alert' => ['subject' => '{{ device.name }} went away', 'body' => 'Kind: {{ alert.kind_label }}', 'short' => ''], 'recovery' => ['subject' => 'r', 'body' => 'r', 'short' => '']],
        ]]]);
        $this->transport('plain', ['alert_template_id' => $template->id]);

        $mail = $this->fire();

        $this->assertSame('core-sw-01 went away', $mail->getSubject());
        $this->assertStringStartsWith('Kind: Device down', (string) $mail->getTextBody());
    }

    public function test_a_broken_template_falls_back_to_the_built_in_one_and_still_delivers(): void
    {
        $template = AlertTemplate::create(['name' => 'Broken', 'content' => ['versions' => [
            'general' => ['alert' => ['subject' => '{% if %}', 'body' => '', 'short' => ''], 'recovery' => ['subject' => '', 'body' => '', 'short' => '']],
        ]]]);
        $this->transport('plain', ['alert_template_id' => $template->id]);

        $mail = $this->fire();

        $this->assertSame('⚠️ [DOWN] [+3] core-sw-01 (10.20.0.2) - 3 dependent devices suppressed', $mail->getSubject());
        $this->assertTrue($this->event->fresh()->delivered);
    }

    public function test_a_runaway_loop_is_stopped_and_falls_back(): void
    {
        $template = AlertTemplate::create(['name' => 'Loop', 'content' => ['versions' => [
            'general' => ['alert' => ['subject' => 'loop', 'body' => '{% for a in (1..100000) %}{% for b in (1..100000) %}x{% endfor %}{% endfor %}', 'short' => ''], 'recovery' => ['subject' => '', 'body' => '', 'short' => '']],
        ]]]);
        $this->transport('plain', ['alert_template_id' => $template->id]);

        $mail = $this->fire();

        $this->assertSame('⚠️ [DOWN] [+3] core-sw-01 (10.20.0.2) - 3 dependent devices suppressed', $mail->getSubject());
    }

    public function test_names_from_the_network_cannot_inject_markdown_or_html(): void
    {
        $this->device->update(['name' => '**evil** [click](https://bad.example) <img src=x>']);
        $this->event->update(['message' => '**evil** [click](https://bad.example) <img src=x> is down.']);
        $this->transport('rich');

        $mail = $this->fire();
        $html = (string) $mail->getHtmlBody();

        $this->assertStringNotContainsString('https://bad.example"', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('<strong>evil', $html);
        $this->assertStringContainsString('**evil** [click](https://bad.example)', (string) $mail->getTextBody());
        // The subject is plain text: written as is.
        $this->assertSame('⚠️ [DOWN] [+3] **evil** [click](https://bad.example) <img src=x> (10.20.0.2) - 3 dependent devices suppressed', $mail->getSubject());
    }

    public function test_escaped_values_can_still_be_compared_and_put_in_code(): void
    {
        $template = AlertTemplate::create(['name' => 'Ops', 'content' => ['versions' => ['general' => [
            'alert' => ['subject' => 's', 'body' => '{% if alert.kind == "device_down" %}`{{ device.ip }}` `{{ device.name }}`{% endif %}', 'short' => ''],
        ]]]]);
        $this->transport('rich', ['alert_template_id' => $template->id]);

        $html = (string) $this->fire()->getHtmlBody();

        $this->assertStringContainsString('<code>10.20.0.2</code> <code>core-sw-01</code>', $html);
    }

    public function test_network_text_cannot_start_a_block_or_become_a_link(): void
    {
        foreach (["x\n# big", '- item', '1. one', 'www.bad.example', 'https://bad.example', 'a@bad.example', '&lt;b&gt;', '_x_', '---'] as $text) {
            $safe = MarkdownSafe::text($text);
            $html = MarkdownOutput::html($safe);
            $this->assertMatchesRegularExpression('/^<p>[^<]*<\/p>$/', $html, $text);
            $this->assertSame(str_replace("\n", ' ', $text), html_entity_decode(strip_tags($html)), $text);
        }
    }

    public function test_an_empty_recovery_uses_the_built_in_one(): void
    {
        $template = AlertTemplate::create(['name' => 'Half', 'content' => ['versions' => [
            'general' => ['alert' => ['subject' => 's', 'body' => 'b', 'short' => ''], 'recovery' => ['subject' => '', 'body' => '', 'short' => '']],
        ]]]);
        $this->transport('plain', ['alert_template_id' => $template->id]);

        app(SendAlert::class)->sendRecovery($this->policy->fresh(), $this->event);

        $this->assertStringStartsWith('✅ [UP] [+1/3] core-sw-01', (string) $this->sent()[0]->getSubject());
    }

    public function test_html_and_script_links_in_a_template_are_not_passed_through(): void
    {
        $html = MarkdownOutput::html("<script>alert(1)</script>\n\n[x](javascript:alert(1))");

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('javascript:', $html);
    }

    public function test_times_are_written_in_the_message_time_zone(): void
    {
        app(AlertMessageSettings::class)->save('Australia/Brisbane');
        $this->transport('plain');

        $text = (string) $this->fire()->getTextBody();

        $this->assertStringContainsString('Down since 00:02 AEST, 22 Dec', $text);
    }

    public function test_the_device_maps_are_linked_by_their_slugged_path(): void
    {
        $map = Map::factory()->create(['name' => 'Café North!']);
        DB::table('device_map_positions')->insert(['device_id' => $this->device->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        $this->transport('plain');

        $text = (string) $this->fire()->getTextBody();

        $this->assertStringContainsString("Café North!: https://mm.example.test/maps/{$map->id}-cafe-north", $text);
    }

    public function test_dependents_survive_a_parent_cycle(): void
    {
        $child = Device::where('name', 'ap-01')->first();
        $this->device->parent()->associate($child)->save(); // core -> ap-01 -> core

        $context = app(AlertContext::class)->forEvent($this->policy, $this->event, false);

        $this->assertSame(3, $context['dependents_count']);
    }

    public function test_paused_dependents_are_left_out_but_the_devices_behind_them_are_not(): void
    {
        $paused = Device::where('name', 'ap-01')->first();
        $paused->update(['monitored' => false]); // it last read down
        Device::factory()->create(['name' => 'cam-01', 'parent_device_id' => $paused->id, 'status' => DeviceStatus::Down]);

        $context = app(AlertContext::class)->forEvent($this->policy, $this->event, false);

        $this->assertSame(['ap-02', 'ap-03', 'cam-01'], array_column($context['dependents'], 'name'));
        $this->assertSame([3, 2, 1], [$context['dependents_count'], $context['dependents_down'], $context['dependents_up']]);

        // A demo install's devices are unmonitored on purpose and still count.
        config(['mymate.demo.enabled' => true]);
        $this->assertSame(4, app(AlertContext::class)->forEvent($this->policy, $this->event, false)['dependents_count']);
    }

    public function test_dependents_held_back_through_map_links_are_listed_when_the_policy_uses_links(): void
    {
        $internet = Device::factory()->create(['device_type' => DeviceType::Internet, 'status' => DeviceStatus::Up]);
        $router = Device::factory()->create(['name' => 'r1', 'device_type' => DeviceType::Router, 'status' => DeviceStatus::Down]);
        $other = Device::factory()->create(['name' => 'r2', 'device_type' => DeviceType::Router, 'status' => DeviceStatus::Up]);
        $switch = Device::factory()->create(['name' => 'sw', 'device_type' => DeviceType::Switch, 'status' => DeviceStatus::Down]);
        $ap = Device::factory()->create(['name' => 'ap', 'device_type' => DeviceType::Unknown, 'status' => DeviceStatus::Down]);
        $twoWays = Device::factory()->create(['name' => 'two-ways', 'device_type' => DeviceType::Switch, 'status' => DeviceStatus::Down]);
        $child = Device::factory()->create(['name' => 'child', 'parent_device_id' => $ap->id, 'status' => DeviceStatus::Down]);
        foreach ([[$router, $internet], [$other, $internet], [$switch, $router], [$ap, $switch], [$twoWays, $router], [$twoWays, $other]] as [$a, $b]) {
            Link::create(['a_device_id' => $a->id, 'b_device_id' => $b->id]);
        }
        $this->event->update(['dedupe_key' => "device:{$router->id}"]);
        $names = fn (bool $recovery = false) => collect(app(AlertContext::class)->forEvent($this->policy, $this->event, $recovery)['dependents'])->pluck('name')->all();

        $this->assertSame([], $names(), 'no parents set, and links are off by default');

        $this->policy->update(['params' => ['use_links' => true]]);
        // Not two-ways: it still has r2, so its outage alerts on its own.
        $this->assertSame(['ap', 'child', 'sw'], $names());

        // With r2 down as well, nothing is left above it.
        $other->update(['status' => DeviceStatus::Down]);
        $this->assertSame(['ap', 'child', 'sw', 'two-ways'], $names());

        // Paused, r2's last "down" says nothing about the way up through it.
        $other->update(['monitored' => false]);
        $this->assertSame(['ap', 'child', 'sw'], $names());
        $other->update(['monitored' => true]);
        $other->update(['status' => DeviceStatus::Down]);

        // The recovery lists the same devices, though the router is up again by then.
        $router->update(['status' => DeviceStatus::Up]);
        $this->assertSame(['ap', 'child', 'sw', 'two-ways'], $names(true));

        $this->policy->update(['params' => ['use_links' => true, 'suppress_dependent' => false]]);
        $this->assertSame([], $names());
    }

    public function test_with_links_on_a_plain_parent_chain_lists_the_same_dependents(): void
    {
        $before = app(AlertContext::class)->forEvent($this->policy, $this->event, false);
        $this->policy->update(['params' => ['use_links' => true]]);
        $after = app(AlertContext::class)->forEvent($this->policy, $this->event, false);

        $this->assertSame(3, $before['dependents_count']);
        $this->assertSame($before['dependents'], $after['dependents']);
    }

    public function test_alerts_without_a_device_use_their_message(): void
    {
        $this->event->update(['dedupe_key' => 'agent:4', 'message' => 'Agent north stopped reporting.']);
        $this->transport('plain');

        $mail = $this->fire();

        $this->assertSame('⚠️ [DOWN] Agent north stopped reporting.', $mail->getSubject());
        $this->assertStringContainsString('Alert Policy: Core down', (string) $mail->getTextBody());
    }

    /** The built-in subject and text message for an alert and then its recovery, 14 minutes later. */
    private function wording(AlertCondition $condition, string $key, string $message): array
    {
        $this->policy->update(['condition' => $condition]);
        $this->event->update(['dedupe_key' => $key, 'message' => $message, 'recovery_started_at' => now(), 'resolved_at' => now()]);
        $out = [];
        foreach ([false, true] as $recovery) {
            $context = app(AlertContext::class)->forEvent($this->policy->fresh(), $this->event->fresh(), $recovery);
            $rendered = app(TemplateRenderer::class)->render(null, $condition->value, $recovery, $context);
            array_push($out, $rendered->subject, $rendered->short);
        }

        return $out;
    }

    public function test_a_recovery_keeps_the_kind_and_the_emoji_says_it_is_over(): void
    {
        $this->assertSame([
            '⚠️ [POLLING FAILED] core-sw-01 (10.20.0.2)', 'POLLING FAILED core-sw-01 (10.20.0.2) North Yard 14:02',
            '✅ [POLLING] core-sw-01 (10.20.0.2), 14 min', 'RESOLVED POLL core-sw-01 (10.20.0.2) after 14 min',
        ], $this->wording(AlertCondition::PollFailed, "device:{$this->device->id}:poll", 'Polling has stopped working on core-sw-01.'));

        // A device's own recovery needs no kind in a text message.
        $this->assertSame('RESOLVED core-sw-01 (10.20.0.2) after 14 min',
            $this->wording(AlertCondition::DeviceDown, "device:{$this->device->id}", 'core-sw-01 (10.20.0.2) is down.')[3]);
    }

    public function test_an_update_and_a_late_down_say_so(): void
    {
        $words = fn (bool $recovery, ?RecoveryProgress $p = null) => array_values(array_intersect_key(
            app(AlertContext::class)->forEvent($this->policy, $this->event, $recovery, $p)['alert'],
            array_flip(['emoji', 'state', 'label', 'label_short']),
        ));

        $this->assertSame(['🔄', 'UPDATE', 'UP', 'UP'], $words(true, new RecoveryProgress([1, 2], [1], updates: true)));
        $this->assertSame(['✅', 'RESOLVED', 'UP', 'UP'], $words(true, new RecoveryProgress([1, 2], [1, 2], updates: true)));
        $this->event->still_down = true;
        $this->assertSame(['⚠️', 'ALERT', 'STILL DOWN', 'DOWN'], $words(false));
    }

    public function test_a_recovery_says_how_things_are_now(): void
    {
        $id = $this->device->id;
        $this->device->update(['status' => DeviceStatus::Up]);
        $port = NetworkInterface::factory()->create(['device_id' => $id, 'name' => 'ether2', 'oper_status' => 'up']);
        $probe = Probe::factory()->create(['device_id' => $id, 'name' => 'Web check', 'status' => DeviceStatus::Up]);
        $who = 'core-sw-01 (10.20.0.2)';
        $agent = Agent::factory()->create(['name' => 'north', 'last_seen_at' => now()]);

        foreach ([
            [AlertCondition::DeviceDown, '', 'x', "{$who} is back up."],
            [AlertCondition::HighMetric, ':metric:cpu', "High CPU 95% on {$who}.", "CPU on {$who} is back below the limit."],
            [AlertCondition::PollFailed, ':poll', 'x', "Polling is working again on {$who}."],
            [AlertCondition::BackupFailed, ':backup', 'x', "The config backup on {$who} is no longer failing."],
            [AlertCondition::UpgradeFailed, ':upgrade:1', 'x', "The upgrade on {$who} is no longer marked as failed."],
            [AlertCondition::ProbeDown, ":probe:{$probe->id}", 'x', "Web check on {$who} is working again."],
            [AlertCondition::ProbeSlow, ":probe:{$probe->id}:slow", 'x', "Web check on {$who} is back to a normal speed."],
            [AlertCondition::InterfaceDown, ":iface:{$port->id}", 'x', "ether2 on {$who} is back up."],
            [AlertCondition::OpticalPower, ":iface:{$port->id}:optical:rx", 'x', "Optical Rx power on ether2 of {$who} is back within the limit."],
            [AlertCondition::LowThroughput, ":iface:{$port->id}:low", 'x', "Traffic on ether2 of {$who} is back above the minimum."],
            [AlertCondition::SyslogMatch, ':syslog', 'x', "No more matching syslog messages from {$who}."],
            // The port or probe is gone: nothing can be said to be back.
            [AlertCondition::InterfaceDown, ':iface:999999', 'x', 'This alert is closed.'],
            [AlertCondition::ProbeDown, ':probe:999999', 'x', 'This alert is closed.'],
        ] as [$condition, $key, $message, $says]) {
            $this->assertSame($says, $this->resolvedMessage($condition, "device:{$id}{$key}", $message));
        }
        foreach ([
            [AlertCondition::HighUtil, 'link:1', 'High utilisation 95% on link a <-> b.', 'Utilisation on a <-> b is back below the limit.'],
            [AlertCondition::LowThroughput, 'link:1', 'Low throughput 1 Mbps on link a <-> b.', 'Traffic on a <-> b is back above the minimum.'],
            [AlertCondition::AgentDown, "agent:{$agent->id}", 'Agent "north" is offline. 0 devices behind it can\'t be polled.', 'Agent north is back online.'],
            [AlertCondition::NewDiscovery, 'candidate:1', 'New device discovered: ap-07 (10.0.0.9).', 'ap-07 (10.0.0.9) is no longer waiting for review.'],
        ] as [$condition, $key, $message, $says]) {
            $this->assertSame($says, $this->resolvedMessage($condition, $key, $message));
        }

        // Still wrong: the alert ended for another reason, such as its device leaving the policy.
        $this->device->update(['status' => DeviceStatus::Down]);
        $port->update(['oper_status' => 'down']);
        $agent->update(['last_seen_at' => now()->subDay()]);
        $probe->forceFill(['status' => DeviceStatus::Down])->save();
        foreach ([
            [AlertCondition::DeviceDown, "device:{$id}"], [AlertCondition::InterfaceDown, "device:{$id}:iface:{$port->id}"],
            [AlertCondition::PollFailed, "device:{$id}:poll"], [AlertCondition::HighMetric, "device:{$id}:metric:cpu"],
            [AlertCondition::ProbeDown, "device:{$id}:probe:{$probe->id}"], [AlertCondition::AgentDown, "agent:{$agent->id}"],
        ] as [$condition, $key]) {
            $this->assertSame('This alert is closed.', $this->resolvedMessage($condition, $key, 'Agent "north" is offline.'));
        }
    }

    private function resolvedMessage(AlertCondition $condition, string $key, string $message): ?string
    {
        $this->policy->update(['condition' => $condition]);
        $this->event->update(['dedupe_key' => $key, 'message' => $message, 'recovery_started_at' => now(), 'resolved_at' => now()]);
        $this->assertNull(app(AlertContext::class)->forEvent($this->policy->fresh(), $this->event->fresh(), false)['alert']['resolved_message']);

        return app(AlertContext::class)->forEvent($this->policy->fresh(), $this->event->fresh(), true)['alert']['resolved_message'];
    }

    public function test_an_unformatted_recovery_says_so_too_but_programs_keep_the_old_text(): void
    {
        Http::fake();
        $this->device->update(['status' => DeviceStatus::Up]);
        $ids = [];
        foreach (['slack', 'webhook'] as $type) {
            $ids[] = AlertTransport::create(['name' => $type, 'type' => $type, 'enabled' => true, 'config' => ['webhook_url' => "https://93.184.216.34/{$type}"]])->id;
        }
        $this->policy->transports()->sync($ids);
        $this->event->update(['status' => 'resolved', 'recovery_started_at' => now()->subMinutes(2), 'resolved_at' => now()]);
        app(SendAlert::class)->sendRecovery($this->policy->fresh(), $this->event->fresh());
        $text = collect(Http::recorded())->mapWithKeys(fn ($r) => [basename($r[0]->url()) => $r[0]['text']]);

        $was = $this->event->fresh()->message;
        $this->assertSame("✅ core-sw-01 (10.20.0.2) is back up (down 12 min). The original alert was: {$was}", $text['slack']);
        $this->assertSame("✅ Resolved after 12 min: {$was}", $text['webhook']);
    }

    public function test_the_state_and_labels_are_variables(): void
    {
        $words = fn (bool $recovery) => array_intersect_key(
            app(AlertContext::class)->sample(AlertCondition::HighUtil, $recovery)['alert'],
            array_flip(['emoji', 'state', 'label', 'label_short']),
        );

        $this->assertEquals(['emoji' => '⚠️', 'state' => 'ALERT', 'label' => 'HIGH UTILISATION', 'label_short' => 'UTIL'], $words(false));
        $this->assertEquals(['emoji' => '✅', 'state' => 'RESOLVED', 'label' => 'UTILISATION', 'label_short' => 'UTIL'], $words(true));
    }

    public function test_subjects_name_the_port_probe_or_metric(): void
    {
        $id = $this->device->id;
        $port = NetworkInterface::factory()->create(['device_id' => $id, 'name' => 'ether2']);
        $probe = Probe::factory()->create(['device_id' => $id, 'name' => 'Web check']);
        $who = 'core-sw-01 (10.20.0.2)';
        $subjects = function (AlertCondition $c, string $key, string $message): array {
            [$alert, , $recovery] = $this->wording($c, $key, $message);

            return [$alert, $recovery];
        };

        $this->assertSame(["⚠️ [INTERFACE DOWN] {$who} ether2", "✅ [INTERFACE UP] {$who} ether2, 14 min"],
            $subjects(AlertCondition::InterfaceDown, "device:{$id}:iface:{$port->id}", 'x'));
        $this->assertSame(["⚠️ [LOW THROUGHPUT] {$who} ether2", "✅ [THROUGHPUT] {$who} ether2, 14 min"],
            $subjects(AlertCondition::LowThroughput, "device:{$id}:iface:{$port->id}:low", 'x'));
        $this->assertSame(["⚠️ [OPTICAL POWER] {$who} ether2 Rx", "✅ [OPTICAL POWER] {$who} ether2 Rx, 14 min"],
            $subjects(AlertCondition::OpticalPower, "device:{$id}:iface:{$port->id}:optical:rx", 'x'));
        $this->assertSame(["⚠️ [PROBE DOWN] {$who} Web check", "✅ [PROBE UP] {$who} Web check, 14 min"],
            $subjects(AlertCondition::ProbeDown, "device:{$id}:probe:{$probe->id}", 'x'));
        $this->assertSame(["⚠️ [PROBE SLOW] {$who} Web check", "✅ [PROBE SPEED] {$who} Web check, 14 min"],
            $subjects(AlertCondition::ProbeSlow, "device:{$id}:probe:{$probe->id}:slow", 'x'));
    }

    /** The metric, link, agent and new device are read out of the message, so these use the evaluator's own. */
    public function test_subjects_read_from_the_message_match_what_the_evaluator_writes(): void
    {
        $this->device->update(['status' => DeviceStatus::Up, 'loss_pct' => 40, 'ping_at' => now()]);
        $far = Device::factory()->create(['name' => 'far-sw', 'status' => DeviceStatus::Up]);
        $ports = [$this->device, $far];
        $ports = array_map(fn (Device $d) => NetworkInterface::factory()->create([
            'device_id' => $d->id, 'speed_mbps' => 100, 'util_in' => 95, 'util_out' => 95, 'bps_in' => 95_000_000, 'bps_out' => 95_000_000,
        ])->id, $ports);
        Link::create(['a_device_id' => $this->device->id, 'b_device_id' => $far->id, 'a_interface_id' => $ports[0], 'b_interface_id' => $ports[1]]);
        Agent::factory()->create(['name' => 'north', 'last_seen_at' => now()->subDay()]);
        DiscoveryCandidate::factory()->create(['ip' => '10.20.0.99', 'sysname' => 'ap-99', 'status' => 'new']);

        $subjects = function (AlertCondition $condition, array $params = []): array {
            $policy = AlertPolicy::factory()->create(['condition' => $condition, 'params' => $params]);
            app(EvaluateAlerts::class)();
            $event = AlertEvent::where('alert_policy_id', $policy->id)->sole();
            $policy->update(['enabled' => false]);
            [$alert, , $recovery] = $this->wording($condition, $event->dedupe_key, $event->message);

            return [$alert, $recovery];
        };

        $this->assertSame(['⚠️ [HIGH METRIC] core-sw-01 (10.20.0.2) packet loss 40%', '✅ [METRIC] core-sw-01 (10.20.0.2) packet loss, 14 min'],
            $subjects(AlertCondition::HighMetric, ['metric' => 'loss', 'threshold' => 20]));
        $this->assertSame(['⚠️ [HIGH UTILISATION] High utilisation 95% on link core-sw-01 <-> far-sw.', '✅ [UTILISATION] core-sw-01 <-> far-sw, 14 min'],
            $subjects(AlertCondition::HighUtil, ['threshold' => 90]));
        $this->assertSame(['⚠️ [AGENT DOWN] Agent "north" is offline. 0 devices behind it can\'t be polled.', '✅ [AGENT UP] north, 14 min'],
            $subjects(AlertCondition::AgentDown));
        $this->assertSame(['⚠️ [NEW DEVICE] New device discovered: ap-99 (10.20.0.99).', '✅ [NEW DEVICE] ap-99 (10.20.0.99), 14 min'],
            $subjects(AlertCondition::NewDiscovery));
    }

    public function test_the_site_and_maps_link_to_their_pages_availability_and_smokeshow(): void
    {
        [$yard, $wan] = [Map::factory()->create(['name' => 'North Yard']), Map::factory()->create(['name' => 'WAN [core]'])];
        foreach ([$yard, $wan] as $map) {
            DB::table('device_map_positions')->insert(['device_id' => $this->device->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);
        }
        $this->transport('rich');
        $mail = $this->fire();
        $html = (string) $mail->getHtmlBody();
        $app = 'https://mm.example.test';
        $site = $this->device->site_id;

        foreach ([
            "{$app}/sites/{$site}" => 'North Yard', "{$app}/smokeshow?view=site:{$site}" => 'Smokeshow', "{$app}/topologies/site/{$site}" => 'Topology',
            "{$app}/sites/{$site}/availability" => 'Availability', "{$app}/sites/{$site}/outages" => 'Outages',
            "{$app}/devices/{$this->device->id}?tab=neighbors" => 'Neighbors', "{$app}/smokeshow?view=device:{$this->device->id}" => 'Smokeshow',
            "{$app}/outages?scope=%7B%22type%22%3A%22map%22%2C%22map_id%22%3A{$yard->id}%7D" => 'Outages', "{$app}/topologies/map/{$yard->id}" => 'Topology',
            "{$app}/maps/{$yard->id}-north-yard" => 'North Yard', "{$app}/maps/{$yard->id}-north-yard/availability" => 'Availability',
            "{$app}/smokeshow?view=map:{$yard->id}" => 'Smokeshow', "{$app}/maps/{$wan->id}-wan-core" => 'WAN [core]',
        ] as $url => $label) {
            $this->assertMatchesRegularExpression('#<a[^>]+href="'.preg_quote($url, '#').'"[^>]*>'.preg_quote($label, '#').'</a>#', $html);
        }
        // A bullet for each map with its links under it, in the recovery too.
        $links = '  - Availability: \S+, Outages: \S+, Smokeshow: \S+, Topology: \S+\n';
        $maps = "/Map Links\\n\\n- North Yard: \\S+\\n{$links}- WAN \\[core\\]: \\S+\\n{$links}\\n/";
        $this->assertMatchesRegularExpression($maps, (string) $mail->getTextBody());

        $this->event->update(['status' => 'resolved', 'recovery_started_at' => now(), 'resolved_at' => now()]);
        app(SendAlert::class)->sendRecovery($this->policy->fresh(), $this->event->fresh());
        $recovery = $this->sent()[1];
        $this->assertStringContainsString('[UP]', (string) $recovery->getSubject());
        $this->assertMatchesRegularExpression($maps, (string) $recovery->getTextBody());
    }

    public function test_the_site_and_map_links_stay_in_the_text_of_a_card(): void
    {
        $context = app(AlertContext::class)->sample(AlertCondition::PollFailed, false);
        $markdown = app(TemplateRenderer::class)->render(null, 'poll_failed', false, $context)->markdown;
        $app = 'https://mm.example.test';
        $map = "- [North Yard]({$app}/maps/1-north-yard) ([Availability]({$app}/maps/1-north-yard/availability), [Smokeshow]({$app}/smokeshow?view=map:1))";

        foreach ([CardMarkdown::class, DiscordMarkdown::class] as $class) {
            [$body, $buttons] = $class::convert($markdown);
            $this->assertContains('**On maps:**', array_column($body, 'text'));
            $this->assertContains($map, array_column($body, 'text'));
            $facts = array_column(collect($body)->firstWhere('type', 'FactSet')['facts'], 'value', 'title');
            $this->assertSame("[North Yard]({$app}/sites/0) ([Open site Smokeshow]({$app}/smokeshow?view=site:0))", $facts['Site']);
            $this->assertSame("[gw-01 (10.20.0.1)]({$app}/devices/0), up", $facts['Parent']);
            $this->assertSame(['Open device', 'Events'], array_slice(array_column($buttons, 'title'), 0, 2));
        }
    }

    public function test_a_device_down_card_keeps_its_nested_links_and_makes_buttons_of_the_device_links(): void
    {
        $context = app(AlertContext::class)->sample(AlertCondition::DeviceDown, true);
        $markdown = app(TemplateRenderer::class)->render(null, 'device_down', true, $context)->markdown;
        $app = 'https://mm.example.test';

        foreach ([CardMarkdown::class, DiscordMarkdown::class] as $class) {
            [$body, $buttons] = $class::convert($markdown);
            $texts = array_column($body, 'text');
            $this->assertContains("- [North Yard]({$app}/sites/0)\n  - [Availability]({$app}/sites/0/availability), [Outages]({$app}/sites/0/outages), [Smokeshow]({$app}/smokeshow?view=site:0), [Topology]({$app}/topologies/site/0)", $texts);
            $this->assertNotContains('**Device Links**', $texts); // they're buttons, so it would head nothing
            $this->assertSame(['Overview', 'Events', 'Graphs', 'Neighbors', 'Smokeshow', 'Topology'], array_slice(array_column($buttons, 'title'), 0, 6));
            $known = collect($texts)->first(fn ($t) => str_contains($t, 'restarted'));
            $this->assertStringContainsString('**The device restarted at ', $known);
            $this->assertStringContainsString('The device may have lost power:', $known);
        }
    }

    public function test_a_device_down_template_half_left_empty_uses_the_built_in_device_down_one(): void
    {
        $part = TemplateContent::pick(['versions' => ['general' => ['alert' => ['subject' => 'x', 'body' => 'x'], 'recovery' => []]]], 'device_down', true);

        $this->assertStringContainsString('What we know', $part['body']);
    }

    public function test_a_device_without_a_site_has_no_site_links(): void
    {
        $this->device->update(['site_id' => null]);
        $this->transport('rich');

        $mail = $this->fire();

        $this->assertStringNotContainsString('Site Links', (string) $mail->getTextBody());
        $this->assertStringNotContainsString('view=site', (string) $mail->getHtmlBody());
    }

    public function test_the_test_button_sends_the_sample_alert_through_the_template(): void
    {
        $this->actingAsUser();
        $t = $this->transport('rich');

        $this->postJson("/api/alert-transports/{$t->id}/test")->assertOk()->assertJson(['ok' => true]);

        $mail = $this->sent()[0];
        $this->assertSame('[TEST] ⚠️ [DOWN] [+6] core-sw-01 (10.20.0.2) - 6 dependent devices suppressed', $mail->getSubject());
        $this->assertStringContainsString('ap-06', (string) $mail->getHtmlBody());
    }

    public function test_the_built_in_subjects_count_the_dependents_only_when_there_are_some(): void
    {
        $renderer = app(TemplateRenderer::class);
        $sample = app(AlertContext::class);
        $subject = function (bool $recovery, int $count, int $up) use ($renderer, $sample): string {
            $context = ['dependents_count' => $count, 'dependents_up' => $up] + $sample->sample(AlertCondition::DeviceDown, $recovery);

            return $renderer->render(null, 'device_down', $recovery, $context)->subject;
        };

        $this->assertSame('⚠️ [DOWN] core-sw-01 (10.20.0.2)', $subject(false, 0, 0));
        $this->assertSame('⚠️ [DOWN] [+1] core-sw-01 (10.20.0.2) - 1 dependent device suppressed', $subject(false, 1, 0));
        $this->assertSame('⚠️ [DOWN] [+3] core-sw-01 (10.20.0.2) - 3 dependent devices suppressed', $subject(false, 3, 0));
        $this->assertSame('✅ [UP] core-sw-01 (10.20.0.2), 12 min', $subject(true, 0, 0));
        $this->assertSame('✅ [UP] [+7/9] core-sw-01 (10.20.0.2), 12 min - 7 of 9 dependents back up', $subject(true, 9, 7));
    }

    public function test_the_built_in_template_renders_for_every_kind(): void
    {
        $renderer = app(TemplateRenderer::class);
        $contexts = app(AlertContext::class);
        foreach (AlertCondition::cases() as $condition) {
            foreach ([false, true] as $recovery) {
                $out = $renderer->render(null, $condition->value, $recovery, $contexts->sample($condition, $recovery));
                $this->assertNotSame('', $out->subject, $condition->value);
                $this->assertNotSame('', $out->markdown, $condition->value);
                $this->assertFalse($out->fallback);
            }
        }
        $check = $renderer->check(BuiltinTemplate::content(), fn ($c, $r) => $contexts->sample($c, $r));
        $this->assertSame([], $check['errors']);
        $this->assertSame([], $check['warnings']);
    }
}
