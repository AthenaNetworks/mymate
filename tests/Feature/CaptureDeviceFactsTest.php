<?php

namespace Tests\Feature;

use App\Actions\Devices\CaptureDeviceFacts;
use App\Enums\DeviceType;
use App\Enums\PollMethod;
use App\Models\Credential;
use App\Models\Device;
use App\Services\RouterOs\RouterOsClient;
use App\Services\Snmp\SnmpClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeRouterOsClient;
use Tests\Support\FakeSnmpClient;
use Tests\TestCase;

class CaptureDeviceFactsTest extends TestCase
{
    use RefreshDatabase;

    public function test_routeros_facts_populate_vendor_model_uptime_and_type(): void
    {
        $cred = Credential::factory()->create(['type' => 'routeros', 'username' => 'admin', 'password' => 'pw']);
        $device = Device::factory()->create([
            'poll_method' => PollMethod::RouterOs,
            'credential_id' => $cred->id,
            'device_type' => DeviceType::Unknown,
        ]);

        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([
            '/system/resource/print' => [['board-name' => 'CCR2004-16-12S+', 'uptime' => '1w2d3h4m5s']],
            '/system/routerboard/print' => [['model' => 'CCR2004-16-12S+']],
        ]));

        app(CaptureDeviceFacts::class)($device);
        $device->refresh();

