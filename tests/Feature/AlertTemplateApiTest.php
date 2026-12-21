<?php

namespace Tests\Feature;

use App\Models\AlertTemplate;
use App\Models\AlertTransport;
use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AlertTemplateApiTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, mixed> */
    private function content(string $subject = '{{ alert.label }} {{ device.name }}', string $body = 'Body for {{ device.name }}'): array
    {
        return ['versions' => ['general' => [
            'alert' => ['subject' => $subject, 'body' => $body, 'short' => ''],
            'recovery' => ['subject' => 'Resolved {{ device.name }}', 'body' => 'ok', 'short' => ''],
        ]]];
    }

    public function test_lists_templates_with_the_built_in_one(): void
    {
        $this->actingAsUser();
        $t = AlertTemplate::create(['name' => 'Ops', 'content' => $this->content()]);
        AlertTransport::factory()->email()->create(['format' => 'rich', 'alert_template_id' => $t->id]);

        $this->getJson('/api/alert-templates')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Ops')
            ->assertJsonPath('data.0.transports_count', 1)
            ->assertJsonPath('builtin.name', 'Built-in default')
            ->assertJsonStructure(['builtin' => ['content' => ['versions' => ['general' => ['alert' => ['subject', 'body', 'short']]]]]]);
    }

    public function test_creates_updates_and_deletes_a_template(): void
    {
        $this->actingAsUser();

        $id = $this->postJson('/api/alert-templates', ['name' => 'Ops', 'description' => 'For the NOC', 'content' => $this->content()])
            ->assertCreated()->assertJsonPath('data.name', 'Ops')->json('data.id');

        $this->putJson("/api/alert-templates/{$id}", ['content' => ['versions' => [
            'general' => $this->content()['versions']['general'],
            'device_down' => ['alert' => ['subject' => 'Down: {{ device.name }}'], 'recovery' => []],
        ]]])->assertOk()
            ->assertJsonPath('data.content.versions.device_down.alert.subject', 'Down: {{ device.name }}')
            ->assertJsonPath('data.content.versions.device_down.alert.body', '') // normalised
            ->assertJsonPath('data.content.versions.device_down.recovery.short', '');

        $transport = AlertTransport::factory()->email()->create(['format' => 'plain', 'alert_template_id' => $id]);
        $this->deleteJson("/api/alert-templates/{$id}")->assertNoContent();
        $this->assertNull($transport->fresh()->alert_template_id); // back to the built-in one
    }

    public function test_a_syntax_error_blocks_saving_with_the_field_it_is_in(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-templates', ['name' => 'Bad', 'content' => $this->content(body: '{% if device %}no end')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['content.versions.general.alert.body']);
    }

    public function test_an_unknown_variable_is_only_a_warning(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-templates', ['name' => 'Typo', 'content' => $this->content(body: '{{ devce.name }}')])->assertCreated();

        $this->postJson('/api/alert-templates/preview', ['content' => $this->content(body: '{{ devce.name }}')])
            ->assertOk()
            ->assertJsonPath('data.errors', [])
            ->assertJsonStructure(['data' => ['warnings' => ['versions.general.alert.body']]]);
    }

    public function test_rejects_unknown_versions_and_duplicate_names(): void
    {
        $this->actingAsUser();
        AlertTemplate::create(['name' => 'Ops', 'content' => $this->content()]);

        $this->postJson('/api/alert-templates', ['name' => 'Ops', 'content' => $this->content()])
            ->assertJsonValidationErrors(['name']);
        $this->postJson('/api/alert-templates', ['name' => 'X', 'content' => ['versions' => ['nope' => []] + $this->content()['versions']]])
            ->assertJsonValidationErrors(['content.versions']);
        $this->postJson('/api/alert-templates', ['name' => 'Y', 'content' => ['versions' => []]])
            ->assertJsonValidationErrors(['content.versions.general']);
    }

    public function test_preview_renders_each_format(): void
    {
        $this->actingAsUser();

        $rich = $this->postJson('/api/alert-templates/preview', ['content' => $this->content(body: '**Bold** {{ device.name }}'), 'format' => 'rich'])
            ->assertOk()->json('data');
        $this->assertSame('DOWN core-sw-01', $rich['subject']);
        $this->assertStringContainsString('<strong>Bold</strong> core-sw-01', $rich['html']);
        $this->assertStringContainsString('Bold core-sw-01', $rich['text']);

        $plain = $this->postJson('/api/alert-templates/preview', ['format' => 'plain', 'recovery' => true])->assertOk()->json('data');
        $this->assertNull($plain['html']);
        $this->assertStringStartsWith('✅ [RESOLVED]', $plain['subject']);

        $short = $this->postJson('/api/alert-templates/preview', ['format' => 'short', 'short_max_length' => 40])->assertOk()->json('data');
        $this->assertSame(40, mb_strlen($short['text']));
        $this->assertGreaterThan(40, $short['short_length']);
    }

    public function test_preview_can_use_a_real_device_and_picks_the_kind_version(): void
    {
        $this->actingAsUser();
        $device = Device::factory()->create(['name' => 'edge-07', 'mgmt_ip' => '10.9.9.9']);
        $content = $this->content();
        $content['versions']['high_util'] = ['alert' => ['subject' => 'Busy {{ device.name }}', 'body' => 'b', 'short' => ''], 'recovery' => ['subject' => 'r', 'body' => 'r', 'short' => '']];

        $this->postJson('/api/alert-templates/preview', ['content' => $content, 'condition' => 'high_util', 'device_id' => $device->id])
            ->assertOk()
            ->assertJsonPath('data.subject', 'Busy edge-07')
            ->assertJsonPath('data.version', 'high_util');
    }

    public function test_only_admins_can_write_or_preview(): void
    {
        $this->actingAs(User::factory()->create());
        $t = AlertTemplate::create(['name' => 'Ops', 'content' => $this->content()]);

        $this->getJson('/api/alert-templates')->assertOk();
        $this->postJson('/api/alert-templates', ['name' => 'X', 'content' => $this->content()])->assertForbidden();
        $this->putJson("/api/alert-templates/{$t->id}", ['name' => 'Y'])->assertForbidden();
        $this->deleteJson("/api/alert-templates/{$t->id}")->assertForbidden();
        $this->postJson('/api/alert-templates/preview', [])->assertForbidden();
    }

    public function test_a_transport_takes_a_format_template_and_options(): void
    {
        $this->actingAsUser();
        $t = AlertTemplate::create(['name' => 'Ops', 'content' => $this->content()]);

        $id = $this->postJson('/api/alert-transports', [
            'name' => 'SMS', 'type' => 'email', 'email' => 'sms@example.test', 'format' => 'short',
            'alert_template_id' => $t->id, 'message_options' => ['short_max_length' => 140, 'empty_subject' => true],
        ])->assertCreated()
            ->assertJsonPath('data.format', 'short')
            ->assertJsonPath('data.alert_template_id', $t->id)
            ->assertJsonPath('data.message_options.short_max_length', 140)
            ->json('data.id');

        $this->putJson("/api/alert-transports/{$id}", ['format' => 'rich', 'alert_template_id' => null])
            ->assertOk()->assertJsonPath('data.format', 'rich')->assertJsonPath('data.alert_template_id', null)
            ->assertJsonPath('data.message_options.empty_subject', true); // untouched

        $this->putJson("/api/alert-transports/{$id}", ['format' => null])->assertOk()->assertJsonPath('data.format', null);

        $this->postJson('/api/alert-transports', ['name' => 'Bad', 'type' => 'email', 'email' => 'a@example.test', 'format' => 'html'])
            ->assertJsonValidationErrors(['format']);
        $this->postJson('/api/alert-transports', ['name' => 'Bad', 'type' => 'email', 'email' => 'a@example.test', 'message_options' => ['short_max_length' => 5]])
            ->assertJsonValidationErrors(['message_options.short_max_length']);
    }

    public function test_formats_are_email_only_for_now(): void
    {
        $this->actingAsUser();

        $id = $this->postJson('/api/alert-transports', [
            'name' => 'Chat', 'type' => 'discord', 'webhook_url' => 'https://discord.example.test/wh', 'format' => 'rich',
        ])->assertCreated()->assertJsonPath('data.format', null)->json('data.id');

        $email = AlertTransport::factory()->email()->create(['format' => 'rich']);
        $this->putJson("/api/alert-transports/{$email->id}", ['type' => 'discord', 'webhook_url' => 'https://discord.example.test/wh'])
            ->assertOk()->assertJsonPath('data.format', null);
        $this->assertNotNull($id);
    }

    public function test_the_message_time_zone_setting(): void
    {
        $this->actingAsUser();

        $this->getJson('/api/settings/alert-messages')->assertOk()->assertJsonPath('data.timezone', 'UTC');
        $this->putJson('/api/settings/alert-messages', ['timezone' => 'Australia/Brisbane'])
            ->assertOk()->assertJsonPath('data.timezone', 'Australia/Brisbane');
        $this->putJson('/api/settings/alert-messages', ['timezone' => 'Asia/Calcutta'])->assertOk(); // an alias Chrome lists
        $this->putJson('/api/settings/alert-messages', ['timezone' => 'Australia/Brisbane'])->assertOk();
        $this->putJson('/api/settings/alert-messages', ['timezone' => 'Mars/Olympus'])->assertJsonValidationErrors(['timezone']);
        $this->getJson('/api/settings/alert-messages')->assertJsonPath('data.timezone', 'Australia/Brisbane');
    }
}
