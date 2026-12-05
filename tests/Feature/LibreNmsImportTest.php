<?php

namespace Tests\Feature;

use App\Actions\Import\ImportFromLibreNms;
use App\Enums\PollMethod;
use App\Models\Credential;
use App\Models\Device;
use App\Models\User;
use App\Services\Import\LibreNms\LibreNmsApiSource;
use App\Services\Import\LibreNms\LibreNmsSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LibreNmsImportTest extends TestCase
{
    use RefreshDatabase;

    private function device(string $ip, array $over = []): array
    {
        return array_merge([
            'hostname' => $ip, 'ip' => $ip, 'snmp_community' => null, 'snmp_version' => 'v2c',
            'os' => null, 'hardware' => null, 'serial' => null, 'sysname' => null, 'disabled' => false,
        ], $over);
    }

    private function source(array $devices, array $maps = []): LibreNmsSource
    {
        return new class($devices, $maps) implements LibreNmsSource
        {
            public function __construct(private array $d, private array $m) {}

            public function devices(): array
            {
                return $this->d;
            }

            public function maps(): array
            {
                return $this->m;
            }
        };
    }

    public function test_imports_devices_and_dedupes_a_credential_per_community(): void
    {
        $source = $this->source([
            $this->device('10.0.0.1', ['snmp_community' => 'public', 'os' => 'routeros', 'hardware' => 'RB750', 'sysname' => 'r1']),
            $this->device('10.0.0.2', ['snmp_community' => 'public', 'os' => 'ios', 'sysname' => 'r2']),
        ]);

        $summary = app(ImportFromLibreNms::class)($source, ['import_credentials' => true]);

        $this->assertSame(2, $summary['devices']['created']);
        $this->assertSame(1, $summary['credentials']); // one shared "public" credential
        $this->assertSame(1, Credential::count());

        $d = Device::where('mgmt_ip', '10.0.0.1')->firstOrFail();
        $this->assertSame('r1', $d->name);
        $this->assertSame('MikroTik', $d->vendor);
        $this->assertSame(PollMethod::Snmp, $d->poll_method);
    }

    public function test_an_imported_community_never_ends_up_in_the_credential_name(): void
    {
        // The API import with "import credentials" on: LibreNMS hands back each device's community.
        Http::fake(['*/api/v0/devices' => Http::response(['devices' => [
            ['hostname' => 'sw1', 'ip' => '10.0.0.5', 'community' => 'S3cretComm'],
            ['hostname' => 'sw2', 'ip' => '10.0.0.6', 'community' => 'OtherComm9'],
        ]])]);
        $this->actingAsUser();
        $this->postJson('/api/imports/librenms', ['driver' => 'api', 'base_url' => 'http://librenms.example', 'token' => 'T', 'import_credentials' => true])
            ->assertOk()->assertJsonPath('data.credentials', 2);

        // A read-only operator can list credentials, and the name is neither encrypted nor hidden
        // (it is also what the discovery queue shows for a matched credential) - so it must not
        // carry the secret.
        $this->actingAs(User::factory()->create());
        $list = $this->getJson('/api/credentials')->assertOk()->assertJsonCount(2, 'data');
        $this->assertStringNotContainsString('S3cretComm', $list->getContent());
        $this->assertStringNotContainsString('OtherComm9', $list->getContent());

        // Nor may it sit unencrypted in the database: neutral, numbered names instead.
        $this->assertSame(['LibreNMS SNMP 1', 'LibreNMS SNMP 2'], Credential::orderBy('id')->pluck('name')->all());
        $this->assertSame('S3cretComm', Credential::orderBy('id')->firstOrFail()->snmp_community);
    }

    public function test_reimport_reuses_the_credential_holding_the_same_community(): void
    {
        $source = $this->source([
            $this->device('10.0.0.1', ['snmp_community' => 'alpha']),
            $this->device('10.0.0.2', ['snmp_community' => 'bravo']),
        ]);
        app(ImportFromLibreNms::class)($source, ['import_credentials' => true]);

        // The operator renames one and deletes nothing; a second run adds one new community.
        $alpha = Credential::where('name', 'LibreNMS SNMP 1')->firstOrFail();
        $alpha->update(['name' => 'Core switches']);

        $again = $this->source([
            $this->device('10.0.0.1', ['snmp_community' => 'alpha']),
            $this->device('10.0.0.2', ['snmp_community' => 'bravo']),
            $this->device('10.0.0.3', ['snmp_community' => 'charlie']),
        ]);
        $summary = app(ImportFromLibreNms::class)($again, ['import_credentials' => true]);

        // Matched by the (decrypted) community, not by name: only "charlie" is new, and it takes
        // the next free number rather than clashing with "LibreNMS SNMP 2".
        $this->assertSame(1, $summary['credentials']);
        $this->assertSame(3, Credential::count());
        $this->assertSame($alpha->id, Device::where('mgmt_ip', '10.0.0.1')->value('credential_id'));
        $this->assertSame(
            ['Core switches', 'LibreNMS SNMP 2', 'LibreNMS SNMP 3'],
            Credential::orderBy('id')->pluck('name')->all(),
        );
        $this->assertSame('charlie', Credential::where('name', 'LibreNMS SNMP 3')->firstOrFail()->snmp_community);
    }

    public function test_migration_renames_credentials_still_named_after_their_community(): void
    {
        $snmp = fn (string $name, string $community): Credential => Credential::create(['name' => $name, 'type' => 'snmp', 'snmp_community' => $community]);

        $leaky = $snmp('LibreNMS: S3cretComm', 'S3cretComm');
        $second = $snmp('LibreNMS: OtherComm9', 'OtherComm9');
        $renamed = $snmp('Core switches', 'public');            // the operator already renamed it
        $unrelated = $snmp('LibreNMS: head office', 'h0-comm'); // same prefix, not its community
        $neutral = $snmp('LibreNMS SNMP 4', 'already-neutral'); // made by a newer import
        // A row this APP_KEY can't decrypt: skipped, and it must not fail the migration.
        $undecryptable = $snmp('LibreNMS: lost', 'lost');
        DB::table('credentials')->where('id', $undecryptable->id)->update(['snmp_community' => 'not-an-encrypted-payload']);

        $migration = require database_path('migrations/2026_12_06_000051_rename_librenms_credentials.php');
        $migration->up();

        $names = fn (): array => DB::table('credentials')->orderBy('id')->pluck('name', 'id')->all();
        $expected = [
            $leaky->id => 'LibreNMS SNMP 5',
            $second->id => 'LibreNMS SNMP 6',
            $renamed->id => 'Core switches',
            $unrelated->id => 'LibreNMS: head office',
            $neutral->id => 'LibreNMS SNMP 4',
            $undecryptable->id => 'LibreNMS: lost',
        ];
        $this->assertSame($expected, $names());
        $this->assertSame('S3cretComm', $leaky->fresh()->snmp_community); // only the name changed

        // Safe to run again, and there is nothing to roll back.
        $migration->up();
        $migration->down();
        $this->assertSame($expected, $names());
    }

    public function test_applies_one_credential_to_all_devices(): void
    {
        $cred = Credential::factory()->create();
        $source = $this->source([$this->device('10.0.0.1'), $this->device('10.0.0.2')]);

        app(ImportFromLibreNms::class)($source, ['credential_id' => $cred->id]);

        $this->assertSame($cred->id, Device::where('mgmt_ip', '10.0.0.1')->value('credential_id'));
        $this->assertSame($cred->id, Device::where('mgmt_ip', '10.0.0.2')->value('credential_id'));
    }

    public function test_maps_specific_devices_to_credentials(): void
    {
        $a = Credential::factory()->create();
        $b = Credential::factory()->create();
        $source = $this->source([$this->device('10.0.0.1'), $this->device('10.0.0.2')]);

        app(ImportFromLibreNms::class)($source, ['credential_map' => ['10.0.0.1' => $a->id, '10.0.0.2' => $b->id]]);

        $this->assertSame($a->id, Device::where('mgmt_ip', '10.0.0.1')->value('credential_id'));
        $this->assertSame($b->id, Device::where('mgmt_ip', '10.0.0.2')->value('credential_id'));
    }

    public function test_imports_maps_with_positions(): void
    {
        $source = $this->source(
            [$this->device('10.0.0.1', ['snmp_community' => 'public'])],
            [['name' => 'Core', 'nodes' => [['ip' => '10.0.0.1', 'hostname' => 'r1', 'x' => 120.0, 'y' => 240.0, 'label' => 'r1']]]],
        );

        $summary = app(ImportFromLibreNms::class)($source, ['import_credentials' => true, 'import_maps' => true]);

        $this->assertSame(1, $summary['maps']);
        $this->assertSame(1, $summary['positions']);
        $device = Device::where('mgmt_ip', '10.0.0.1')->firstOrFail();
        $this->assertDatabaseHas('device_map_positions', ['device_id' => $device->id, 'x' => 120, 'y' => 240]);
    }

    public function test_skips_a_device_without_a_usable_ip(): void
    {
        $source = $this->source([$this->device('dns-only', ['ip' => null, 'hostname' => 'dns-only.example'])]);

        $summary = app(ImportFromLibreNms::class)($source, []);

        $this->assertSame(1, $summary['devices']['skipped']);
        $this->assertSame(0, Device::count());
    }

    public function test_reimport_updates_rather_than_duplicates(): void
    {
        $source = $this->source([$this->device('10.0.0.1', ['sysname' => 'first'])]);
        app(ImportFromLibreNms::class)($source, []);

        $again = $this->source([$this->device('10.0.0.1', ['sysname' => 'renamed'])]);
        $summary = app(ImportFromLibreNms::class)($again, []);

        $this->assertSame(1, $summary['devices']['updated']);
        $this->assertSame(1, Device::count());
        $this->assertSame('renamed', Device::where('mgmt_ip', '10.0.0.1')->value('name'));
    }

    public function test_api_source_parses_devices(): void
    {
        Http::fake(['*/api/v0/devices' => Http::response([
            'status' => 'ok',
            'devices' => [['hostname' => 'sw1', 'ip' => '10.0.0.5', 'os' => 'ios', 'hardware' => 'C3560', 'sysName' => 'sw1', 'disabled' => 0]],
        ])]);

        $devices = (new LibreNmsApiSource('http://librenms.example', 'TOKEN'))->devices();

        $this->assertCount(1, $devices);
        $this->assertSame('10.0.0.5', $devices[0]['ip']);
        $this->assertSame('sw1', $devices[0]['sysname']);
    }

    public function test_preview_and_import_endpoints_for_the_api(): void
    {
        Http::fake(['*/api/v0/devices' => Http::response(['devices' => [['hostname' => 'sw1', 'ip' => '10.0.0.5']]])]);
        $this->actingAsUser();
        $cred = Credential::factory()->create();

        $this->postJson('/api/imports/librenms/preview', ['driver' => 'api', 'base_url' => 'http://librenms.example', 'token' => 'T'])
            ->assertOk()->assertJsonPath('data.device_count', 1);

        $this->postJson('/api/imports/librenms', ['driver' => 'api', 'base_url' => 'http://librenms.example', 'token' => 'T', 'credential_id' => $cred->id])
            ->assertOk()->assertJsonPath('data.devices.created', 1);

        $this->assertSame($cred->id, Device::where('mgmt_ip', '10.0.0.5')->value('credential_id'));
    }
}