        $this->assertSame('MikroTik', $device->vendor);
        $this->assertSame('CCR2004-16-12S+', $device->model);
        $this->assertSame(604800 + 2 * 86400 + 3 * 3600 + 4 * 60 + 5, $device->uptime_seconds);
        $this->assertSame(DeviceType::Router, $device->device_type);
        $this->assertNotNull($device->uptime_at);
    }

    public function test_routeros_facts_capture_serial_cpu_and_ram(): void
    {
        $cred = Credential::factory()->create(['type' => 'routeros', 'username' => 'admin', 'password' => 'pw']);
        $device = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'credential_id' => $cred->id]);

        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([
            '/system/resource/print' => [[
                'board-name' => 'RB4011iGS+', 'cpu' => 'ARM', 'cpu-count' => '4', 'cpu-frequency' => '1400',
                'total-memory' => (string) (1024 * 1024 * 1024),
            ]],
            '/system/routerboard/print' => [['model' => 'RB4011iGS+', 'serial-number' => 'ABC123']],
        ]));

        app(CaptureDeviceFacts::class)($device);
        $device->refresh();

        $this->assertSame('ABC123', $device->serial);
        $this->assertSame('ARM 4-core @ 1.4 GHz', $device->cpu);
        $this->assertSame(1024 * 1024 * 1024, $device->ram_bytes);
    }

    public function test_snmp_facts_capture_model_serial_and_ram_from_entity_and_host_mibs(): void
    {
        $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
        $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);

        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->getsByCommunity['public-test'] = [
            $oids['sys_descr'] => 'Ubiquiti NanoStation',
            $oids['sys_uptime'] => '100',
            $oids['hr_memory'] => '65536', // KB -> 64 MB
        ];
        $snmp->walks[$oids['ent_model']] = [1 => '', 2 => 'NanoStation M5'];
        $snmp->walks[$oids['ent_serial']] = [1 => 'SN-7788'];
        $this->app->instance(SnmpClient::class, $snmp);

        app(CaptureDeviceFacts::class)($device);
        $device->refresh();

        $this->assertSame('NanoStation M5', $device->model);
        $this->assertSame('SN-7788', $device->serial);
        $this->assertSame(65536 * 1024, $device->ram_bytes);
    }

    public function test_mikrotik_snmp_model_falls_back_to_sysdescr_when_entity_is_a_junk_board_id(): void
    {
        $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
        $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);

        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->getsByCommunity['public-test'] = [
            $oids['sys_descr'] => 'RouterOS RB5009UPr+S+',
            $oids['sys_uptime'] => '100',
        ];
        // MikroTik's ENTITY-MIB model row is a useless hex board id - it must be rejected and
        // the real board name recovered from sysDescr instead.
        $snmp->walks[$oids['ent_model']] = [1 => '0x0002'];
        $this->app->instance(SnmpClient::class, $snmp);

        app(CaptureDeviceFacts::class)($device);

        $this->assertSame('RB5009UPr+S+', $device->fresh()->model);
    }

    public function test_mikrotik_snmp_model_from_modern_sysdescr_with_version_and_channel(): void
    {
        $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
        $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);

        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        // Newer RouterOS appends the version + channel after the board name; the model is still
        // the token right after "RouterOS" (this exact string comes off a live RB5009).
        $snmp->getsByCommunity['public-test'] = [
            $oids['sys_descr'] => 'RouterOS RB5009UPr+S+ 7.23.2 (stable)',
            $oids['sys_uptime'] => '100',
        ];
        $snmp->walks[$oids['ent_model']] = [1 => '0x0002'];
        $this->app->instance(SnmpClient::class, $snmp);

        app(CaptureDeviceFacts::class)($device);

        $this->assertSame('RB5009UPr+S+', $device->fresh()->model);
    }

    public function test_mikrotik_modelless_sysdescr_does_not_capture_a_version_as_the_model(): void
    {
        $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
        $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);

        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        // A CHR-less build can report just "RouterOS <version>" - the version must not become
        // the model (it isn't a product name and can't map to a photo).
        $snmp->getsByCommunity['public-test'] = [
            $oids['sys_descr'] => 'RouterOS 7.23.2 (stable)',
            $oids['sys_uptime'] => '100',
        ];
        $this->app->instance(SnmpClient::class, $snmp);

        app(CaptureDeviceFacts::class)($device);

        $this->assertNull($device->fresh()->model);
        $this->assertSame('MikroTik', $device->fresh()->vendor);
    }

    public function test_snmp_location_with_coordinates_populates_lat_lng(): void
    {
        $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
        $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);
        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->getsByCommunity['public-test'] = [
            $oids['sys_descr'] => 'RouterOS RB5009 7.14',
            $oids['sys_location'] => '[-27.4698, 153.0251]',
        ];
        $this->app->instance(SnmpClient::class, $snmp);

        app(CaptureDeviceFacts::class)($device);
        $device->refresh();

        $this->assertEqualsWithDelta(-27.4698, $device->latitude, 0.0001);
        $this->assertEqualsWithDelta(153.0251, $device->longitude, 0.0001);
        $this->assertSame('snmp', $device->geo_source);
    }

    public function test_snmp_location_that_is_a_plain_address_sets_no_coordinates(): void
    {
        $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
        $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);
        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->getsByCommunity['public-test'] = [
            $oids['sys_descr'] => 'RouterOS RB5009 7.14',
            $oids['sys_location'] => 'NextDC B1, 20 Wharf Street, Brisbane Q 4000',
        ];
        $this->app->instance(SnmpClient::class, $snmp);

        app(CaptureDeviceFacts::class)($device);

        $this->assertNull($device->fresh()->latitude);
        $this->assertNull($device->fresh()->geo_source);
    }

    public function test_snmp_location_never_overwrites_a_manual_pin(): void
    {
        $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
        $device = Device::factory()->create([
            'poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id,
            'latitude' => 10.0, 'longitude' => 20.0, 'geo_source' => 'manual',
        ]);
        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->getsByCommunity['public-test'] = [
            $oids['sys_descr'] => 'RouterOS RB5009 7.14',
            $oids['sys_location'] => '[-27.4698, 153.0251]',
        ];
        $this->app->instance(SnmpClient::class, $snmp);

        app(CaptureDeviceFacts::class)($device);
        $device->refresh();

        $this->assertSame(10.0, $device->latitude); // manual pin kept
        $this->assertSame('manual', $device->geo_source);
    }

    public function test_snmp_facts_populate_vendor_and_uptime(): void
    {
        $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
        $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id]);

        $oids = config('mymate.snmp.oids');
        $snmp = new FakeSnmpClient;
        $snmp->getsByCommunity['public-test'] = [
            $oids['sys_descr'] => 'RouterOS RB750Gr3 7.14',
            $oids['sys_uptime'] => '123456', // TimeTicks (1/100 s) -> 1234 s
        ];
        $this->app->instance(SnmpClient::class, $snmp);

        app(CaptureDeviceFacts::class)($device);
        $device->refresh();

        $this->assertSame('MikroTik', $device->vendor);
        $this->assertSame(1234, $device->uptime_seconds);
        $this->assertSame(DeviceType::Router, $device->device_type);
    }

    public function test_missing_credential_is_a_safe_noop(): void
    {
        $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => null]);

        app(CaptureDeviceFacts::class)($device);
        $device->refresh();

        $this->assertNull($device->vendor);
        $this->assertNull($device->uptime_seconds);
    }

    public function test_it_does_not_overwrite_a_manual_device_type(): void
    {
        $cred = Credential::factory()->create(['type' => 'routeros', 'username' => 'admin', 'password' => 'pw']);
        $device = Device::factory()->create([
            'poll_method' => PollMethod::RouterOs,
            'credential_id' => $cred->id,
            'device_type' => DeviceType::Switch, // operator override
        ]);

        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient([
            '/system/resource/print' => [['board-name' => 'CCR2004', 'uptime' => '5m']],
            '/system/routerboard/print' => [['model' => 'CCR2004']],
        ]));

        app(CaptureDeviceFacts::class)($device);
        $device->refresh();

        $this->assertSame(DeviceType::Switch, $device->device_type); // unchanged
        $this->assertSame('CCR2004', $device->model);                // other facts still captured
        $this->assertSame(300, $device->uptime_seconds);
    }

    public function test_snmp_captures_the_routeros_version_from_sysdescr_or_the_mikrotik_mib(): void
    {
        // GH #60: only API-polled devices used to get a version, so an SNMP fleet had none to sort by.
        $oids = config('mymate.snmp.oids');
        $capture = function (array $gets) {
            $cred = Credential::factory()->create(['snmp_community' => 'public-test']);
            $device = Device::factory()->create(['poll_method' => PollMethod::Snmp, 'credential_id' => $cred->id, 'os_version' => null]);
            $snmp = new FakeSnmpClient;
            $snmp->getsByCommunity['public-test'] = $gets;
            $this->app->instance(SnmpClient::class, $snmp);
            app(CaptureDeviceFacts::class)($device);

            return $device->fresh()->os_version;
        };

        $this->assertSame('7.23.2', $capture([$oids['sys_descr'] => 'RouterOS RB5009UPr+S+ 7.23.2 (stable)']));
        $this->assertSame('7.23.2', $capture([$oids['sys_descr'] => 'RouterOS 7.23.2 (stable)']));
        // An older build leaves it out of sysDescr; mtxrLicVersion still has it.
        $this->assertSame('6.49.17', $capture([$oids['sys_descr'] => 'RouterOS RB750Gr3', $oids['mtxr_lic_version'] => '6.49.17']));
        $this->assertNull($capture([$oids['sys_descr'] => 'Cisco IOS Software, C2960 Version 15.0(2)SE']));

        $this->assertNull(CaptureDeviceFacts::versionFromSysDescr('RouterOS RB5009UPr+S+'));
        $this->assertSame('7.21', CaptureDeviceFacts::versionFromSysDescr('RouterOS CCR2004-1G-12S+2XS 7.21beta3 (testing)'));

        // Numbers no RouterOS version has (they'd overflow the version sort) aren't a version.
        $this->assertNull($capture([$oids['sys_descr'] => 'RouterOS RB5009UPr+S+ 99999999999.1 (stable)']));
        $this->assertNull($capture([$oids['sys_descr'] => 'RouterOS RB750Gr3', $oids['mtxr_lic_version'] => '7.99999999999']));
    }

    public function test_the_api_reported_version_is_bounded_too(): void
    {
        $cred = Credential::factory()->create(['type' => 'routeros', 'username' => 'admin', 'password' => 'pw']);
        $device = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'credential_id' => $cred->id, 'os_version' => '7.20.7']);
        $this->app->instance(RouterOsClient::class, new FakeRouterOsClient(replies: [
            '/system/resource/print' => [['version' => '99999999999.1 (stable)', 'uptime' => '5m', 'board-name' => 'RB5009']],
            '/system/routerboard/print' => [['model' => 'RB5009UG+S+']],
        ]));

        app(CaptureDeviceFacts::class)($device);

        $device->refresh();
        $this->assertSame('7.20.7', $device->os_version); // left alone
        $this->assertSame('RB5009UG+S+', $device->model);  // the other facts still land
    }

    public function test_only_a_plain_architecture_name_is_stored(): void
    {
        // The architecture is the router's own word, and it later picks the package file for a
        // targeted upgrade. Something that isn't a name ("../../x") must not be stored as one.
        $cred = Credential::factory()->create(['type' => 'routeros', 'username' => 'admin', 'password' => 'pw']);
        $capture = function (string $reported, ?string $stored = null) use ($cred): Device {
            $device = Device::factory()->create(['poll_method' => PollMethod::RouterOs, 'credential_id' => $cred->id, 'arch' => $stored]);
            $this->app->instance(RouterOsClient::class, new FakeRouterOsClient(replies: [
                '/system/resource/print' => [['architecture-name' => $reported, 'uptime' => '5m', 'board-name' => 'RB5009']],
                '/system/routerboard/print' => [['model' => 'RB5009UG+S+']],
            ]));

            app(CaptureDeviceFacts::class)($device);

            return $device->refresh();
        };

        $this->assertSame('arm64', $capture('arm64')->arch);
        $this->assertSame('x86_64', $capture(' x86_64 ', 'arm')->arch);
        // One this server has no packages for yet is still a name, and still shown on the device.
        $this->assertSame('riscv64', $capture('riscv64')->arch);

        foreach (['../../x', 'arm64/..', '/etc', 'arm 64', "arm\n64", '.', '-arm', str_repeat('a', 33)] as $reported) {
            $device = $capture($reported, 'arm64');
            $this->assertSame('arm64', $device->arch, json_encode($reported));          // left alone
            $this->assertSame('RB5009UG+S+', $device->model, json_encode($reported));   // the other facts still land
        }
        $this->assertNull($capture('../../x')->arch);
    }
}
