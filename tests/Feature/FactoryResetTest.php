<?php

namespace Tests\Feature;

use App\Actions\System\FactoryReset;
use App\Models\CommandRun;
use App\Models\CommandTemplate;
use App\Models\Credential;
use App\Models\Device;
use App\Models\Graph;
use App\Models\ImageAsset;
use App\Models\RouterosPackage;
use App\Models\Setting;
use App\Models\Site;
use App\Models\SiteLink;
use App\Models\User;
use App\Models\UserGroup;
use App\Support\BackupSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class FactoryResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_wipes_monitoring_data_and_operators_but_keeps_admins(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $operator = User::factory()->create(['is_admin' => false]);
        Device::factory()->count(3)->create();

        (new FactoryReset)();

        $this->assertDatabaseCount('devices', 0);
        $this->assertDatabaseHas('users', ['id' => $admin->id]);
        $this->assertDatabaseMissing('users', ['id' => $operator->id]);

        // A usable default map must remain - the app places new devices on it and the map view
        // targets it, so a reset that left zero maps would strand the map page.
        $this->assertDatabaseHas('maps', ['is_default' => true]);
        $this->assertSame(1, \App\Models\Map::count());
    }

    public function test_endpoint_is_admin_only_and_password_confirmed(): void
    {
        // The User model 'hashed' cast hashes this on set - pass it plain, not pre-hashed.
        $admin = User::factory()->create(['is_admin' => true, 'password' => 'correct-horse']);
        $operator = User::factory()->create(['is_admin' => false]);
        Device::factory()->count(2)->create();

        // Non-admin can't reach it at all.
        $this->actingAs($operator)->postJson('/api/system/factory-reset', ['password' => 'whatever'])->assertForbidden();

        // Admin with the wrong password is rejected, data untouched.
        $this->actingAs($admin)->postJson('/api/system/factory-reset', ['password' => 'nope'])->assertStatus(422);
        $this->assertDatabaseCount('devices', 2);

        // Admin with the right password wipes the fleet.
        $this->actingAs($admin)->postJson('/api/system/factory-reset', ['password' => 'correct-horse'])->assertOk();
        $this->assertDatabaseCount('devices', 0);
    }

    // --- The backup engine (Rusted) -----------------------------------------
    // Device configs and the SSH logins used to fetch them live in the Rusted sidecar under
    // "mymate-{device id}" / "mymate-cred-{credential id}" / "mymate-default". A reset that
    // promises every device, credential and all history is gone has to clear those too.

    private function configureEngine(): void
    {
        config()->set('mymate.backup.url', 'http://127.0.0.1:8410');
        config()->set('mymate.backup.token', 'test-token');
    }

    /**
     * A stand-in Rusted holding the given devices (name => stored config versions) and
     * credentials. It answers the way the real one does: lists, 404 for names it doesn't know,
     * and it forgets what is deleted. While $down is true it refuses connections instead.
     *
     * @param  array<string, list<array<string,string>>>  $devices
     * @param  list<string>  $credentials
     */
    private function fakeRusted(array &$devices, array &$credentials, bool &$down = false): void
    {
        Http::fake(function (Request $request) use (&$devices, &$credentials, &$down) {
            if ($down) {
                throw new ConnectionException('Connection refused');
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            $method = $request->method();

            if ($path === '/api/devices' && $method === 'GET') {
                return Http::response(array_map(fn ($name) => ['name' => $name, 'group' => 'mymate'], array_keys($devices)));
            }
            if ($path === '/api/credentials' && $method === 'GET') {
                return Http::response(array_map(fn ($name) => ['name' => $name, 'username' => 'admin', 'has_password' => true], $credentials));
            }
            if (preg_match('#^/api/credentials/([^/]+)$#', $path, $m) && $method === 'DELETE') {
                if (! in_array($m[1], $credentials, true)) {
                    return Http::response(['error' => 'not found'], 404);
                }
                $credentials = array_values(array_diff($credentials, [$m[1]]));

                return Http::response(['status' => 'deleted']);
            }
            if (preg_match('#^/api/devices/([^/]+)(/versions|/history|/config)?$#', $path, $m)) {
                if (! isset($devices[$m[1]])) {
                    return Http::response(['error' => 'not found'], 404);
                }
                if ($method === 'DELETE') {
                    unset($devices[$m[1]]);

                    return Http::response(['status' => 'deleted']);
                }

                return ($m[2] ?? '') === '/config'
                    ? Http::response("/ppp secret add name=old-customer password=hunter2\n")
                    : Http::response($devices[$m[1]]);
            }

            return Http::response(['error' => 'not found'], 404);
        });
    }

    public function test_reset_removes_my_mates_devices_and_logins_from_the_backup_engine(): void
    {
        $this->configureEngine();
        User::factory()->admin()->create();
        $device = Device::factory()->create(['backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros']);

        $devices = [
            "mymate-{$device->id}" => [],
            'mymate-999' => [],  // registered once, then its device was deleted
            'core-switch' => [], // somebody else's entry in the same engine
        ];
        $credentials = ['mymate-cred-4', 'mymate-default', 'librenms-ssh'];
        $this->fakeRusted($devices, $credentials);

        app(FactoryReset::class)();

        // Everything in My Mate's own namespace went; nothing else was touched.
        $this->assertSame(['core-switch'], array_keys($devices));
        $this->assertSame(['librenms-ssh'], $credentials);

        // Devices first: Rusted refuses to delete a login one of its devices still points at.
        $deletes = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn (Request $r) => $r->method() === 'DELETE')
            ->map(fn (Request $r) => (string) parse_url($r->url(), PHP_URL_PATH))->values();
        $lastDevice = $deletes->filter(fn ($p) => str_starts_with($p, '/api/devices/'))->keys()->max();
        $firstCredential = $deletes->filter(fn ($p) => str_starts_with($p, '/api/credentials/'))->keys()->min();
        $this->assertLessThan($firstCredential, $lastDevice);
    }

    public function test_a_device_added_after_a_reset_never_inherits_an_old_devices_backups(): void
    {
        $this->configureEngine();
        // The engine is unreachable during the resets, so it keeps what it was given.
        $devices = [];
        $credentials = [];
        $down = true;
        $this->fakeRusted($devices, $credentials, $down);

        // An install that has been reset before, then used: a device with stored configs.
        User::factory()->admin()->create();
        app(FactoryReset::class)();
        $admin = User::factory()->admin()->create();
        $old = Device::factory()->create(['backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros']);
        $oldCredential = Credential::factory()->ssh()->create();
        $devices["mymate-{$old->id}"] = [['commit' => 'abc1234', 'date' => '2026-07-10', 'subject' => 'backup old-customer-router']];

        app(FactoryReset::class)();
        $this->assertDatabaseCount('devices', 0);
        $this->assertArrayHasKey("mymate-{$old->id}", $devices);

        // The engine is back, still holding the old device's backups, when the next one is added.
        $down = false;
        $new = Device::factory()->create();
        $newCredential = Credential::factory()->ssh()->create();

        // None of it is served for the new device...
        $this->actingAs($admin);
        $this->getJson("/api/devices/{$new->id}/backups/versions")->assertOk()->assertJsonPath('data', []);
        $this->getJson("/api/devices/{$new->id}/backups")->assertOk()->assertJsonPath('data', []);
        $this->getJson("/api/devices/{$new->id}/backups/latest")->assertOk()->assertJsonPath('data.config', null);
        $this->getJson("/api/devices/{$new->id}/backups/config?commit=abc1234")->assertOk()->assertJsonPath('data.config', null);

        // ...because ids are not handed out again: to the engine it is a name it has never seen.
        $this->assertGreaterThan($old->id, $new->id);
        $this->assertGreaterThan($oldCredential->id, $newCredential->id);
    }

    public function test_reset_still_completes_when_the_backup_engine_is_down(): void
    {
        $this->configureEngine();
        User::factory()->admin()->create();
        Device::factory()->count(2)->create(['backup_enabled' => true]);
        Http::fake(['*' => fn () => throw new ConnectionException('Connection refused')]);

        app(FactoryReset::class)();

        $this->assertDatabaseCount('devices', 0);
        $this->assertDatabaseHas('maps', ['is_default' => true]);
    }

    public function test_reset_calls_nothing_when_the_backup_engine_is_not_configured(): void
    {
        config()->set('mymate.backup.token', '');
        Http::fake();
        User::factory()->admin()->create();
        Device::factory()->create(['backup_enabled' => true]);

        app(FactoryReset::class)();

        Http::assertNothingSent();
    }

    public function test_reset_clears_the_default_backup_ssh_login_but_keeps_the_engine_connection(): void
    {
        // "Every credential" includes the fallback SSH login kept in Settings. The engine's URL
        // and token are the install's own wiring, like the rest of the settings, and stay.
        Http::fake();
        User::factory()->admin()->create();
        $settings = app(BackupSettings::class);
        $settings->save([
            'api_url' => 'http://127.0.0.1:8410', 'timeout' => 60, 'api_token' => 'engine-token',
            'ssh_username' => 'backup', 'ssh_password' => 'ssh-secret', 'ssh_enable' => 'enable-secret',
        ]);
        $this->assertNotNull($settings->defaultSshCredential());

        app(FactoryReset::class)();

        $this->assertNull($settings->defaultSshCredential());
        $stored = Setting::where('key', 'backup.rusted')->firstOrFail()->value;
        $this->assertSame('', $stored['ssh_username']);
        $this->assertNull($stored['ssh_password']);
        $this->assertSame('', $stored['ssh_enable']);
        $this->assertSame('engine-token', $settings->apiToken());
        $this->assertSame('http://127.0.0.1:8410', $settings->apiUrl());
        $this->assertSame(60, $settings->timeout());
    }

    // --- Other leftovers ----------------------------------------------------

    public function test_reset_clears_sites_graphs_command_templates_and_the_image_library(): void
    {
        Storage::fake('local');
        $admin = User::factory()->admin()->create();

        $a = Site::factory()->create();
        $b = Site::factory()->create();
        SiteLink::create(['site_a_id' => $a->id, 'site_b_id' => $b->id]);
        Graph::factory()->create();
        Storage::disk('local')->put(ImageAsset::DIR.'/floorplan.png', 'png');
        ImageAsset::create(['name' => 'Floor plan', 'path' => ImageAsset::DIR.'/floorplan.png', 'mime' => 'image/png', 'version' => 'v1', 'width' => 1, 'height' => 1]);
        $template = CommandTemplate::create(['name' => 'Add user', 'command' => '/user add name=x password=y', 'created_by' => $admin->id]);
        CommandTemplate::create(['name' => 'Old one', 'command' => '/export', 'created_by' => $admin->id])->delete(); // soft-deleted

        // Uploaded Dude databases + extracted credential CSVs, and cached RouterOS packages.
        Storage::disk('local')->put('imports/'.Str::uuid().'/export/credentials.csv', 'admin,hunter2');
        Storage::disk('local')->put('routeros-packages/routeros-7.15-arm.npk', 'npk');
        RouterosPackage::factory()->create(['path' => 'routeros-packages/routeros-7.15-arm.npk']);

        // The audit trail of commands run survives, as does who may sign in and how.
        $run = CommandRun::create([
            'id' => (string) Str::uuid(), 'user_id' => $admin->id, 'user_name' => $admin->name, 'user_email' => $admin->email,
            'template_id' => $template->id, 'command' => '/system reboot', 'command_hash' => hash('sha256', '/system reboot'),
            'timeout_seconds' => 30, 'target_count' => 1, 'status' => 'completed',
        ]);
        $group = UserGroup::create(['name' => 'NOC']);

        app(FactoryReset::class)();

        foreach (['sites', 'site_links', 'graphs', 'image_assets', 'command_templates', 'routeros_packages'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->assertDatabaseHas('command_runs', ['id' => $run->id, 'template_id' => null, 'user_email' => $admin->email]);
        $this->assertDatabaseHas('user_groups', ['id' => $group->id]);
    }
}
