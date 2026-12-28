<?php

namespace Tests\Feature;

use App\Actions\Upgrade\FetchRouterosPackage;
use App\Jobs\FetchRouterosPackageJob;
use App\Models\RouterosPackage;
use App\Services\Upgrade\RouterosReleases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RouterosPackageTest extends TestCase
{
    use RefreshDatabase;

    public function test_package_filename_and_url_by_major(): void
    {
        $r = new RouterosReleases;
        // RouterOS 7 orders version-first, 6 arch-first.
        $this->assertSame('routeros-7.15.3-arm.npk', $r->packageFilename('7.15.3', 'arm'));
        $this->assertSame('routeros-mipsbe-6.49.10.npk', $r->packageFilename('6.49.10', 'mipsbe'));
        $this->assertStringEndsWith('/7.15.3/routeros-7.15.3-arm.npk', $r->packageUrl('7.15.3', 'arm'));
        // RouterOS 7 extra packages follow the same pattern, arch-less on x86/CHR.
        $this->assertSame('wifi-qcom-ac-7.24.6-arm.npk', $r->packageFilename('7.24.6', 'arm', 'wifi-qcom-ac'));
        $this->assertSame('container-7.24.6.npk', $r->packageFilename('7.24.6', 'x86_64', 'container'));
        $this->assertStringEndsWith('/7.24.6/wifi-qcom-7.24.6-arm64.npk', $r->packageUrl('7.24.6', 'arm64', 'wifi-qcom'));

        // RouterOS 7 x86 AND CHR (which reports arch x86_64) both use the single arch-less package -
        // there is no routeros-<v>-x86.npk / -x86_64.npk on MikroTik.
        $this->assertSame('routeros-7.16.npk', $r->packageFilename('7.16', 'x86_64'));
        $this->assertSame('routeros-7.16.npk', $r->packageFilename('7.16', 'x86'));
        $this->assertTrue(RouterosReleases::isValidArch('x86_64'));
    }

    public function test_package_names_versions_and_architectures_are_checked_strictly(): void
    {
        // Names of the shape RouterOS uses: the RouterOS 7 extras, some RouterOS 6 ones, and the
        // longest that fits the cache's column.
        $names = [
            'routeros', 'wireless', 'wifi-qcom-ac', 'wifi-qcom', 'wifi-qcom-be', 'wifi-mediatek', 'wifiwave2', 'user-manager',
            'zerotier', 'iot', 'iot-bt-extra', 'container', 'calea', 'gps', 'lora', 'tr069-client', 'ups', 'dude',
            'rose-storage', 'extra-nic', 'switch-marvell', 'openflow', 'advanced-tools', 'ipv6', 'routeros-mipsbe',
            str_repeat('a', 64),
        ];
        foreach ($names as $name) {
            $this->assertTrue(RouterosReleases::isValidPackageName($name), $name);
        }
        $notNames = [
            '', '.', '..', '../x', 'x/..', 'a/b', 'a\\b', '/etc/passwd', 'wifi qcom', ' wifi', 'wifi.qcom', 'wifi_qcom', 'Wifi',
            '-wifi', 'wifi-', 'wi--fi', "wifi\n", "wifi\0", "wifi\0-qcom", 'wifi?x=1', 'wifi#x', 'wifi%2e', 'wífi', str_repeat('a', 65),
        ];
        foreach ($notNames as $name) {
            $this->assertFalse(RouterosReleases::isValidPackageName($name), json_encode($name) ?: 'invalid UTF-8');
        }

        foreach (['7.15.3', '7.16', '6.49.10'] as $version) {
            $this->assertTrue(RouterosReleases::isValidVersion($version), $version);
        }
        foreach (['', '7', '7.', '.16', '7.16.', '7.16rc1', '7.15.3.1', "7.15.3\n", ' 7.15.3', '7.15.3/..', '../7.15.3', '7.15.3/x'] as $version) {
            $this->assertFalse(RouterosReleases::isValidVersion($version), json_encode($version));
        }

        foreach (RouterosReleases::ARCHES as $arch) {
            $this->assertTrue(RouterosReleases::isValidArch($arch), $arch);
        }
        foreach (['', 'pentium', 'ARM', 'arm/', '../arm', "arm\n", ' arm'] as $arch) {
            $this->assertFalse(RouterosReleases::isValidArch($arch), json_encode($arch));
        }
    }

    public function test_channels_parse_newest_files_and_skip_empty(): void
    {
        Cache::flush();
        Http::fake([
            '*NEWEST7.stable' => Http::response('7.15.3 1719400000'),
            '*NEWEST7.long-term' => Http::response('0.00'),      // absent -> skipped
            '*NEWEST7.testing' => Http::response('7.16rc1 1719500000'),
            '*NEWEST6.stable' => Http::response('6.49.10 1600000000'),
            '*NEWEST6.long-term' => Http::response('6.48.6 1500000000'),
            '*NEWEST6.testing' => Http::response('0.00'),
        ]);

        $channels = (new RouterosReleases)->channels();
        $versions = collect($channels)->pluck('version')->all();

        $this->assertContains('7.15.3', $versions);
        $this->assertContains('6.49.10', $versions);
        $this->assertNotContains('0.00', $versions);
    }

    public function test_fetch_downloads_and_caches_the_package(): void
    {
        Storage::fake('local');
        Http::fake(['*download.mikrotik.com/*' => Http::response(str_repeat('N', 4096))]);

        $pkg = app(FetchRouterosPackage::class)->fetch('7.15.3', 'arm', 'stable');

        $this->assertSame('ready', $pkg->status);
        $this->assertSame(4096, $pkg->size_bytes);
        Storage::disk('local')->assertExists($pkg->path);
    }

    public function test_fetch_marks_failed_on_a_tiny_error_page(): void
    {
        Storage::fake('local');
        Http::fake(['*download.mikrotik.com/*' => Http::response('not found')]); // < 1KB

        $pkg = app(FetchRouterosPackage::class)->fetch('9.9.9', 'arm');

        $this->assertSame('failed', $pkg->status);
    }

    public function test_catalog_endpoint_lists_channels_and_packages(): void
    {
        Cache::flush();
        Http::fake(['*NEWEST*' => Http::response('7.15.3 1719400000')]);
        $this->actingAsUser();
        RouterosPackage::factory()->ready()->create();

        $this->getJson('/api/routeros/catalog')
            ->assertOk()
            ->assertJsonStructure(['data' => ['channels', 'arches', 'device_arches', 'retention_days', 'packages']]);
    }

    public function test_fetch_endpoint_queues_a_download(): void
    {
        Queue::fake();
        $this->actingAsUser();

        $this->postJson('/api/routeros/packages', ['version' => '7.15.3', 'arch' => 'arm', 'channel' => 'stable'])
            ->assertStatus(202)
            ->assertJsonPath('data.version', '7.15.3');

        Queue::assertPushedOn('upgrade', FetchRouterosPackageJob::class);
    }

    public function test_fetch_endpoint_rejects_a_bad_arch(): void
    {
        $this->actingAsUser();
        $this->postJson('/api/routeros/packages', ['version' => '7.15.3', 'arch' => 'pentium'])
            ->assertStatus(422)->assertJsonValidationErrors('arch');
    }

    public function test_the_cache_itself_refuses_anything_that_could_not_be_a_package_file(): void
    {
        // Callers check what they pass in; this is the cache's own backstop. A name, version or
        // architecture with a path in it used to be joined into the file name as it was, and a
        // failed download then deleted whatever file that pointed at.
        Storage::fake('local');
        Http::fake(['*' => Http::response('Not Found', 404)]);
        $disk = Storage::disk('local');
        $fetch = app(FetchRouterosPackage::class);

        // [version, arch, name, the file on the same disk it used to reach]
        $cases = [
            ['7.24.6', 'arm64', '../backups/keep', 'backups/keep-7.24.6-arm64.npk'],
            ['7.24.6', 'a/../../backups/keep', 'routeros', 'backups/keep.npk'],
            ['7.24.6/../../backups/keep', 'arm64', 'routeros', 'backups/keep-arm64.npk'],
            ['6.49.18', 'a/../../backups/keep', 'routeros', 'backups/keep-6.49.18.npk'],
            ['7.24.6', 'riscv64', 'routeros', 'backups/unrelated.npk'], // a plain name, but not one we have packages for
            ['7.24.6', 'arm64', 'Wifi Qcom', 'backups/unrelated.npk'],
        ];
        foreach ($cases as [$version, $arch, $name, $victim]) {
            $disk->put($victim, 'KEEP');
            $shown = json_encode([$version, $arch, $name]);

            foreach (['fetch', 'ensureRow'] as $method) {
                $refused = false;
                try {
                    $fetch->{$method}($version, $arch, null, $name);
                } catch (\InvalidArgumentException) {
                    $refused = true;
                }

                $this->assertSame('KEEP', $disk->get($victim), "{$method} {$shown}: a file outside the package cache was touched");
                $this->assertTrue($refused, "{$method} {$shown}: not refused");
                $this->assertDatabaseCount('routeros_packages', 0);
            }
            $disk->delete($victim);
        }

        $this->assertSame(['backups'], $disk->allDirectories());
        Http::assertNothingSent();
    }

    public function test_delete_removes_a_cached_package(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('routeros-packages/x.npk', 'DATA');
        $this->actingAsUser();
        $pkg = RouterosPackage::factory()->ready()->create(['path' => 'routeros-packages/x.npk']);

        $this->deleteJson("/api/routeros/packages/{$pkg->id}")->assertNoContent();

        $this->assertDatabaseCount('routeros_packages', 0);
        Storage::disk('local')->assertMissing('routeros-packages/x.npk');
    }

    public function test_router_download_endpoint_serves_a_ready_package_without_auth(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('routeros-packages/y.npk', str_repeat('P', 2048));
        $pkg = RouterosPackage::factory()->ready()->create(['path' => 'routeros-packages/y.npk', 'token' => 'TESTTOKEN123']);

        // No actingAs - routers can't authenticate; the token gates it.
        $this->get('/rospkg/TESTTOKEN123')->assertOk();
        $this->get('/rospkg/wrongtoken')->assertNotFound();
    }
}
