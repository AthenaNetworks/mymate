<?php

namespace Tests\Feature;

use App\Models\Credential;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CredentialApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_without_exposing_secrets(): void
    {
        $this->actingAsUser();
        Credential::factory()->create(['type' => 'snmp', 'snmp_community' => 's3cr3t-community', 'name' => 'Shared SNMP']);

        $res = $this->getJson('/api/credentials')->assertOk()->assertJsonCount(1, 'data');

        $this->assertStringNotContainsString('s3cr3t-community', json_encode($res->json()));
        $res->assertJsonPath('data.0.has_secret', true);
    }

    public function test_creates_a_credential_without_leaking_or_storing_plaintext(): void
    {
        $this->actingAsUser();

        $res = $this->postJson('/api/credentials', [
            'name' => 'RB-EDGE', 'type' => 'routeros', 'username' => 'admin', 'password' => 'p@ss-12345',
        ])->assertCreated();

        $this->assertStringNotContainsString('p@ss-12345', json_encode($res->json())); // not returned
        $row = DB::table('credentials')->where('name', 'RB-EDGE')->first();
        $this->assertStringNotContainsString('p@ss-12345', (string) $row->password); // encrypted at rest
    }

    public function test_update_keeps_the_existing_secret_when_blank(): void
    {
        $this->actingAsUser();
        $cred = Credential::factory()->create(['type' => 'routeros', 'username' => 'admin', 'password' => 'orig-secret']);

        $this->putJson("/api/credentials/{$cred->id}", ['name' => 'Renamed', 'password' => ''])
            ->assertOk()->assertJsonPath('data.name', 'Renamed');

        $this->assertSame('orig-secret', $cred->fresh()->password); // unchanged (write-only blank = keep)
    }

    public function test_validates_required_secret_by_type(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/credentials', ['name' => 'X', 'type' => 'snmp'])
            ->assertStatus(422)->assertJsonValidationErrors(['snmp_community']);
    }

    public function test_creates_an_ssh_credential_for_backups(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/credentials', [
            'name' => 'Backup SSH', 'type' => 'ssh', 'username' => 'backup', 'password' => 'sup3r-secret-1',
        ])
            ->assertCreated()
            ->assertJsonPath('data.type', 'ssh')
            ->assertJsonPath('data.has_secret', true);

        // SSH needs a username + a password OR a key.
        $this->postJson('/api/credentials', ['name' => 'Y', 'type' => 'ssh'])
            ->assertStatus(422)->assertJsonValidationErrors(['username', 'password']);
    }

    public function test_creates_an_ssh_credential_with_a_private_key_and_no_password(): void
    {
        $this->actingAsUser();
        $key = "-----BEGIN OPENSSH PRIVATE KEY-----\nAAAAsecretkeymaterial\n-----END OPENSSH PRIVATE KEY-----";

        $res = $this->postJson('/api/credentials', [
            'name' => 'Key SSH', 'type' => 'ssh', 'username' => 'backup', 'private_key' => $key,
        ])
            ->assertCreated()
            ->assertJsonPath('data.has_secret', true)
            ->assertJsonPath('data.has_private_key', true);

        // The key is never returned in the API payload.
        $res->assertDontSee('secretkeymaterial');

        $credential = \App\Models\Credential::firstOrFail();
        $this->assertSame($key, $credential->private_key); // round-trips through the encrypted cast
        // ...and is stored encrypted, not as plaintext.
        $raw = \Illuminate\Support\Facades\DB::table('credentials')->where('id', $credential->id)->value('private_key');
        $this->assertNotSame($key, $raw);
    }

    public function test_update_keeps_the_existing_private_key_when_blank(): void
    {
        $this->actingAsUser();
        $credential = \App\Models\Credential::factory()->create([
            'type' => 'ssh', 'username' => 'backup', 'password' => null, 'private_key' => 'KEEP-ME',
        ]);

        $this->putJson("/api/credentials/{$credential->id}", ['name' => 'Renamed', 'private_key' => ''])
            ->assertOk();

        $this->assertSame('KEEP-ME', $credential->fresh()->private_key);
    }

    public function test_deletes_a_credential(): void
    {
        $this->actingAsUser();
        $cred = Credential::factory()->create();

        $this->deleteJson("/api/credentials/{$cred->id}")->assertNoContent();
        $this->assertDatabaseMissing('credentials', ['id' => $cred->id]);
    }

    /** Make the Rusted backup engine look configured (URL + token). */
    private function configureBackupEngine(): void
    {
        config()->set('mymate.backup.url', 'http://127.0.0.1:8410');
        config()->set('mymate.backup.token', 'test-token');
    }

    public function test_deleting_a_credential_removes_the_login_pushed_to_the_backup_engine(): void
    {
        // Backups push the SSH login to Rusted as "mymate-cred-{id}"; it must go with the credential.
        $this->configureBackupEngine();
        Http::fake(['*' => Http::response(['status' => 'deleted'], 200)]);
        $this->actingAsUser();
        $cred = Credential::factory()->ssh()->create();

        $this->deleteJson("/api/credentials/{$cred->id}")->assertNoContent();

        $this->assertDatabaseMissing('credentials', ['id' => $cred->id]);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/api/credentials/mymate-cred-'.$cred->id));
        Http::assertSentCount(1);
    }

    public function test_a_login_rusted_will_not_delete_yet_is_blanked_instead(): void
    {
        // Rusted refuses to delete a credential one of its devices still points at (until that
        // device is next registered with another login). The secret must not stay there meanwhile.
        $this->configureBackupEngine();
        Http::fake([
            '*/api/credentials/*' => Http::response(['error' => 'credential "mymate-cred-1" is still used by 2 device(s)'], 400),
            '*/api/credentials' => Http::response(['status' => 'created'], 201),
        ]);
        $this->actingAsUser();
        $cred = Credential::factory()->ssh()->create(['private_key' => 'PRIVATE-KEY']);

        $this->deleteJson("/api/credentials/{$cred->id}")->assertNoContent();

        $this->assertDatabaseMissing('credentials', ['id' => $cred->id]);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/api/credentials')
            && $r['name'] === 'mymate-cred-'.$cred->id
            && $r['password'] === '' && $r['private_key'] === '' && $r['enable'] === ''
            && $r['username'] !== $cred->username);
    }

    public function test_a_credential_is_still_deleted_when_the_backup_engine_is_down(): void
    {
        $this->configureBackupEngine();
        Http::fake(['*' => fn () => throw new ConnectionException('Connection refused')]);
        $this->actingAsUser();
        $cred = Credential::factory()->ssh()->create();

        $this->deleteJson("/api/credentials/{$cred->id}")->assertNoContent();

        $this->assertDatabaseMissing('credentials', ['id' => $cred->id]);
    }

    public function test_deleting_a_credential_calls_nothing_when_backups_are_not_configured(): void
    {
        config()->set('mymate.backup.token', '');
        Http::fake();
        $this->actingAsUser();
        $cred = Credential::factory()->create();

        $this->deleteJson("/api/credentials/{$cred->id}")->assertNoContent();

        Http::assertNothingSent();
    }

    public function test_requires_authentication(): void
    {
        Credential::factory()->create();

        $this->getJson('/api/credentials')->assertUnauthorized();
    }
}
