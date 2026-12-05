<?php

namespace Tests\Feature;

use App\Actions\Import\ImportDudeDatabase;
use App\Enums\ImportMode;
use App\Enums\PollMethod;
use App\Exceptions\ImportCancelled;
use App\Models\Credential;
use App\Models\Device;
use App\Models\ImportRun;
use App\Models\Link;
use App\Models\Map;
use App\Models\NetworkInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The CSV -> My Mate conversion (FR-Dude). Runs ImportDudeDatabase against small
 * fixture CSVs (no Python/SQLite needed) so the mapping + upsert/fresh/cancel
 * behaviour is exercised directly.
 */
class DudeImportTest extends TestCase
{
    use RefreshDatabase;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fixtures = base_path('tests/Fixtures/dude-export');
        // Chart fixture timestamps sit just inside the "raw < 7d" band relative to this.
        Carbon::setTestNow('2026-06-22 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function doImport(ImportMode $mode = ImportMode::Upsert, bool $history = true): array
    {
        $run = ImportRun::create([
            'original_filename' => 'dude.db',
            'stored_path' => 'imports/x/dude.db',
            'mode' => $mode->value,
            'include_history' => $history,
            'status' => 'importing',
        ]);

        return app(ImportDudeDatabase::class)($run, $this->fixtures);
    }

    public function test_upsert_imports_the_full_topology(): void
    {
        $summary = $this->doImport();

        // Devices: 3 imported, keyed by mgmt_ip; parent + type + poll method mapped.
        $this->assertSame(3, Device::count());
        $router = Device::where('mgmt_ip', '10.0.0.1')->firstOrFail();
        $switch = Device::where('mgmt_ip', '10.0.0.2')->firstOrFail();
        $apiOnly = Device::where('mgmt_ip', '10.0.0.3')->firstOrFail();
        $this->assertSame('router', $router->device_type->value);
        $this->assertSame('switch', $switch->device_type->value);
        $this->assertSame($router->id, $switch->parent_device_id);

        // Poll method: SNMP when a working community exists, RouterOS when SNMP disabled.
        $this->assertSame(PollMethod::Snmp, $router->poll_method);
        $this->assertSame(PollMethod::RouterOs, $apiOnly->poll_method);

        // Credentials: one SNMP (from the profile) + one RouterOS (deduped login).
        $this->assertTrue(Credential::where('type', 'snmp')->where('name', 'v2-public')->exists());
        $this->assertTrue(Credential::where('type', 'routeros')->exists());
        $this->assertSame('public', Credential::where('name', 'v2-public')->first()->snmp_community);

        // Interfaces: the monitored ones (real if_index + speed).
        $ether1 = NetworkInterface::where('device_id', $router->id)->where('if_index', 1)->firstOrFail();
        $this->assertSame(1000, $ether1->speed_mbps); // 1e9 bps -> 1000 Mbps

        // Links: the monitored link (real A interface + stub peer) plus one plain link from an
        // unmonitored map line (switch-b <-> api-only). The already-monitored 100<->200 map line
        // is skipped, so 2 links total, not 3.
        $this->assertSame(2, Link::count());
        $link = Link::whereNotNull('a_interface_id')->firstOrFail();
        $this->assertSame($ether1->id, $link->a_interface_id);
        $stub = NetworkInterface::find($link->b_interface_id);
        $this->assertSame($switch->id, $stub->device_id);
        $this->assertGreaterThanOrEqual(1_000_000, $stub->if_index); // stub index space

        // Map + placement + legacy map_x/y mirror (coords are normalised, not raw).
        $this->assertTrue(Map::where('name', 'Main')->exists());
        $this->assertDatabaseHas('device_map_positions', ['device_id' => $router->id]);
        $this->assertNotNull($router->fresh()->map_x);

        // Outage (closed, duration applied).
        $this->assertDatabaseHas('outages', ['device_id' => $router->id, 'duration_s' => 120]);

        // History: tx->bps_out, rx->bps_in half-rows for ether1 (2 ts x 2 dir = 4 rows).
        $samples = DB::table('interface_samples')->where('interface_id', $ether1->id)->get();
        $this->assertCount(4, $samples);
        $this->assertSame(4, $summary['history']['samples']);
        // util_in computed against 1000 Mbps: 250 Mbps / 1000 Mbps = 25%.
        $rx = DB::table('interface_samples')->where('interface_id', $ether1->id)->whereNotNull('bps_in')->first();
        $this->assertEqualsWithDelta(25.0, (float) $rx->util_in, 0.01);

        // Live util columns are seeded from the latest sample so the imported link shows
        // throughput immediately (latest rx=200 Mbps -> 20%, tx=400 Mbps -> 40% of 1000).
        $ether1->refresh();
        $this->assertEqualsWithDelta(20.0, (float) $ether1->util_in, 0.01);
        $this->assertEqualsWithDelta(40.0, (float) $ether1->util_out, 0.01);
        $this->assertSame(1, $summary['history']['seeded_util']); // one interface seeded (both directions)
    }

    public function test_unmonitored_map_lines_become_plain_links(): void
    {
        $this->doImport();

        $switch = Device::where('mgmt_ip', '10.0.0.2')->firstOrFail();
        $apiOnly = Device::where('mgmt_ip', '10.0.0.3')->firstOrFail();

        // The drawn (but unmonitored) switch-b <-> api-only line is imported as a plain,
        // interface-less link so the map reflects the topology the operator actually drew.
        $plain = Link::where(fn ($q) => $q->where('a_device_id', $switch->id)->where('b_device_id', $apiOnly->id))
            ->orWhere(fn ($q) => $q->where('a_device_id', $apiOnly->id)->where('b_device_id', $switch->id))
            ->firstOrFail();
        $this->assertNull($plain->a_interface_id);
        $this->assertNull($plain->b_interface_id);

        // The 100<->200 map line duplicates the monitored link, so it's not added twice.
        $this->assertSame(2, Link::count());
    }

    public function test_placements_are_decompacted_so_nodes_do_not_overlap(): void
    {
        // The fixture packs 3 devices within ~30px (Dude icon spacing). After import
        // every pair must clear the My Mate node footprint (no AABB overlap).
        $this->doImport();

        $cfg = config('mymate.import.layout');
        $positions = DB::table('device_map_positions')->get(['x', 'y'])->all();
        $this->assertCount(3, $positions);

        for ($i = 0; $i < count($positions); $i++) {
            for ($j = $i + 1; $j < count($positions); $j++) {
                $dx = abs($positions[$i]->x - $positions[$j]->x);
                $dy = abs($positions[$i]->y - $positions[$j]->y);
                $this->assertTrue(
                    $dx >= $cfg['node_w'] || $dy >= $cfg['node_h'],
                    "nodes overlap: dx={$dx} dy={$dy} (need dx>={$cfg['node_w']} or dy>={$cfg['node_h']})",
                );
            }
        }
    }

    public function test_upsert_is_idempotent(): void
    {
        $this->doImport();
        $this->doImport();

        $this->assertSame(3, Device::count());
        // Monitored link + one plain link from the unmonitored map line; re-import adds neither.
        $this->assertSame(2, Link::count());
        $this->assertSame(1, Credential::where('name', 'v2-public')->count());
        // History re-imports add rows (append-only) - config stays stable, which is the contract.
    }

    public function test_fresh_mode_wipes_existing_config_first(): void
    {
        $stale = Device::create([
            'name' => 'old-device', 'mgmt_ip' => '192.0.2.99', 'poll_method' => 'snmp', 'status' => 'up',
        ]);

        $this->doImport(ImportMode::Fresh);

        $this->assertNull(Device::find($stale->id));
        $this->assertSame(3, Device::count());
        $this->assertFalse(Device::where('mgmt_ip', '192.0.2.99')->exists());
    }

    public function test_fresh_mode_removes_what_it_wiped_from_the_backup_engine(): void
    {
        // Backups live in the Rusted sidecar under "mymate-{device id}", with the SSH login as
        // "mymate-cred-{credential id}". Wiping the devices and credentials has to take those along.
        config()->set('mymate.backup.url', 'http://127.0.0.1:8410');
        config()->set('mymate.backup.token', 'test-token');

        $login = Credential::factory()->ssh()->create();
        $stale = Device::create([
            'name' => 'old-device', 'mgmt_ip' => '192.0.2.99', 'poll_method' => 'snmp', 'status' => 'up',
            'ssh_credential_id' => $login->id, 'backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros',
        ]);

        Http::fake([
            '*/api/devices' => Http::response([['name' => "mymate-{$stale->id}"], ['name' => 'mymate-999999'], ['name' => 'core-switch']]),
            '*/api/credentials' => Http::response([['name' => "mymate-cred-{$login->id}"], ['name' => 'mymate-default'], ['name' => 'librenms-ssh']]),
            '*' => Http::response(['status' => 'deleted']),
        ]);

        $this->doImport(ImportMode::Fresh);

        $deleted = collect(Http::recorded())->map(fn ($pair) => $pair[0])
            ->filter(fn ($r) => $r->method() === 'DELETE')
            ->map(fn ($r) => (string) parse_url($r->url(), PHP_URL_PATH))->values()->all();

        // Exactly the wiped device and login - not the default SSH login (Settings are kept),
        // not a name the wipe didn't cover, and nothing that isn't My Mate's.
        $this->assertSame(["/api/devices/mymate-{$stale->id}", "/api/credentials/mymate-cred-{$login->id}"], $deleted);
    }

    public function test_a_fresh_import_that_rolls_back_leaves_the_backup_engine_alone(): void
    {
        config()->set('mymate.backup.url', 'http://127.0.0.1:8410');
        config()->set('mymate.backup.token', 'test-token');
        Http::fake();

        $stale = Device::create([
            'name' => 'old-device', 'mgmt_ip' => '192.0.2.99', 'poll_method' => 'snmp', 'status' => 'up',
            'backup_enabled' => true, 'backup_driver' => 'mikrotik_routeros',
        ]);

        // No CSVs here, so the import fails right after the wipe, inside the transaction.
        $empty = sys_get_temp_dir().'/mymate-empty-export-'.uniqid();
        mkdir($empty);
        $run = ImportRun::create([
            'original_filename' => 'dude.db', 'stored_path' => 'imports/x/dude.db',
            'mode' => ImportMode::Fresh->value, 'include_history' => false, 'status' => 'importing',
        ]);

        try {
            app(ImportDudeDatabase::class)($run, $empty);
            $this->fail('The import should have failed.');
        } catch (\RuntimeException) {
            // expected
        } finally {
            rmdir($empty);
        }

        // The wipe was rolled back, so the device is still here - and so are its backups.
        $this->assertNotNull(Device::find($stale->id));
        Http::assertNothingSent();
    }

    public function test_upsert_refreshes_interface_speed_from_the_import(): void
    {
        // Interface speed is read-only: a re-import refreshes it from
        // the imported value (capacity overrides live on links, not interfaces).
        $this->doImport();
        $ether1 = NetworkInterface::where('if_index', 1)->firstOrFail();
        $imported = $ether1->speed_mbps;
        $ether1->update(['speed_mbps' => 300]);

        $this->doImport();

        $this->assertSame($imported, $ether1->fresh()->speed_mbps);
    }

    public function test_cancellation_rolls_back_config(): void
    {
        $run = ImportRun::create([
            'original_filename' => 'dude.db', 'stored_path' => 'imports/x/dude.db',
            'mode' => 'upsert', 'include_history' => true, 'status' => 'importing',
            'cancel_requested' => true,
        ]);

        $this->expectException(ImportCancelled::class);
        try {
            app(ImportDudeDatabase::class)($run, $this->fixtures);
        } finally {
            // The whole config import ran inside a transaction -> nothing persisted.
            $this->assertSame(0, Device::count());
            $this->assertSame(0, Credential::count());
        }
    }

    public function test_history_can_be_skipped(): void
    {
        $summary = $this->doImport(ImportMode::Upsert, history: false);

        $this->assertArrayNotHasKey('history', $summary);
        $this->assertSame(0, DB::table('interface_samples')->count());
        $this->assertSame(3, Device::count()); // config still imported
    }

    public function test_a_device_with_no_snmp_and_no_login_comes_in_ping_only(): void
    {
        // GH #61: Dude's no-snmp default used to import as SNMP v2c with no credential.
        $dir = sys_get_temp_dir().'/dude-nosnmp-'.uniqid();
        mkdir($dir);
        foreach (glob($this->fixtures.'/*') as $file) {
            copy($file, $dir.'/'.basename($file));
        }
        file_put_contents($dir.'/credentials.csv', str_replace(
            '200,switch-b,10.0.0.2,admin,secret,device,10002,v2-public,v2c,public',
            '200,switch-b,10.0.0.2,,,inherited(global),10003,no-snmp,disabled,',
            file_get_contents($dir.'/credentials.csv'),
        ));
        $this->fixtures = $dir;

        try {
            $this->doImport();
        } finally {
            array_map('unlink', glob($dir.'/*'));
            rmdir($dir);
        }

        $switch = Device::where('mgmt_ip', '10.0.0.2')->firstOrFail();
        $this->assertSame(PollMethod::None, $switch->poll_method);
        $this->assertNull($switch->credential_id);
        $this->assertSame(PollMethod::Snmp, Device::where('mgmt_ip', '10.0.0.1')->firstOrFail()->poll_method);
    }
}
