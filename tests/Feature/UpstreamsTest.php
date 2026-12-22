<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Link;
use App\Support\Upstreams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Which devices sit upstream of which: explicit parents, else links oriented from the internet. */
class UpstreamsTest extends TestCase
{
    use RefreshDatabase;

    private function device(DeviceType $type, array $attrs = []): Device
    {
        return Device::factory()->create(['device_type' => $type] + $attrs);
    }

    private function link(Device $a, Device $b): void
    {
        Link::create(['a_device_id' => $a->id, 'b_device_id' => $b->id]);
    }

    public function test_links_are_oriented_from_the_internet_devices_down(): void
    {
        $spectrum = $this->device(DeviceType::Internet);
        $fibre = $this->device(DeviceType::Internet);
        $router = $this->device(DeviceType::Router);
        $switch = $this->device(DeviceType::Switch);
        $ap = $this->device(DeviceType::Ap);
        // stored in either direction: links have none
        $this->link($router, $spectrum);
        $this->link($fibre, $router);
        $this->link($switch, $router);
        $this->link($ap, $switch);

        $up = Upstreams::build();

        $this->assertSame([], $up->of($spectrum->id));
        $this->assertSame([$spectrum->id, $fibre->id], $up->of($router->id), 'a multi-WAN router has an upstream per connection');
        $this->assertSame([$router->id], $up->of($switch->id));
        $this->assertSame([$switch->id, $router->id, $spectrum->id, $fibre->id], $up->ancestors($ap->id));
        $this->assertSame(3, $up->depthOf($ap->id));
        $this->assertSame(0, $up->depthOf($fibre->id));

        // the highest unhealthy ancestor is the likeliest cause, the lowest id breaks a tie
        $this->assertSame($router->id, $up->highestIn($ap->id, [$switch->id => true, $router->id => true]));
        $this->assertSame($spectrum->id, $up->highestIn($ap->id, [$fibre->id => true, $spectrum->id => true, $switch->id => true]));
        $this->assertNull($up->highestIn($ap->id, [$ap->id => true]));
    }

    public function test_an_explicit_parent_wins_and_a_graph_with_no_internet_device_hangs_off_its_router(): void
    {
        $router = $this->device(DeviceType::Router);
        $switch = $this->device(DeviceType::Switch);
        $other = $this->device(DeviceType::Switch);
        $this->link($switch, $router);
        $printer = $this->device(DeviceType::Unknown, ['parent_device_id' => $other->id]);
        $this->link($printer, $switch); // linked to one switch, but its parent says the other

        $up = Upstreams::build();

        $this->assertSame([$router->id], $up->of($switch->id));
        $this->assertSame([$other->id], $up->of($printer->id));
        $this->assertSame([], $up->of($router->id));
    }

    public function test_a_parent_loop_does_not_hang(): void
    {
        $a = $this->device(DeviceType::Router);
        $b = $this->device(DeviceType::Router, ['parent_device_id' => $a->id]);
        $a->update(['parent_device_id' => $b->id]);

        $up = Upstreams::build();

        $this->assertSame([$b->id], $up->ancestors($a->id));
        $this->assertSame([$a->id], $up->ancestors($b->id));
        $this->assertNull($up->highestIn($a->id, []));
    }
}
