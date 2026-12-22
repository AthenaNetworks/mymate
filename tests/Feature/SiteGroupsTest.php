<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Site;
use App\Support\SiteGroups;
use App\Support\Upstreams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Which devices are at one site: their Site, then topology, then an address block guess. */
class SiteGroupsTest extends TestCase
{
    use RefreshDatabase;

    private function device(string $name, DeviceType $type, string $ip, ?Device $parent = null, ?Site $site = null): Device
    {
        return Device::factory()->create([
            'name' => $name, 'device_type' => $type, 'mgmt_ip' => $ip,
            'parent_device_id' => $parent?->id, 'site_id' => $site?->id,
        ]);
    }

    public function test_a_site_comes_first_then_the_router_above_then_the_address_block(): void
    {
        $tower = Site::create(['name' => 'North Tower']);
        $isp = $this->device('ISP', DeviceType::Internet, '203.0.113.1');
        $router = $this->device('Router A', DeviceType::Router, '10.4.0.1', $isp);
        $sw = $this->device('SW A', DeviceType::Switch, '10.4.0.71', $router);
        $placed = $this->device('AP with a site', DeviceType::Ap, '10.4.0.81', $sw, $tower);
        $loose = $this->device('Loose printer', DeviceType::Unknown, '10.4.7.11'); // no topology: its block
        $sited = $this->device('Sited router', DeviceType::Router, '10.5.0.1', null, $tower);
        $behind = $this->device('Behind sited', DeviceType::Switch, '10.5.0.71', $sited);
        $island = $this->device('Island 1', DeviceType::Server, '172.19.11.5');
        $island2 = $this->device('Island 2', DeviceType::Server, '172.19.11.6');
        $nowhere = $this->device('IPv6 only', DeviceType::Server, 'fe80::1');

        $g = SiteGroups::build(Upstreams::build(), 'auto');

        $this->assertNull($g->of($isp->id)); // internet devices are the provider, not the site
        $this->assertSame("router:{$router->id}", $g->of($router->id));
        $this->assertSame("router:{$router->id}", $g->of($sw->id));
        $this->assertSame('topology', $g->sourceOf($sw->id));
        $this->assertSame("site:{$tower->id}", $g->of($placed->id));
        $this->assertSame('site', $g->sourceOf($placed->id));
        $this->assertSame("router:{$router->id}", $g->of($loose->id)); // 10.4 is mostly Router A's
        $this->assertSame('block', $g->sourceOf($loose->id));
        $this->assertSame("site:{$tower->id}", $g->of($behind->id)); // inherits its router's Site
        $this->assertSame('block:172.19.11', $g->of($island->id));
        $this->assertSame($g->of($island->id), $g->of($island2->id));
        $this->assertSame('172.19.11.x', $g->label('block:172.19.11'));
        $this->assertSame('North Tower', $g->label("site:{$tower->id}"));
        $this->assertNull($g->of($nowhere->id));
    }

    public function test_the_block_guess_can_use_a_fixed_prefix_or_be_off(): void
    {
        $a = $this->device('A', DeviceType::Server, '192.168.10.5');
        $b = $this->device('B', DeviceType::Server, '192.168.11.6');

        $g16 = SiteGroups::build(Upstreams::build(), '16');
        $this->assertSame('block:192.168.0.0/16', $g16->of($a->id));
        $this->assertSame($g16->of($a->id), $g16->of($b->id));

        $this->assertNotSame(SiteGroups::build(Upstreams::build(), 'auto')->of($a->id), SiteGroups::build(Upstreams::build(), 'auto')->of($b->id));
        $this->assertNull(SiteGroups::build(Upstreams::build(), 'off')->of($a->id));
    }
}
