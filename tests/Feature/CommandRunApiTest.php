<?php

namespace Tests\Feature;

use App\Actions\Backup\RegisterBackupDevice;
use App\Jobs\Tools\RunCommandJob;
use App\Models\CommandRun;
use App\Models\CommandRunTarget;
use App\Models\CommandTemplate;
use App\Models\Device;
use App\Models\User;
use App\Services\Backup\RustedClient;
use App\Services\Tools\ToolRun;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CommandRunApiTest extends TestCase
{
    use RefreshDatabase;

    private function configureEngine(): void
    {
        config()->set('mymate.backup.url', 'http://127.0.0.1:8410');
        config()->set('mymate.backup.token', 'test-token');
        config()->set('mymate.command.allow_free_text', true);
    }

    public function test_admin_can_start_a_command_for_selected_devices(): void
    {
        $this->configureEngine();
        Queue::fake();
        $admin = $this->actingAsUser();
        $a = Device::factory()->create(['name' => 'router-a']);
        $b = Device::factory()->create(['name' => 'router-b']);

        $response = $this->postJson('/api/command-runs', [
            'device_ids' => [$a->id, $b->id],
            'command' => ' /system resource print ',
            'timeout' => 15,
            'confirm' => true,
        ])->assertStatus(202)->assertJson(['kind' => 'command', 'status' => 'running']);

        Queue::assertPushed(RunCommandJob::class, 2);
        Queue::assertPushed(RunCommandJob::class, fn ($job) => $job->command === '/system resource print' && $job->timeoutSeconds === 15 && $job->queue === 'command');
        $this->getJson('/api/command-runs/'.$response->json('run_id'))
            ->assertOk()
            ->assertJsonPath('result.devices.'.$a->id.'.status', 'queued')
            ->assertJsonPath('result.devices.'.$b->id.'.status', 'queued');

        $this->assertDatabaseHas('command_runs', [
            'id' => $response->json('run_id'),
            'user_id' => $admin->id,
            'command' => '/system resource print',
            'timeout_seconds' => 15,
            'command_hash' => hash('sha256', '/system resource print'),
        ]);
        $this->assertDatabaseCount('command_run_targets', 2);
        $this->assertDatabaseHas('command_run_targets', ['run_id' => $response->json('run_id'), 'device_id' => $a->id, 'status' => 'queued']);
        $this->assertSame($response->json('run_id'), CommandRun::findOrFail($response->json('run_id'))->id);
        $this->assertCount(2, CommandRun::findOrFail($response->json('run_id'))->targets);
    }

    public function test_non_admin_cannot_start_a_command_run(): void
    {
        $this->configureEngine();
        Queue::fake();
        $device = Device::factory()->create();
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->postJson('/api/command-runs', ['device_ids' => [$device->id], 'command' => '/system identity print'])
            ->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_command_run_requires_explicit_confirmation(): void
    {
        $this->configureEngine();
        Queue::fake();
        $this->actingAsUser();
        $device = Device::factory()->create();

        $this->postJson('/api/command-runs', ['device_ids' => [$device->id], 'command' => '/system identity print'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('confirm');
        Queue::assertNothingPushed();
    }

    public function test_command_run_requires_a_template_by_default(): void
    {
        $this->configureEngine();
        config()->set('mymate.command.allow_free_text', false);
        Queue::fake();
        $this->actingAsUser();
        $device = Device::factory()->create();

        $this->postJson('/api/command-runs', [
            'device_ids' => [$device->id], 'command' => '/system identity print', 'confirm' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('template_id');
        Queue::assertNothingPushed();
    }

    public function test_only_the_starter_or_admin_can_view_a_command_run(): void
    {
        $this->configureEngine();
        Queue::fake();
        $starter = User::factory()->create(['is_admin' => true]);
        $other = User::factory()->create(['is_admin' => false]);
        $device = Device::factory()->create();

        $runId = $this->actingAs($starter)->postJson('/api/command-runs', [
            'device_ids' => [$device->id], 'command' => '/system identity print', 'confirm' => true,
        ])->json('run_id');

        $this->actingAs($other)->getJson('/api/command-runs/'.$runId)->assertForbidden();
        $this->actingAs($starter)->getJson('/api/command-runs/'.$runId)->assertOk();

        // The generic Tools-page endpoint reads the same cache; it must not hand the run (and its
        // output) to anyone, whatever their role - command-runs.show is the only way to read it.
        $this->actingAs($other)->getJson('/api/tools/runs/'.$runId)->assertNotFound();
        $this->actingAs($starter)->getJson('/api/tools/runs/'.$runId)->assertNotFound();
    }

    public function test_command_run_rejects_empty_command_and_missing_devices(): void
    {
        $this->configureEngine();
        Queue::fake();
        $this->actingAsUser();

        $this->postJson('/api/command-runs', ['device_ids' => [], 'command' => ''])->assertStatus(422);
        Queue::assertNothingPushed();
    }

    public function test_command_run_keeps_operator_identity_when_user_is_deleted(): void
    {
        $this->configureEngine();
        Queue::fake();
        $admin = $this->actingAsUser();
        $device = Device::factory()->create();

        $runId = $this->postJson('/api/command-runs', [
            'device_ids' => [$device->id], 'command' => '/system identity print', 'confirm' => true,
        ])->json('run_id');

        $this->assertDatabaseHas('command_runs', [
            'id' => $runId, 'user_id' => $admin->id,
            'user_name' => $admin->name, 'user_email' => $admin->email,
        ]);
        $admin->delete();
        $this->assertDatabaseHas('command_runs', [
            'id' => $runId, 'user_id' => null,
            'user_name' => $admin->name, 'user_email' => $admin->email,
        ]);
    }

    public function test_redelivered_command_job_does_not_execute_a_started_target_twice(): void
    {
        $this->configureEngine();
        Queue::fake();
        $this->actingAsUser();
        $device = Device::factory()->create();
        $runId = $this->postJson('/api/command-runs', [
            'device_ids' => [$device->id], 'command' => '/system identity print', 'confirm' => true,
        ])->json('run_id');

        $client = \Mockery::mock(RustedClient::class);
        $client->shouldReceive('execute')->once()->andReturn([
            'status' => 'success', 'output' => 'router', 'duration_ms' => 10,
        ]);
        $register = \Mockery::mock(RegisterBackupDevice::class);
        $register->shouldReceive('__invoke')->once();
        $target = CommandRunTarget::query()->where('run_id', $runId)->firstOrFail();
        $job = new RunCommandJob($runId, $target->id, $device->id, '/system identity print', 15);

        $job->handle($client, $register);
        $device->delete();
        $job->handle($client, $register);

        $this->assertDatabaseHas('command_run_targets', [
            'run_id' => $runId, 'device_name' => $device->name, 'status' => 'success',
        ]);

        $deletedDevice = Device::factory()->create();
        $deletedRunId = $this->postJson('/api/command-runs', [
            'device_ids' => [$deletedDevice->id], 'command' => '/system identity print', 'confirm' => true,
        ])->json('run_id');
        $deletedTarget = CommandRunTarget::query()->where('run_id', $deletedRunId)->firstOrFail();
        $deletedDevice->delete();
        (new RunCommandJob($deletedRunId, $deletedTarget->id, $deletedDevice->id, '/system identity print', 15))->handle($client, $register);
        $this->assertDatabaseHas('command_run_targets', [
            'run_id' => $deletedRunId, 'status' => 'failed', 'error' => 'Device no longer exists.',
        ]);
    }

    public function test_stale_worker_target_is_reconciled_and_published_to_the_polling_snapshot(): void
    {
        $this->configureEngine();
        Queue::fake();
        $this->actingAsUser();
        $device = Device::factory()->create();
        $otherDevice = Device::factory()->create();
        $runId = $this->postJson('/api/command-runs', [
            'device_ids' => [$device->id, $otherDevice->id], 'command' => '/system identity print', 'confirm' => true,
        ])->json('run_id');
        $target = CommandRunTarget::query()->where('run_id', $runId)->where('device_id', $device->id)->firstOrFail();
        $target->update(['status' => 'running', 'started_at' => now()->subMinutes(10)]);
        config()->set('mymate.command.stale_after_seconds', 60);

        Artisan::call('mymate:command-runs:reconcile');

        $this->assertDatabaseHas('command_run_targets', [
            'id' => $target->id, 'status' => 'failed',
            'error' => 'Worker timed out before the command completed.',
        ]);
        $this->assertDatabaseHas('command_runs', [
            'id' => $runId, 'status' => 'running',
        ]);
        $snapshot = ToolRun::get($runId);
        $this->assertSame('running', $snapshot['status']);
        $this->assertFalse($snapshot['result']['complete']);
        $this->assertSame('failed', $snapshot['result']['devices'][(string) $device->id]['status']);
        $lateClient = \Mockery::mock(RustedClient::class);
        $lateClient->shouldReceive('execute')->never();
        $lateRegister = \Mockery::mock(RegisterBackupDevice::class);
        $lateRegister->shouldReceive('__invoke')->never();
        (new RunCommandJob($runId, $target->id, $device->id, '/system identity print', 15))->handle($lateClient, $lateRegister);
        $this->assertDatabaseHas('command_run_targets', [
            'id' => $target->id, 'status' => 'failed',
        ]);
    }

    public function test_admin_can_create_and_list_command_templates(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/command-templates', [
            'name' => 'Router identity',
            'command' => '/system identity print',
            'timeout' => 15,
        ])->assertCreated()
            ->assertJsonPath('template.name', 'Router identity')
            ->assertJsonPath('template.command', '/system identity print')
            ->assertJsonPath('template.enabled', true);

        $this->getJson('/api/command-templates')->assertOk()
            ->assertJsonCount(1, 'templates');
    }

    public function test_non_admin_cannot_manage_command_templates(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->postJson('/api/command-templates', [
            'name' => 'Blocked', 'command' => '/system identity print', 'timeout' => 15,
        ])->assertForbidden();

        $this->assertDatabaseCount('command_templates', 0);
    }

    public function test_non_admin_cannot_read_command_templates(): void
    {
        $this->actingAs(User::factory()->create(['is_admin' => false]));

        $this->getJson('/api/command-templates')->assertForbidden();
    }

    public function test_template_run_requires_the_exact_version_and_hash(): void
    {
        $this->configureEngine();
        Queue::fake();
        $admin = $this->actingAsUser();
        $template = CommandTemplate::create([
            'name' => 'Identity', 'command' => '/system identity print', 'timeout_seconds' => 15,
            'enabled' => true, 'created_by' => $admin->id, 'updated_by' => $admin->id,
        ]);
        $device = Device::factory()->create();
        $base = ['template_id' => $template->id, 'device_ids' => [$device->id], 'confirm' => true];

        $this->postJson('/api/command-runs', $base)->assertStatus(422)
            ->assertJsonValidationErrors(['template_updated_at', 'command_hash']);
        $this->postJson('/api/command-runs', [...$base, 'template_updated_at' => $template->updated_at->toISOString(), 'command_hash' => 'wrong'])
            ->assertStatus(422)->assertJsonValidationErrors('command_hash');
        $this->postJson('/api/command-runs', [...$base, 'template_updated_at' => $template->updated_at->toISOString(), 'command_hash' => $template->commandHash()])
            ->assertStatus(202);
        Queue::assertPushed(RunCommandJob::class, 1);
    }

    public function test_template_run_rejects_malformed_and_stale_versions_but_accepts_equivalent_offsets(): void
    {
        $this->configureEngine();
        Queue::fake();
        $admin = $this->actingAsUser();
        $template = CommandTemplate::create([
            'name' => 'Versioned identity', 'command' => '/system identity print', 'timeout_seconds' => 15,
            'enabled' => true, 'created_by' => $admin->id, 'updated_by' => $admin->id,
        ]);
        $device = Device::factory()->create();
        $hash = $template->commandHash();
        $base = ['template_id' => $template->id, 'device_ids' => [$device->id], 'confirm' => true, 'command_hash' => $hash];

        $this->postJson('/api/command-runs', [...$base, 'template_updated_at' => 'not-a-timestamp'])
            ->assertStatus(422)->assertJsonValidationErrors('template_updated_at');
        $equivalent = $template->updated_at->toIso8601String();
        $this->postJson('/api/command-runs', [...$base, 'template_updated_at' => $equivalent])->assertStatus(202);

        $template->updated_at = $template->updated_at->copy()->addMinute();
        $template->command = '/system resource print';
        $template->saveQuietly();
        $this->postJson('/api/command-runs', [...$base, 'template_updated_at' => $equivalent])
            ->assertStatus(422)->assertJsonValidationErrors('template_id');
    }

    public function test_template_names_are_trimmed_before_unique_validation(): void
    {
        $this->actingAsUser();
        $payload = ['name' => '  Identity  ', 'command' => '/system identity print', 'timeout' => 15];
        $this->postJson('/api/command-templates', $payload)->assertCreated();
        $this->postJson('/api/command-templates', [...$payload, 'name' => ' Identity '])
            ->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_disabled_template_cannot_start_a_run(): void
    {
        $this->configureEngine();
        Queue::fake();
        $admin = $this->actingAsUser();
        $template = CommandTemplate::create([
            'name' => 'Disabled', 'command' => '/system identity print', 'timeout_seconds' => 15,
            'enabled' => false, 'created_by' => $admin->id, 'updated_by' => $admin->id,
        ]);
        $device = Device::factory()->create();

        $this->postJson('/api/command-runs', [
            'template_id' => $template->id,
            'template_updated_at' => $template->updated_at->toISOString(),
            'command_hash' => $template->commandHash(),
            'device_ids' => [$device->id], 'confirm' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('template_id');
        Queue::assertNothingPushed();
    }

    public function test_deleting_a_user_who_wrote_a_template_keeps_the_template(): void
    {
        $author = User::factory()->create(['is_admin' => true]);
        $id = $this->actingAs($author)->postJson('/api/command-templates', [
            'name' => 'Identity', 'command' => '/system identity print', 'timeout' => 15,
        ])->assertCreated()->json('template.id');

        $this->actingAsUser();
        $this->deleteJson("/api/users/{$author->id}")->assertSuccessful();

        $this->assertDatabaseHas('command_templates', ['id' => $id, 'created_by' => null, 'updated_by' => null]);
    }

    public function test_a_deleted_templates_name_can_be_reused(): void
    {
        $this->actingAsUser();
        $payload = ['name' => 'Identity', 'command' => '/system identity print', 'timeout' => 15];
        $id = $this->postJson('/api/command-templates', $payload)->assertCreated()->json('template.id');
        $this->deleteJson("/api/command-templates/{$id}")->assertOk();

        $this->postJson('/api/command-templates', $payload)->assertCreated();
        // Still unique among live templates.
        $this->postJson('/api/command-templates', $payload)->assertStatus(422)->assertJsonValidationErrors('name');
    }

    public function test_a_failed_run_records_the_reason_rusted_gives(): void
    {
        $this->configureEngine();
        Queue::fake();
        $this->actingAsUser();
        $device = Device::factory()->create();
        $runId = $this->postJson('/api/command-runs', [
            'device_ids' => [$device->id], 'command' => '/system identity print', 'confirm' => true,
        ])->json('run_id');

        // Rusted v0.2's execute response: the reason is in `error`, `output` is empty.
        $client = \Mockery::mock(RustedClient::class);
        $client->shouldReceive('execute')->once()->andReturn([
            'device' => 'mymate-1', 'status' => 'failed', 'output' => '',
            'error' => 'connect: dial tcp 192.0.2.1:22: i/o timeout', 'duration_ms' => 3002,
        ]);
        $register = \Mockery::mock(RegisterBackupDevice::class);
        $register->shouldReceive('__invoke')->once();
        $target = CommandRunTarget::query()->where('run_id', $runId)->firstOrFail();
        (new RunCommandJob($runId, $target->id, $device->id, '/system identity print', 15))->handle($client, $register);

        $this->assertDatabaseHas('command_run_targets', [
            'id' => $target->id, 'status' => 'failed', 'error' => 'connect: dial tcp 192.0.2.1:22: i/o timeout',
        ]);
        $this->getJson("/api/command-runs/{$runId}")
            ->assertJsonPath("result.devices.{$device->id}.error", 'connect: dial tcp 192.0.2.1:22: i/o timeout');
    }

    public function test_execute_surfaces_the_refusal_when_execution_is_switched_off(): void
    {
        $this->configureEngine();
        Http::fake(['127.0.0.1:8410/api/devices/*/execute' => Http::response(
            ['error' => 'command execution is disabled; enable it with api_exec = true or rusted serve --allow-exec'], 403,
        )]);

        $this->expectExceptionMessage('Rusted: command execution is disabled');
        app(RustedClient::class)->execute('mymate-1', '/system identity print', 5);
    }

    public function test_run_status_comes_from_the_durable_rows_when_the_snapshot_missed_an_update(): void
    {
        $this->configureEngine();
        Queue::fake();
        $this->actingAsUser();
        $device = Device::factory()->create();
        $runId = $this->postJson('/api/command-runs', [
            'device_ids' => [$device->id], 'command' => '/system identity print', 'confirm' => true,
        ])->json('run_id');

        // The job finished, but its cache write was dropped (lock contention).
        CommandRunTarget::query()->where('run_id', $runId)->update([
            'status' => 'success', 'output' => 'name: core', 'started_at' => now(), 'finished_at' => now(),
        ]);
        $this->assertSame('queued', ToolRun::get($runId)['result']['devices'][(string) $device->id]['status']);

        $this->getJson("/api/command-runs/{$runId}")->assertOk()
            ->assertJsonPath('status', 'done')
            ->assertJsonPath('result.complete', true)
            ->assertJsonPath("result.devices.{$device->id}.status", 'success')
            ->assertJsonPath("result.devices.{$device->id}.output", 'name: core');
    }
}
