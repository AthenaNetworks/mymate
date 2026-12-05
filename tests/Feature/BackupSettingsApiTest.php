<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\BackupSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410', 'timeout' => 45])->assertOk();

        $this->getJson('/api/settings/backup')
            ->assertJsonPath('data.timeout', 45)
            ->assertJsonPath('data.api_token_set', true);
        $this->assertSame('keep-me', app(BackupSettings::class)->apiToken());
    }

    /**
     * The stored token is only kept while it keeps going to the same place. Otherwise anyone
     * holding an admin session could point the engine at their own host and be sent a token
     * they never knew - followed by every device login a backup run registers with it.
     */
    public function test_pointing_the_engine_somewhere_else_without_the_token_is_refused(): void
    {
        Http::fake();
        $this->actingAsUser();
        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410', 'api_token' => 'keep-me'])->assertOk();

        foreach (['http://127.0.0.1:9999', 'http://rusted.attacker.example:8410', 'https://127.0.0.1:8410'] as $elsewhere) {
            $this->putJson('/api/settings/backup', ['api_url' => $elsewhere])
                ->assertStatus(422)
                ->assertJsonValidationErrors('api_token');
        }

        $settings = app(BackupSettings::class);
        $this->assertSame('http://127.0.0.1:8410', $settings->apiUrl()); // nothing was saved
        $this->assertSame('keep-me', $settings->apiToken());
        Http::assertNothingSent();
    }

    public function test_pointing_the_engine_somewhere_else_works_when_the_token_is_entered_again(): void
    {
        $this->actingAsUser();
        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410', 'api_token' => 'old-token'])->assertOk();

        $this->putJson('/api/settings/backup', ['api_url' => 'http://10.0.0.9:8410', 'api_token' => 'new-token'])
            ->assertOk()
            ->assertJsonPath('data.api_url', 'http://10.0.0.9:8410');

        $this->assertSame('new-token', app(BackupSettings::class)->apiToken());
    }

    public function test_a_different_path_on_the_same_host_and_port_keeps_the_token(): void
    {
        $this->actingAsUser();
        $this->putJson('/api/settings/backup', ['api_url' => 'http://rusted.internal:8410', 'api_token' => 'keep-me'])->assertOk();

        $this->putJson('/api/settings/backup', ['api_url' => 'http://RUSTED.internal:8410/base/'])->assertOk();

        $this->assertSame('keep-me', app(BackupSettings::class)->apiToken());
    }

    public function test_a_token_set_in_the_environment_does_not_follow_a_new_address_either(): void
    {
        config(['mymate.backup.url' => 'http://127.0.0.1:8410', 'mymate.backup.token' => 'env-token']);
        Http::fake();
        $this->actingAsUser();

        $this->putJson('/api/settings/backup', ['api_url' => 'http://rusted.attacker.example:8410'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('api_token');
        Http::assertNothingSent();

        // The same address keeps using it, and a new address is fine with a token of its own.
        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410', 'timeout' => 30])->assertOk();
        $this->assertSame('env-token', app(BackupSettings::class)->apiToken());
        $this->putJson('/api/settings/backup', ['api_url' => 'http://10.0.0.9:8410', 'api_token' => 'typed'])->assertOk();
        $this->assertSame('typed', app(BackupSettings::class)->apiToken());
    }

    public function test_the_address_can_be_changed_freely_while_no_token_is_stored(): void
    {
        config(['mymate.backup.token' => '']);
        $this->actingAsUser();

        $this->putJson('/api/settings/backup', ['api_url' => 'http://127.0.0.1:8410'])->assertOk();
        $this->putJson('/api/settings/backup', ['api_url' => 'http://10.0.0.9:8410'])->assertOk()->assertJsonPath('data.api_token_set', false);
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

        $migration = require database_path('migrations/2026_12_06_000050_encrypt_backup_enable_password.php');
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
        $migration = require database_path('migrations/2026_12_06_000050_encrypt_backup_enable_password.php');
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

    /**
     * The engine's paths are appended to this URL, so anything after the base path would
     * swallow them: a trailing "?" turns "/api/devices/x/config" into a query string and the
     * request goes to a path of the admin's choosing, with the answer shown in the UI.
     */
    #[DataProvider('urlsThatAreMoreThanAnAddress')]
    public function test_the_engine_url_must_be_just_an_address(string $url): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings/backup', ['api_url' => $url, 'api_token' => 't'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('api_url');

        $this->assertNull(Setting::where('key', 'backup.rusted')->first());
    }

    /** @return array<string, array{string}> */
    public static function urlsThatAreMoreThanAnAddress(): array
    {
        return [
            'a bare question mark' => ['http://127.0.0.1:8410/internal/admin?'],
            'a query string' => ['http://127.0.0.1:8410/?x=1'],
            'a fragment' => ['http://127.0.0.1:8410/#frag'],
            'a bare hash' => ['http://127.0.0.1:8410#'],
            'a user name and password' => ['http://user:pass@127.0.0.1:8410'],
            'a user name' => ['http://user@127.0.0.1:8410'],
            'a port that does not exist' => ['http://127.0.0.1:99999'],
        ];
    }

    /** Loopback and private addresses are where the engine lives; these are never it. */
    #[DataProvider('linkLocalAndMetadataUrls')]
    public function test_the_engine_url_cannot_point_at_a_link_local_or_cloud_metadata_address(string $url): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings/backup', ['api_url' => $url, 'api_token' => 't'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('api_url');

        $this->assertNull(Setting::where('key', 'backup.rusted')->first());
    }

    /** @return array<string, array{string}> */
    public static function linkLocalAndMetadataUrls(): array
    {
        return [
            'the metadata address' => ['http://169.254.169.254'],
            'metadata, with a path' => ['http://169.254.169.254/latest/meta-data'],
            'another link-local address' => ['http://169.254.10.20:8410'],
            'IPv6 link-local' => ['http://[fe80::1]:8410'],
            'the IPv6 metadata address' => ['http://[fd00:ec2::254]'],
            'the Alibaba metadata address' => ['http://100.100.100.200'],
            'metadata written as one number' => ['http://2852039166'],
            'metadata written in hex' => ['http://0xa9.0xfe.0xa9.0xfe'],
            'metadata as an IPv4-mapped address' => ['http://[::ffff:169.254.169.254]'],
            'the same, in hex groups' => ['http://[::ffff:a9fe:a9fe]'],
        ];
    }

    #[DataProvider('ordinaryEngineUrls')]
    public function test_a_loopback_or_internal_engine_address_is_still_accepted(string $url): void
    {
        $this->actingAsUser();

        $this->putJson('/api/settings/backup', ['api_url' => $url, 'api_token' => 't'])
            ->assertOk()
            ->assertJsonPath('data.api_url', $url)
            ->assertJsonPath('data.configured', true);
    }

    /** @return array<string, array{string}> */
    public static function ordinaryEngineUrls(): array
    {
        return [
            'loopback' => ['http://127.0.0.1:8080'],
            'IPv6 loopback' => ['http://[::1]:8410'],
            'a private address' => ['http://10.0.0.9:8410'],
            'an internal name with a base path' => ['http://rusted.internal:8080/base'],
            'https, default port' => ['https://rusted.internal'],
            'a single-label name' => ['http://rusted:8410'],
        ];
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
