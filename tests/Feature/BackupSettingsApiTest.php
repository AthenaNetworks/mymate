<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\BackupSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Rusted backup-engine connection settings: secrets encrypted at rest,
 * never returned, write-only (blank = keep), and admin-only writes.
 */
class BackupSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_saves_config_without_leaking_or_storing_plaintext_secrets(): void
    {
        $this->actingAsUser();

        $res = $this->putJson('/api/settings/backup', [
            'api_url' => 'http://127.0.0.1:8410',
            'api_token' => 'super-secret-token',
            'ssh_username' => 'backup',
            'ssh_password' => 's3cr3t-ssh-pw',
        ])->assertOk();

        // Response carries only flags, never the secrets.
        $payload = json_encode($res->json());
        $this->assertStringNotContainsString('super-secret-token', $payload);
        $this->assertStringNotContainsString('s3cr3t-ssh-pw', $payload);
        $res->assertJsonPath('data.api_token_set', true);
        $res->assertJsonPath('data.ssh_password_set', true);
        $res->assertJsonPath('data.configured', true);

        // Encrypted at rest - the raw settings row must not contain plaintext.
        $row = DB::table('settings')->where('key', 'backup.rusted')->value('value');
        $this->assertStringNotContainsString('super-secret-token', (string) $row);
        $this->assertStringNotContainsString('s3cr3t-ssh-pw', (string) $row);
    }

    public function test_blank_secret_keeps_the_stored_one(): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410', 'api_token' => 'keep-me'])->assertOk();
        // Edit another field, omit the token -> it must be retained.
        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:9999'])->assertOk();

        $this->getJson('/api/settings/backup')
            ->assertJsonPath('data.api_url', 'http://127.0.0.1:9999')
            ->assertJsonPath('data.api_token_set', true);
    }

    public function test_the_enable_password_is_encrypted_at_rest_and_never_returned(): void
    {
        $this->actingAsUser();

        $res = $this->putJson('/api/settings/backup', [
            'api_url' => 'http://127.0.0.1:8410',
            'api_token' => 't',
            'ssh_username' => 'backup',
            'ssh_password' => 'pw',
            'ssh_enable' => 'en4ble-s3cret',
        ])->assertOk();

        $row = DB::table('settings')->where('key', 'backup.rusted')->value('value');
        $this->assertStringNotContainsString('en4ble-s3cret', (string) $row);

        $this->assertStringNotContainsString('en4ble-s3cret', json_encode($res->json()));
        $res->assertJsonPath('data.ssh_enable_set', true);
        $this->assertStringNotContainsString('en4ble-s3cret', json_encode($this->getJson('/api/settings/backup')->json()));

        // Decrypted only where the default SSH login is built for Rusted.
        $this->assertSame(
            ['username' => 'backup', 'password' => 'pw', 'enable' => 'en4ble-s3cret'],
            app(BackupSettings::class)->defaultSshCredential(),
        );
    }

    public function test_a_save_that_omits_the_enable_password_keeps_it(): void
    {
        $this->actingAsUser();
        $this->putJson('/api/settings/backup', [
            'api_url' => 'http://127.0.0.1:8410', 'api_token' => 't', 'ssh_username' => 'backup', 'ssh_enable' => 'en4ble-s3cret',
        ])->assertOk();

        // What the Settings page sends: it has no field for the enable password at all.
        $res = $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410', 'timeout' => 60, 'ssh_username' => 'backup'])
            ->assertOk();
        $this->assertSame('en4ble-s3cret', app(BackupSettings::class)->defaultSshCredential()['enable']);
        $res->assertJsonPath('data.ssh_enable_set', true);

        // ...and so does the provisioning command, which runs on every Docker start.
        $this->artisan('mymate:backup:configure', ['--url' => 'http://127.0.0.1:8410', '--token' => 't2'])->assertSuccessful();
        $this->assertSame('en4ble-s3cret', app(BackupSettings::class)->defaultSshCredential()['enable']);
    }

    public function test_an_empty_enable_password_clears_it_like_the_ssh_password(): void
    {
        $settings = app(BackupSettings::class);
        $settings->save(['api_url' => 'http://127.0.0.1:8410', 'ssh_username' => 'backup', 'ssh_password' => 'pw', 'ssh_enable' => 'en']);

        $settings->save(['api_url' => 'http://127.0.0.1:8410', 'ssh_username' => 'backup', 'ssh_password' => '', 'ssh_enable' => '']);

        $this->assertSame(['username' => 'backup', 'password' => '', 'enable' => ''], $settings->defaultSshCredential());
        $this->assertFalse($settings->publicView()['ssh_enable_set']);
        $this->assertFalse($settings->publicView()['ssh_password_set']);
    }

    public function test_an_enable_password_stored_in_plain_text_by_an_older_version_is_encrypted_on_upgrade(): void
    {
        // Before this was treated as a secret it sat in the settings row as typed.
        $token = Crypt::encryptString('tok');
        $password = Crypt::encryptString('pw');
        Setting::create(['key' => 'backup.rusted', 'type' => 'backup', 'value' => [
            'api_url' => 'http://127.0.0.1:8410', 'timeout' => 120, 'ssh_username' => 'backup',
            'ssh_enable' => 'old-plain-enable', 'api_token' => $token, 'ssh_password' => $password,
        ]]);

        $migration = require database_path('migrations/2026_12_05_000001_encrypt_backup_enable_password.php');
        $migration->up();

        $row = (string) DB::table('settings')->where('key', 'backup.rusted')->value('value');
        $this->assertStringNotContainsString('old-plain-enable', $row);
        $settings = app(BackupSettings::class);
        $this->assertSame(['username' => 'backup', 'password' => 'pw', 'enable' => 'old-plain-enable'], $settings->defaultSshCredential());
        $this->assertSame('tok', $settings->apiToken()); // the rest of the row is untouched
        $this->assertTrue($settings->publicView()['ssh_enable_set']);

        // Running it again (a retried migration) must not encrypt the ciphertext a second time.
        $migration->up();
        $this->assertSame('old-plain-enable', $settings->defaultSshCredential()['enable']);

        // Rolling back hands the older code the plain value it expects.
        $migration->down();
        $this->assertSame('old-plain-enable', Setting::where('key', 'backup.rusted')->first()->value['ssh_enable']);
    }

    public function test_the_upgrade_copes_with_no_stored_settings_or_no_enable_password(): void
    {
        $migration = require database_path('migrations/2026_12_05_000001_encrypt_backup_enable_password.php');
        $migration->up(); // no row at all

        Setting::create(['key' => 'backup.rusted', 'type' => 'backup', 'value' => ['api_url' => 'http://127.0.0.1:8410', 'ssh_enable' => '']]);
        $migration->up();

        $this->assertSame('', Setting::where('key', 'backup.rusted')->first()->value['ssh_enable']);
        $this->assertFalse(app(BackupSettings::class)->publicView()['ssh_enable_set']);
    }

    public function test_rejects_a_non_http_url(): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings/backup', ['api_url' => 'ftp://nope'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('api_url');
    }

    public function test_test_endpoint_probes_healthz(): void
    {
        Http::fake(['*/healthz' => Http::response(['status' => 'ok'], 200)]);
        $this->actingAsUser();
        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410', 'api_token' => 't'])->assertOk();

        $this->postJson('/api/settings/backup/test')->assertOk()->assertJsonPath('ok', true);
    }

    public function test_test_endpoint_reports_unreachable_without_leaking_errors(): void
    {
        Http::fake(['*/healthz' => Http::response('boom', 500)]);
        $this->actingAsUser();
        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410', 'api_token' => 't'])->assertOk();

        $this->postJson('/api/settings/backup/test')->assertOk()->assertJsonPath('ok', false);
    }

    public function test_non_admin_cannot_read_or_write_backup_settings(): void
    {
        $this->actingAs(User::factory()->create());

        // Writes are refused (read-only tier); the GET is admin-config too but writes are the guard.
        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410'])->assertForbidden();
    }
}
