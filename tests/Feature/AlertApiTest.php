<?php

namespace Tests\Feature;

use App\Actions\Alerts\SendAlert;
use App\Models\AlertEvent;
use App\Models\AlertPolicy;
use App\Models\AlertTransport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AlertApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_policy_crud_with_transport_sync(): void
    {
        $this->actingAsUser();
        $transport = AlertTransport::factory()->create();

        $res = $this->postJson('/api/alert-policies', [
            'name' => 'Down alerts', 'condition' => 'device_down', 'transport_ids' => [$transport->id],
        ])->assertCreated()->assertJsonPath('data.condition', 'device_down');
        $id = $res->json('data.id');
        $this->assertEqualsCanonicalizing([$transport->id], $res->json('data.transport_ids'));

        $this->putJson("/api/alert-policies/{$id}", ['enabled' => false, 'transport_ids' => []])
            ->assertOk()->assertJsonPath('data.enabled', false);
        $this->assertSame(0, AlertPolicy::find($id)->transports()->count());

        $this->deleteJson("/api/alert-policies/{$id}")->assertNoContent();
        $this->assertDatabaseMissing('alert_policies', ['id' => $id]);
    }

    public function test_policy_persists_targeting_scope(): void
    {
        $this->actingAsUser();

        $res = $this->postJson('/api/alert-policies', [
            'name' => 'Router downs', 'condition' => 'device_down',
            'scope' => ['type' => 'device_type', 'device_type' => 'router'],
        ])->assertCreated()
            ->assertJsonPath('data.scope.type', 'device_type')
            ->assertJsonPath('data.scope.device_type', 'router');
        $id = $res->json('data.id');

        // Revert to fleet-wide.
        $this->putJson("/api/alert-policies/{$id}", ['scope' => ['type' => 'all']])
            ->assertOk()->assertJsonPath('data.scope.type', 'all');
    }

    public function test_policy_scope_rejects_an_unknown_device_type(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-policies', [
            'name' => 'Bad', 'condition' => 'device_down',
            'scope' => ['type' => 'device_type', 'device_type' => 'toaster'],
        ])->assertStatus(422)->assertJsonValidationErrors('scope.device_type');
    }

    public function test_high_metric_policy_persists_its_metric_and_threshold(): void
    {
        $this->actingAsUser();

        $res = $this->postJson('/api/alert-policies', [
            'name' => 'Hot routers', 'condition' => 'high_metric',
            'params' => ['metric' => 'temp', 'threshold' => 75],
        ])->assertCreated()
            ->assertJsonPath('data.condition', 'high_metric')
            ->assertJsonPath('data.params.metric', 'temp');

        $this->assertSame(75, (int) $res->json('data.params.threshold'));
    }

    public function test_interface_down_policy_persists_its_interface_filter(): void
    {
        $this->actingAsUser();

        $res = $this->postJson('/api/alert-policies', [
            'name' => 'Uplinks only', 'condition' => 'interface_down',
            'params' => ['duration_minutes' => 2, 'interfaces' => ['mode' => 'match', 'match' => 'sfp*, ether1']],
        ])->assertCreated()
            ->assertJsonPath('data.params.interfaces.mode', 'match')
            ->assertJsonPath('data.params.interfaces.match', 'sfp*, ether1')
            ->assertJsonPath('data.params.duration_minutes', 2);

        $iface = \App\Models\NetworkInterface::factory()->create();
        $this->putJson('/api/alert-policies/'.$res->json('data.id'), [
            'params' => ['interfaces' => ['mode' => 'selected', 'interface_ids' => [$iface->id]]],
        ])->assertOk()->assertJsonPath('data.params.interfaces.interface_ids', [$iface->id]);
    }

    public function test_interface_filter_needs_a_pattern_or_a_pick_for_those_modes(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-policies', [
            'name' => 'Bad', 'condition' => 'interface_down', 'params' => ['interfaces' => ['mode' => 'match']],
        ])->assertStatus(422)->assertJsonValidationErrors('params.interfaces.match');

        $this->postJson('/api/alert-policies', [
            'name' => 'Bad', 'condition' => 'interface_down', 'params' => ['interfaces' => ['mode' => 'selected']],
        ])->assertStatus(422)->assertJsonValidationErrors('params.interfaces.interface_ids');

        $this->postJson('/api/alert-policies', [
            'name' => 'Bad', 'condition' => 'interface_down', 'params' => ['interfaces' => ['mode' => 'selected', 'interface_ids' => [999999]]],
        ])->assertStatus(422)->assertJsonValidationErrors('params.interfaces.interface_ids.0');
    }

    public function test_per_interface_low_throughput_refuses_to_watch_every_port(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-policies', [
            'name' => 'Every port', 'condition' => 'low_throughput',
            'params' => ['threshold' => 1, 'target' => 'interfaces'],
        ])->assertStatus(422)->assertJsonValidationErrors('params.interfaces.mode');

        $res = $this->postJson('/api/alert-policies', [
            'name' => 'VLANs', 'condition' => 'low_throughput',
            'params' => ['threshold' => 1, 'target' => 'interfaces', 'interfaces' => ['mode' => 'match', 'match' => 'vlan*']],
        ])->assertCreated()->assertJsonPath('data.params.target', 'interfaces');

        // Same guard on update, where the condition comes from the stored policy.
        $this->putJson('/api/alert-policies/'.$res->json('data.id'), [
            'params' => ['threshold' => 1, 'target' => 'interfaces', 'interfaces' => ['mode' => 'all']],
        ])->assertStatus(422)->assertJsonValidationErrors('params.interfaces.mode');

        // The link target (the original behaviour) doesn't need a filter at all.
        $this->postJson('/api/alert-policies', [
            'name' => 'Links', 'condition' => 'low_throughput', 'params' => ['threshold' => 1],
        ])->assertCreated();
    }

    public function test_backup_failed_policy_is_accepted(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-policies', [
            'name' => 'Backup failures', 'condition' => 'backup_failed',
        ])->assertCreated()->assertJsonPath('data.condition', 'backup_failed');
    }

    public function test_high_metric_policy_rejects_an_unknown_metric(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-policies', [
            'name' => 'Bad metric', 'condition' => 'high_metric',
            'params' => ['metric' => 'voltage'],
        ])->assertStatus(422)->assertJsonValidationErrors('params.metric');
    }

    public function test_acknowledging_an_alert_event_toggles_and_records_the_operator(): void
    {
        $user = $this->actingAsUser();
        $policy = AlertPolicy::factory()->create();
        $event = AlertEvent::create([
            'alert_policy_id' => $policy->id, 'dedupe_key' => 'device:1', 'status' => 'firing',
            'message' => 'CPE1 is down.', 'fired_at' => now(),
        ]);

        $this->postJson("/api/alert-events/{$event->id}/ack")
            ->assertOk()
            ->assertJsonPath('data.acknowledged_by_name', $user->name);
        $this->assertNotNull($event->refresh()->acknowledged_at);

        // Toggling again clears it.
        $this->postJson("/api/alert-events/{$event->id}/ack")->assertOk();
        $this->assertNull($event->refresh()->acknowledged_at);
    }

    public function test_telegram_transport_stores_token_and_chat_id(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-transports', [
            'name' => 'TG', 'type' => 'telegram', 'telegram_token' => 'BOTTOKEN', 'telegram_chat_id' => '42',
        ])->assertCreated()->assertJsonPath('data.type', 'telegram');

        // Secrets are never returned; verify they were stored (encrypted) via the model.
        $config = AlertTransport::firstOrFail()->config;
        $this->assertSame('BOTTOKEN', $config['telegram_token']);
        $this->assertSame('42', $config['telegram_chat_id']);
    }

    public function test_pagerduty_transport_requires_a_routing_key(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-transports', ['name' => 'PD', 'type' => 'pagerduty'])
            ->assertStatus(422)->assertJsonValidationErrors('pagerduty_key');
    }

    public function test_nocgenie_transport_needs_a_token_and_keeps_it_when_only_the_url_changes(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-transports', ['name' => 'NG', 'type' => 'nocgenie'])
            ->assertStatus(422)->assertJsonValidationErrors('nocgenie_token');

        $id = $this->postJson('/api/alert-transports', ['name' => 'NG', 'type' => 'nocgenie', 'nocgenie_token' => 'NGTOKEN'])
            ->assertCreated()->assertJsonPath('data.type', 'nocgenie')
            ->assertJsonMissingPath('data.config')->json('data.id');
        $this->assertSame(['nocgenie_token' => 'NGTOKEN', 'nocgenie_url' => null], AlertTransport::findOrFail($id)->config);

        // The edit form leaves the token blank to keep it.
        $this->putJson("/api/alert-transports/{$id}", ['nocgenie_url' => 'https://noc.example.test'])->assertOk();
        $this->assertSame(['nocgenie_token' => 'NGTOKEN', 'nocgenie_url' => 'https://noc.example.test'], AlertTransport::findOrFail($id)->config);

        $this->putJson("/api/alert-transports/{$id}", ['nocgenie_token' => 'NEW'])->assertOk();
        $this->assertSame(['nocgenie_token' => 'NEW', 'nocgenie_url' => 'https://noc.example.test'], AlertTransport::findOrFail($id)->config);
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    public static function conversions(): array
    {
        return [
            'slack to nocgenie' => ['nocgenie', ['nocgenie_token' => 'NGTOKEN']],
            'slack to email' => ['email', ['email' => 'noc@example.test']],
            'slack to teams' => ['teams', ['webhook_url' => 'https://teams.example.test/hook']],
            'slack to webhook' => ['webhook', ['webhook_url' => 'https://hooks.example.test/in']],
            'slack to telegram' => ['telegram', ['telegram_token' => 'BOT', 'telegram_chat_id' => '42']],
            'slack to pagerduty' => ['pagerduty', ['pagerduty_key' => 'RK']],
        ];
    }

    /** @param array<string, string> $fields */
    #[DataProvider('conversions')]
    public function test_changing_the_type_needs_the_new_types_config(string $type, array $fields): void
    {
        $this->actingAsUser();
        $transport = AlertTransport::factory()->create(); // slack, with a stored webhook URL
        $before = $transport->config;

        // Blank config would save and then fail every delivery: refuse it, change nothing.
        $this->putJson("/api/alert-transports/{$transport->id}", ['type' => $type])
            ->assertStatus(422)->assertJsonValidationErrors(array_keys($fields));
        $this->assertSame('slack', $transport->fresh()->type->value);
        $this->assertSame($before, $transport->fresh()->config);

        $this->putJson("/api/alert-transports/{$transport->id}", ['type' => $type] + $fields)
            ->assertOk()->assertJsonPath('data.type', $type);
        $config = $transport->fresh()->config;
        foreach ($fields as $field => $value) {
            $this->assertSame($value, $config[$field]);
        }
        if (! isset($fields['webhook_url'])) {
            $this->assertArrayNotHasKey('webhook_url', $config); // the Slack URL doesn't linger
        }
    }

    public function test_switching_from_nocgenie_to_slack_needs_a_webhook_url(): void
    {
        $this->actingAsUser();
        $transport = AlertTransport::factory()->create(['type' => 'nocgenie', 'config' => ['nocgenie_token' => 'T', 'nocgenie_url' => null]]);

        $this->putJson("/api/alert-transports/{$transport->id}", ['type' => 'slack', 'nocgenie_token' => 'ignored'])
            ->assertStatus(422)->assertJsonValidationErrors('webhook_url');

        $this->putJson("/api/alert-transports/{$transport->id}", ['type' => 'slack', 'webhook_url' => 'https://hooks.example.test/s'])->assertOk();
        $this->assertSame(['webhook_url' => 'https://hooks.example.test/s'], $transport->fresh()->config);
    }

    /** @return array<string, array{0: string, 1: array<string, string|null>, 2: array<string, string>}> */
    public static function sameTypeEdits(): array
    {
        return [
            'slack' => ['slack', ['webhook_url' => 'https://hooks.example.test/a'], ['webhook_url' => 'https://hooks.example.test/b']],
            'email' => ['email', ['email' => 'a@example.test'], ['email' => 'b@example.test']],
            'webhook' => ['webhook', ['webhook_url' => 'https://hooks.example.test/a'], ['webhook_url' => 'https://hooks.example.test/b']],
            'teams' => ['teams', ['webhook_url' => 'https://hooks.example.test/a'], ['webhook_url' => 'https://hooks.example.test/b']],
            'nocgenie' => ['nocgenie', ['nocgenie_token' => 'A', 'nocgenie_url' => null], ['nocgenie_token' => 'B']],
            'telegram' => ['telegram', ['telegram_token' => 'A', 'telegram_chat_id' => '1'], ['telegram_chat_id' => '2']],
            'pagerduty' => ['pagerduty', ['pagerduty_key' => 'A'], ['pagerduty_key' => 'B']],
        ];
    }

    /**
     * @param  array<string, string|null>  $stored
     * @param  array<string, string>  $change
     */
    #[DataProvider('sameTypeEdits')]
    public function test_a_same_type_edit_keeps_blank_config_and_takes_a_new_value(string $type, array $stored, array $change): void
    {
        $this->actingAsUser();
        $transport = AlertTransport::factory()->create(['type' => $type, 'config' => $stored]);

        // Renaming with the config left blank (with or without the type resent) keeps it.
        $this->putJson("/api/alert-transports/{$transport->id}", ['name' => 'Renamed'])->assertOk();
        $this->putJson("/api/alert-transports/{$transport->id}", ['name' => 'Renamed', 'type' => $type])->assertOk();
        $this->assertSame($stored, $transport->fresh()->config);

        // A new value replaces just that field (Telegram keeps its token when only the chat changes).
        $this->putJson("/api/alert-transports/{$transport->id}", $change)->assertOk();
        $this->assertSame(array_merge($stored, $change), $transport->fresh()->config);
    }

    public function test_a_same_type_edit_needs_a_value_that_was_never_stored(): void
    {
        $this->actingAsUser();
        $transport = AlertTransport::factory()->create(['type' => 'nocgenie', 'config' => ['nocgenie_token' => null, 'nocgenie_url' => null]]);

        $this->putJson("/api/alert-transports/{$transport->id}", ['name' => 'NG', 'type' => 'nocgenie'])
            ->assertStatus(422)->assertJsonValidationErrors('nocgenie_token');
        // A partial update that only switches it off still goes through.
        $this->putJson("/api/alert-transports/{$transport->id}", ['enabled' => false])->assertOk();
        $this->assertFalse($transport->fresh()->enabled);
    }

    public function test_a_nocgenie_test_send_says_why_it_was_refused(): void
    {
        Http::fake(['*' => Http::response(['message' => 'Unknown token.'], 404)]);
        $this->actingAsUser();
        $transport = AlertTransport::factory()->create(['type' => 'nocgenie', 'config' => ['nocgenie_token' => 'T']]);

        $this->postJson("/api/alert-transports/{$transport->id}/test")
            ->assertStatus(422)->assertJsonPath('ok', false)
            ->assertJsonPath('error', 'NOCgenie rejected the integration token (missing, unknown or disabled).');
    }

    public function test_transport_create_never_leaks_or_stores_plaintext_config(): void
    {
        $this->actingAsUser();

        $res = $this->postJson('/api/alert-transports', [
            'name' => 'Slack NOC', 'type' => 'slack', 'webhook_url' => 'https://hooks.slack.com/services/SECRET-XYZ',
        ])->assertCreated();

        $this->assertStringNotContainsString('SECRET-XYZ', json_encode($res->json()));
        $row = DB::table('alert_transports')->latest('id')->first();
        $this->assertStringNotContainsString('hooks.slack.com', (string) $row->config); // encrypted at rest
    }

    public function test_transport_validates_config_by_type(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-transports', ['name' => 'E', 'type' => 'email'])
            ->assertStatus(422)->assertJsonValidationErrors(['email']);
        $this->postJson('/api/alert-transports', ['name' => 'S', 'type' => 'slack'])
            ->assertStatus(422)->assertJsonValidationErrors(['webhook_url']);
        // Messenger is a custom webhook -> also requires webhook_url.
        $this->postJson('/api/alert-transports', ['name' => 'M', 'type' => 'messenger'])
            ->assertStatus(422)->assertJsonValidationErrors(['webhook_url']);
    }

    public function test_messenger_transport_posts_the_text_payload(): void
    {
        Http::fake();
        $this->actingAsUser();

        $res = $this->postJson('/api/alert-transports', [
            'name' => 'My App', 'type' => 'messenger', 'webhook_url' => 'http://10.121.15.196:8000/api/hooks/abc',
        ])->assertCreated()->assertJsonPath('data.type', 'messenger');

        $this->postJson("/api/alert-transports/{$res->json('data.id')}/test")->assertOk()->assertJsonPath('ok', true);
        // Delivered as a {"text": ...} POST to the configured URL (same shape as Slack/Teams).
        Http::assertSent(fn ($request) => $request->url() === 'http://10.121.15.196:8000/api/hooks/abc'
            && $request['text'] !== null);
    }

    public function test_test_send_posts_through_the_transport(): void
    {
        Http::fake();
        $this->actingAsUser();
        $transport = AlertTransport::factory()->create();

        $this->postJson("/api/alert-transports/{$transport->id}/test")->assertOk()->assertJsonPath('ok', true);
        Http::assertSentCount(1);
    }

    public function test_lists_recent_events(): void
    {
        $this->actingAsUser();
        $policy = AlertPolicy::factory()->create();
        AlertEvent::create(['alert_policy_id' => $policy->id, 'dedupe_key' => 'k', 'status' => 'firing', 'message' => 'Device X is down.', 'fired_at' => now()]);

        $this->getJson('/api/alert-events')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.message', 'Device X is down.');
    }

    public function test_requires_authentication(): void
    {
        $this->getJson('/api/alert-policies')->assertUnauthorized();
    }

    /**  SSRF hardening - save-time rejection of loopback/link-local/reserved targets. */
    public function test_rejects_a_webhook_url_pointing_at_a_loopback_or_link_local_address(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/alert-transports', [
            'name' => 'Bad', 'type' => 'slack', 'webhook_url' => 'http://127.0.0.1/hook',
        ])->assertStatus(422)->assertJsonValidationErrors(['webhook_url']);

        $this->postJson('/api/alert-transports', [
            'name' => 'Metadata', 'type' => 'messenger', 'webhook_url' => 'http://169.254.169.254/latest/meta-data/',
        ])->assertStatus(422)->assertJsonValidationErrors(['webhook_url']);
    }

    /** A private-network webhook must still be allowed. */
    public function test_still_allows_a_private_network_webhook(): void
    {
        Http::fake();
        $this->actingAsUser();

        $this->postJson('/api/alert-transports', [
            'name' => 'Internal app', 'type' => 'messenger', 'webhook_url' => 'http://10.5.5.5:8000/hook',
        ])->assertCreated();
    }

    /**  SSRF hardening - send-time re-check even if an unsafe URL somehow made it into storage. */
    public function test_send_alert_refuses_to_deliver_to_an_unsafe_webhook(): void
    {
        Http::fake();
        $transport = AlertTransport::factory()->create([
            'config' => ['webhook_url' => 'http://127.0.0.1/hook'],
        ]);

        $threw = false;
        try {
            app(SendAlert::class)->deliver($transport, 'test message');
        } catch (\RuntimeException) {
            $threw = true;
        }

        $this->assertTrue($threw, 'expected deliver() to refuse an unsafe webhook target');
        Http::assertNothingSent();
    }
}
