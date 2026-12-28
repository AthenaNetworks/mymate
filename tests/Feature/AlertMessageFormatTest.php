<?php

namespace Tests\Feature;

use App\Actions\Alerts\Messages\AlertContext;
use App\Actions\Alerts\Messages\BuiltinTemplate;
use App\Actions\Alerts\Messages\MarkdownOutput;
use App\Actions\Alerts\Messages\MarkdownSafe;
use App\Actions\Alerts\Messages\TemplateRenderer;
use App\Actions\Alerts\SendAlert;
use App\Enums\AlertCondition;
use App\Enums\DeviceStatus;
use App\Enums\DeviceType;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTemplate;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\Link;
use App\Models\Map;
use App\Models\Site;
use App\Support\AlertMessageSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
        $this->assertStringContainsString('gw-01', $html);
        $this->assertStringContainsString('3 dependent devices suppressed', $html);
        $this->assertStringContainsString('#dc2626', $html); // the red bar of a firing alert

        $text = (string) $mail->getTextBody();
        $this->assertStringContainsString('Open device: https://mm.example.test/devices/'.$this->device->id, $text);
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
        $this->assertStringContainsString('Since 14:02 UTC, 21 Dec (14 min).', (string) $mail->getTextBody());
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
        $this->event->update(['status' => 'resolved', 'recovery_started_at' => now()->subMinutes(2), 'resolved_at' => now()]);

        app(SendAlert::class)->sendRecovery($this->policy->fresh(), $this->event->fresh());
        $mail = $this->sent()[0];

        $this->assertSame('✅ [RESOLVED] [+1/3] core-sw-01 (10.20.0.2), 12 min - 1 of 3 dependents back up', $mail->getSubject());
        $this->assertStringContainsString('#16a34a', (string) $mail->getHtmlBody());
        $this->assertStringContainsString('Down 14:02 to 14:14 UTC (12 min).', (string) $mail->getTextBody());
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

        $this->assertStringStartsWith('✅ [RESOLVED] [+1/3] core-sw-01', (string) $this->sent()[0]->getSubject());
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

        $this->assertStringContainsString('Since 00:02 AEST, 22 Dec', $text);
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
        $this->assertStringContainsString('Policy: Core down', (string) $mail->getTextBody());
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
        $this->assertSame('✅ [RESOLVED] core-sw-01 (10.20.0.2), 12 min', $subject(true, 0, 0));
        $this->assertSame('✅ [RESOLVED] [+7/9] core-sw-01 (10.20.0.2), 12 min - 7 of 9 dependents back up', $subject(true, 9, 7));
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
