<?php

namespace Tests\Feature;

use App\Enums\PollMethod;
use App\Jobs\RunDeviceBackupJob;
use App\Models\Credential;
use App\Models\Device;
use App\Models\User;
use App\Services\Backup\RustedClient;
use App\Support\BackupSettings;
use App\Support\OutboundHostGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Per-device config-backup endpoints: opt-in/driver config, "back up
 * now" (queues a job), and read-through history/latest proxies. Admin-gated writes.
 */
class DeviceBackupApiTest extends TestCase
{
    use RefreshDatabase;

    /** Make the Rusted engine look configured (URL + token) for the request under test. */
    private function configureEngine(): void
    {
        config()->set('mymate.backup.url', 'http://127.0.0.1:8410');
        config()->set('mymate.backup.token', 'test-token');
    }

    public function test_enabling_backups_sets_the_driver_and_registers_with_rusted(): void
    {
        $this->configureEngine();
        Http::fake(['*' => Http::response(['status' => 'ok'], 200)]);
        $this->actingAsUser();

        $cred = Credential::factory()->routeros()->create();
        $device = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'credential_id' => $cred->id]);

        $this->putJson("/api/devices/{$device->id}/backup-config", ['backup_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.backup_enabled', true)
            ->assertJsonPath('data.backup_driver', 'mikrotik_routeros');

        $this->assertDatabaseHas('devices', ['id' => $device->id, 'backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros']);
        // Rusted was told about the device.
        Http::assertSent(fn ($r) => str_contains($r->url(), '/api/devices') && $r->method() === 'POST');
    }

    public function test_enabling_without_a_resolvable_driver_is_rejected(): void
    {
        $this->configureEngine();
        $this->actingAsUser();

        $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'vendor' => 'Acme Widgets']);

        $this->putJson("/api/devices/{$device->id}/backup-config", ['backup_enabled' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors('backup_driver');

        $this->assertDatabaseHas('devices', ['id' => $device->id, 'backup_enabled' => false]);
    }

    public function test_disabling_backups_deregisters(): void
    {
        $this->configureEngine();
        Http::fake(['*' => Http::response([], 200)]);
        $this->actingAsUser();

        $device = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros']);

        $this->putJson("/api/devices/{$device->id}/backup-config", ['backup_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.backup_enabled', false);

        Http::assertSent(fn ($r) => str_contains($r->url(), '/api/devices/mymate-'.$device->id) && $r->method() === 'DELETE');
    }

    public function test_deleting_a_device_removes_it_from_rusted(): void
    {
        $this->configureEngine();
        Http::fake(['*' => Http::response(['status' => 'deleted'], 200)]);
        $this->actingAsUser();

        $device = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros']);

        $this->deleteJson("/api/devices/{$device->id}")->assertNoContent();

        // Its stored configs and its entry in the engine must not outlive the device.
        $this->assertDatabaseMissing('devices', ['id' => $device->id]);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/devices/mymate-'.$device->id));
    }

    public function test_a_device_that_never_had_backups_on_is_removed_from_rusted_too(): void
    {
        // Running an SSH command against a device registers it with the engine as well, so the
        // backup flag doesn't say whether Rusted knows it. An unknown name is a harmless 404.
        $this->configureEngine();
        Http::fake(['*' => Http::response(['error' => 'not found'], 404)]);
        $this->actingAsUser();

        $device = Device::factory()->create(['backup_enabled' => false]);

        $this->deleteJson("/api/devices/{$device->id}")->assertNoContent();

        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/devices/mymate-'.$device->id));
    }

    public function test_a_device_is_still_deleted_when_rusted_is_down(): void
    {
        $this->configureEngine();
        Http::fake(['*' => fn () => throw new ConnectionException('Connection refused')]);
        $this->actingAsUser();

        $device = Device::factory()->create(['backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros']);

        $this->deleteJson("/api/devices/{$device->id}")->assertNoContent();

        $this->assertDatabaseMissing('devices', ['id' => $device->id]);
    }

    public function test_deleting_a_device_calls_nothing_when_the_engine_is_unconfigured(): void
    {
        config()->set('mymate.backup.token', '');
        Http::fake();
        $this->actingAsUser();

        $device = Device::factory()->create(['backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros']);

        $this->deleteJson("/api/devices/{$device->id}")->assertNoContent();

        Http::assertNothingSent();
    }

    public function test_pruning_orphan_devices_removes_them_from_rusted(): void
    {
        $this->configureEngine();
        Http::fake(['*' => Http::response(['status' => 'deleted'], 200)]);

        $orphan = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => null]);

        $this->artisan('mymate:discovery:prune --devices')->assertSuccessful();

        $this->assertDatabaseMissing('devices', ['id' => $orphan->id]);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/devices/mymate-'.$orphan->id));
    }

    public function test_run_queues_a_backup_job_and_marks_pending(): void
    {
        $this->configureEngine();
        Queue::fake();
        $this->actingAsUser();

        $device = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros']);

        $this->postJson("/api/devices/{$device->id}/backups")
            ->assertStatus(202)
            ->assertJsonPath('data.backup_status', 'pending');

        Queue::assertPushed(RunDeviceBackupJob::class, fn ($job) => $job->deviceId === $device->id);
    }

    public function test_run_is_rejected_when_the_engine_is_unconfigured(): void
    {
        config()->set('mymate.backup.url', '');
        config()->set('mymate.backup.token', '');
        Queue::fake();
        $this->actingAsUser();

        $device = Device::factory()->create();

        $this->postJson("/api/devices/{$device->id}/backups")->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_history_is_proxied_from_rusted(): void
    {
        $this->configureEngine();
        Http::fake(['*/history' => Http::response([
            ['started_at' => '2026-07-10T02:30:00Z', 'finished_at' => '2026-07-10T02:30:05Z', 'status' => 'success', 'message' => '', 'bytes' => 4096, 'commit' => 'abc123'],
        ], 200)]);
        $this->actingAsUser();

        $device = Device::factory()->create();

        $this->getJson("/api/devices/{$device->id}/backups")
            ->assertOk()
            ->assertJsonPath('data.0.commit', 'abc123')
            ->assertJsonPath('data.0.status', 'success');
    }

    public function test_history_returns_empty_when_engine_unconfigured(): void
    {
        config()->set('mymate.backup.url', '');
        config()->set('mymate.backup.token', '');
        $this->actingAsUser();
        $device = Device::factory()->create();

        $this->getJson("/api/devices/{$device->id}/backups")->assertOk()->assertJsonPath('data', []);
    }

    public function test_latest_config_is_proxied(): void
    {
        $this->configureEngine();
        Http::fake(['*/config' => Http::response("/system identity set name=RB1\n", 200)]);
        $this->actingAsUser();
        $device = Device::factory()->create();

        $this->getJson("/api/devices/{$device->id}/backups/latest")
            ->assertOk()
            ->assertJsonPath('data.config', "/system identity set name=RB1\n");
    }

    /**
     * The URL is checked again where the client is built, so a value that never went through
     * the settings form (the environment's, or one stored by an older version) can't turn the
     * config viewer into a way of reading some other URL: the "?" would make the engine's own
     * path a query string and the answer would come back as the "config".
     */
    public function test_an_engine_url_ending_in_a_question_mark_is_never_requested(): void
    {
        config()->set('mymate.backup.url', 'http://127.0.0.1:9000/internal/secrets?');
        config()->set('mymate.backup.token', 'test-token');
        Http::fake(['*' => Http::response('TOP-SECRET', 200)]);
        $this->actingAsUser();
        $device = Device::factory()->create();

        $this->getJson("/api/devices/{$device->id}/backups/latest")
            ->assertOk()
            ->assertJsonPath('data.config', null);
        $this->getJson("/api/devices/{$device->id}/backups")->assertOk()->assertJsonPath('data', []);

        Http::assertNothingSent();
    }

    public function test_a_stored_engine_url_pointing_at_cloud_metadata_is_never_requested(): void
    {
        // Saved directly, as an older version's settings form would have allowed.
        app(BackupSettings::class)->save(['api_url' => 'http://169.254.169.254/latest/meta-data', 'api_token' => 't']);
        Http::fake(['*' => Http::response('TOP-SECRET', 200)]);
        $this->actingAsUser();
        $device = Device::factory()->create();

        $this->getJson("/api/devices/{$device->id}/backups/latest")
            ->assertOk()
            ->assertJsonPath('data.config', null);
        // The reachability probes (status board, "Test connection") don't go there either.
        $this->assertFalse(app(RustedClient::class)->healthy());
        $this->postJson('/api/settings/backup/test')->assertOk()->assertJsonPath('ok', false);

        Http::assertNothingSent();
    }

    public function test_the_refusal_says_why_without_repeating_the_url(): void
    {
        config()->set('mymate.backup.url', 'http://admin:hunter2@127.0.0.1:8410');
        config()->set('mymate.backup.token', 'test-token');
        Http::fake();

        $refusal = null;
        try {
            app(RustedClient::class)->drivers();
        } catch (\RuntimeException $e) {
            $refusal = $e->getMessage();
        }

        $this->assertNotNull($refusal, 'A client was built for a URL with credentials in it.');
        $this->assertStringContainsString('backup engine (Rusted) URL', $refusal);
        $this->assertStringNotContainsString('hunter2', $refusal);
        Http::assertNothingSent();
    }

    /**
     * The check and the request must not each look the name up: a name that answers differently
     * the second time would be checked on one address and called, token and all, on another.
     */
    public function test_the_engine_is_called_on_the_addresses_that_were_checked(): void
    {
        config()->set('mymate.backup.url', 'http://rusted.internal:8080/base');
        config()->set('mymate.backup.token', 'test-token');
        OutboundHostGuard::resolveUsing(static fn (): array => ['10.0.0.9']);
        $pins = [];
        Http::fake(function ($request, array $options) use (&$pins) {
            $pins[$request->url()] = $options['curl'][CURLOPT_RESOLVE] ?? null;

            return Http::response(['status' => 'ok']);
        });

        app(RustedClient::class)->drivers();
        $this->assertTrue(app(RustedClient::class)->healthy());

        $pin = ['rusted.internal:8080:10.0.0.9', 'rusted.internal.:8080:10.0.0.9'];
        $this->assertSame(['http://rusted.internal:8080/base/api/drivers' => $pin, 'http://rusted.internal:8080/base/healthz' => $pin], $pins);
    }

    public function test_an_engine_name_that_now_leads_to_cloud_metadata_or_nowhere_is_not_called(): void
    {
        config()->set('mymate.backup.url', 'http://rusted.internal:8080');
        config()->set('mymate.backup.token', 'test-token');
        Http::fake(['*' => Http::response('TOP-SECRET', 200)]);
        $this->actingAsUser();
        $device = Device::factory()->create();

        OutboundHostGuard::resolveUsing(static fn (): array => ['10.0.0.9', '169.254.169.254']);
        $this->getJson("/api/devices/{$device->id}/backups/latest")->assertOk()->assertJsonPath('data.config', null);
        $this->assertFalse(app(RustedClient::class)->healthy());

        // No address at all: nothing was checked, so nothing is sent - and the reason says so.
        OutboundHostGuard::resolveUsing(static fn (): array => []);
        $this->getJson("/api/devices/{$device->id}/backups/latest")->assertOk()->assertJsonPath('data.config', null);
        $refusal = null;
        try {
            app(RustedClient::class)->drivers();
        } catch (\RuntimeException $e) {
            $refusal = $e->getMessage();
        }
        $this->assertSame('The backup engine (Rusted) host name could not be resolved.', $refusal);

        Http::assertNothingSent();
    }

    public function test_non_admin_cannot_change_backup_config_or_run(): void
    {
        $this->configureEngine();
        $device = Device::factory()->create(['poll_method' => PollMethod::RouterOs]);
        $this->actingAs(User::factory()->create());

        $this->putJson("/api/devices/{$device->id}/backup-config", ['backup_enabled' => true])->assertForbidden();
        $this->postJson("/api/devices/{$device->id}/backups")->assertForbidden();
        // ...but a read-only operator can still view history.
        Http::fake(['*/history' => Http::response([], 200)]);
        $this->getJson("/api/devices/{$device->id}/backups")->assertOk();
    }

    public function test_non_admin_cannot_read_config_contents(): void
    {
        // A device config can carry secrets (v6 exports, communities, hashes): history and the
        // version list stay readable, the text itself doesn't.
        $this->configureEngine();
        Http::fake(['*' => Http::response("secret\n", 200)]);
        $device = Device::factory()->create();
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->getJson("/api/devices/{$device->id}/backups/latest")->assertForbidden();
        $this->getJson("/api/devices/{$device->id}/backups/config?commit=abc123")->assertForbidden();
        $this->getJson("/api/devices/{$device->id}/backups/diff?from=abc123")->assertForbidden();
    }
}
