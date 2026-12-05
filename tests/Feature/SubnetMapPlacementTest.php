<?php

namespace Tests\Feature;

use App\Actions\Discovery\PromoteCandidate;
use App\Actions\Discovery\TargetMapGone;
use App\Enums\DiscoveryStatus;
use App\Enums\PollMethod;
use App\Models\Agent;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\DiscoveryCandidate;
use App\Models\ImageAsset;
use App\Models\Link;
use App\Models\Map;
use App\Models\MapImage;
use App\Models\MapLinkPosition;
use App\Models\MapNote;
use App\Models\NetworkInterface;
use App\Models\Subnet;
use App\Services\Discovery\Scanner;
use App\Support\MapPlacement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** A subnet's "add devices to" map and placement edge, used by discovery's Add button. */
class SubnetMapPlacementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // promoting kicks discovery + poll jobs
    }

    private function candidate(string $ip, ?int $agentId = null): DiscoveryCandidate
    {
        return DiscoveryCandidate::factory()->create([
            'ip' => $ip,
            'agent_id' => $agentId,
            'detected_method' => PollMethod::Snmp,
            'status' => DiscoveryStatus::New,
        ]);
    }

    private function place(Map $map, float $x, float $y): void
    {
        DeviceMapPosition::create(['device_id' => Device::factory()->create()->id, 'map_id' => $map->id, 'x' => $x, 'y' => $y]);
    }

    /** @return list<int> */
    private function mapsOf(Device $device): array
    {
        return DeviceMapPosition::where('device_id', $device->id)->pluck('map_id')->map(fn ($id) => (int) $id)->all();
    }

    private function position(Device $device, Map $map): array
    {
        $p = DeviceMapPosition::where('device_id', $device->id)->where('map_id', $map->id)->firstOrFail();

        return [(float) $p->x, (float) $p->y];
    }

    // --- Scanner::prefixContaining ------------------------------------------------------------

    public function test_prefix_containing_matches_only_addresses_inside_the_range(): void
    {
        $this->assertSame(24, Scanner::prefixContaining('10.101.7.0/24', '10.101.7.11'));
        $this->assertSame(16, Scanner::prefixContaining('10.101.0.0/16', '10.101.7.11'));
        $this->assertNull(Scanner::prefixContaining('10.101.8.0/24', '10.101.7.11'));
        $this->assertNull(Scanner::prefixContaining('not-a-cidr', '10.101.7.11'));
        $this->assertNull(Scanner::prefixContaining('10.101.7.0/24', 'fe80::1'));
    }

    // --- MapPlacement -------------------------------------------------------------------------

    public function test_an_empty_map_starts_at_the_origin(): void
    {
        $map = Map::factory()->create();

        $this->assertSame(['x' => 0.0, 'y' => 0.0], app(MapPlacement::class)->nextSlot($map->id, 'right'));
    }

    public function test_each_edge_takes_the_first_free_slot_along_it(): void
    {
        $map = Map::factory()->create();
        // Two cards side by side on the top row, one below the left one.
        $this->place($map, 0, 0);
        $this->place($map, 240, 0);
        $this->place($map, 0, 144);
        $placement = app(MapPlacement::class);

        // Right-hand column (x=240): its top slot is taken, the one under it is free.
        $this->assertSame(['x' => 240.0, 'y' => 144.0], $placement->nextSlot($map->id, 'right'));
        // Left-hand column (x=0): two taken, the third is free.
        $this->assertSame(['x' => 0.0, 'y' => 288.0], $placement->nextSlot($map->id, 'left'));
        // Bottom row (y=144): the first slot is taken, the next one along is free.
        $this->assertSame(['x' => 240.0, 'y' => 144.0], $placement->nextSlot($map->id, 'bottom'));
        // Top row (y=0): both taken, the third is free.
        $this->assertSame(['x' => 480.0, 'y' => 0.0], $placement->nextSlot($map->id, 'top'));
    }

    public function test_slots_snap_to_the_grid_and_an_unknown_edge_falls_back_to_right(): void
    {
        $map = Map::factory()->create();
        $this->place($map, 37, 9); // off-grid card

        $slot = app(MapPlacement::class)->nextSlot($map->id, 'sideways');

        $this->assertSame(['x' => 32.0, 'y' => 160.0], $slot); // snapped to 32,16 (taken), then one slot down
    }

    // --- MapPlacement: everything else on the map, fill modes, stored positions -----------------

    public function test_a_map_with_only_a_note_is_not_empty(): void
    {
        $map = Map::factory()->create();
        MapNote::create(['map_id' => $map->id, 'text' => 'Rack A', 'x' => 0, 'y' => 0]);

        // The note's box (256 x 48 plus a 32px margin) covers the origin slot; the next one down is free.
        $this->assertSame(['x' => 0.0, 'y' => 144.0], app(MapPlacement::class)->nextSlot($map->id, 'right'));
    }

    public function test_child_map_nodes_images_and_portals_are_avoided(): void
    {
        $map = Map::factory()->create();
        $this->place($map, 0, 0);
        // A child-map node right under the card, a wide image under that, a moved portal under that.
        Map::factory()->create(['parent_map_id' => $map->id, 'node_x' => 0, 'node_y' => 144]);
        $asset = ImageAsset::create(['name' => 'a', 'path' => 'image-assets/a.png', 'mime' => 'image/png', 'version' => 'v', 'width' => 400, 'height' => 100]);
        MapImage::create(['map_id' => $map->id, 'image_asset_id' => $asset->id, 'x' => 0, 'y' => 288, 'width' => 400]); // 400 x 100
        $devA = Device::factory()->create();
        $devB = Device::factory()->create();
        $link = Link::create([
            'a_device_id' => $devA->id, 'a_interface_id' => NetworkInterface::factory()->create(['device_id' => $devA->id])->id,
            'b_device_id' => $devB->id, 'b_interface_id' => NetworkInterface::factory()->create(['device_id' => $devB->id])->id,
        ]);
        MapLinkPosition::create(['map_id' => $map->id, 'link_id' => $link->id, 'x' => 0, 'y' => 432]);

        // Down the left column: the card, child map, image (288..420) and portal (432..512) are all
        // in the way, so the first free slot is the one at 576.
        $this->assertSame(['x' => 0.0, 'y' => 576.0], app(MapPlacement::class)->nextSlot($map->id, 'left'));
    }

    public function test_new_fill_starts_a_line_beyond_everything(): void
    {
        $map = Map::factory()->create();
        // A 2 x 2 block with a gap at the bottom right.
        $this->place($map, 0, 0);
        $this->place($map, 240, 0);
        $this->place($map, 0, 144);
        $placement = app(MapPlacement::class);

        // 'gaps' fills the hole in the right-hand column; 'new' starts the next column over.
        $this->assertSame(['x' => 240.0, 'y' => 144.0], $placement->nextSlot($map->id, 'right', 'gaps'));
        $this->assertSame(['x' => 480.0, 'y' => 0.0], $placement->nextSlot($map->id, 'right', 'new'));
        $this->assertSame(['x' => -240.0, 'y' => 0.0], $placement->nextSlot($map->id, 'left', 'new'));
        $this->assertSame(['x' => 0.0, 'y' => 288.0], $placement->nextSlot($map->id, 'bottom', 'new'));
        $this->assertSame(['x' => 0.0, 'y' => -144.0], $placement->nextSlot($map->id, 'top', 'new'));
    }

    public function test_a_new_column_clears_a_wide_image_too(): void
    {
        $map = Map::factory()->create();
        $this->place($map, 0, 0);
        $asset = ImageAsset::create(['name' => 'a', 'path' => 'image-assets/a.png', 'mime' => 'image/png', 'version' => 'v', 'width' => 600, 'height' => 100]);
        MapImage::create(['map_id' => $map->id, 'image_asset_id' => $asset->id, 'x' => 0, 'y' => 300, 'width' => 600]);

        // Beyond the image's right edge (600 + 32 margin), on the grid.
        $this->assertSame(['x' => 640.0, 'y' => 0.0], app(MapPlacement::class)->nextSlot($map->id, 'right', 'new'));
    }

    public function test_a_stored_position_is_kept_when_free_and_replaced_when_taken(): void
    {
        $map = Map::factory()->create();
        $this->place($map, 0, 0);
        $placement = app(MapPlacement::class);

        // Free spot: kept as it is.
        $this->assertSame(['x' => 800.0, 'y' => 400.0], $placement->positionFor($map->id, 800, 400, 'right'));
        // On top of the card: the next free slot instead.
        $this->assertSame(['x' => 0.0, 'y' => 144.0], $placement->positionFor($map->id, 10, 10, 'right'));
        // 0,0 is the column default, not a chosen position.
        $this->assertSame(['x' => 0.0, 'y' => 144.0], $placement->positionFor($map->id, 0, 0, 'right'));
    }

    public function test_a_batch_with_a_new_column_fills_down_it(): void
    {
        // The Add dialog's batch: the first device starts the new column, the rest fill it.
        $site = Map::factory()->create();
        $this->place($site, 0, 0);
        $this->place($site, 0, 144);
        $this->place($site, 0, 288);
        Subnet::factory()->create(['cidr' => '10.101.7.0/24', 'map_id' => $site->id]);

        $a = app(PromoteCandidate::class)($this->candidate('10.101.7.1'), ['placement_fill' => 'new']);
        $b = app(PromoteCandidate::class)($this->candidate('10.101.7.2'), ['placement_fill' => 'gaps']);

        $this->assertSame([240.0, 0.0], $this->position($a, $site));
        $this->assertSame([240.0, 144.0], $this->position($b, $site));
    }

    // --- Add overrides and a map that's gone ------------------------------------------------------

    public function test_add_takes_the_map_and_placement_from_the_request(): void
    {
        $this->actingAsUser();
        $rangeMap = Map::factory()->create();
        $chosen = Map::factory()->create();
        $this->place($chosen, 0, 0);
        Subnet::factory()->create(['cidr' => '10.101.7.0/24', 'map_id' => $rangeMap->id, 'placement' => 'right']);
        $candidate = $this->candidate('10.101.7.11');

        $id = $this->postJson("/api/discovery-candidates/{$candidate->id}/approve", [
            'map_id' => $chosen->id, 'placement' => 'bottom', 'placement_fill' => 'new',
        ])->assertCreated()->json('data.id');

        $device = Device::findOrFail($id);
        $this->assertSame([$chosen->id], $this->mapsOf($device));
        $this->assertSame([0.0, 144.0], $this->position($device, $chosen)); // a new row under the card
    }

    public function test_add_without_overrides_uses_the_ranges_settings(): void
    {
        $this->actingAsUser();
        $rangeMap = Map::factory()->create();
        $this->place($rangeMap, 0, 0);
        Subnet::factory()->create(['cidr' => '10.101.7.0/24', 'map_id' => $rangeMap->id, 'placement' => 'top', 'placement_fill' => 'new']);
        $candidate = $this->candidate('10.101.7.11');

        $id = $this->postJson("/api/discovery-candidates/{$candidate->id}/approve", ['map_id' => null])
            ->assertCreated()->json('data.id');

        $this->assertSame([0.0, -144.0], $this->position(Device::findOrFail($id), $rangeMap));
    }

    public function test_bad_add_overrides_are_rejected(): void
    {
        $this->actingAsUser();
        $candidate = $this->candidate('10.101.7.11');
        $url = "/api/discovery-candidates/{$candidate->id}/approve";

        $this->postJson($url, ['map_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('map_id');
        $this->postJson($url, ['placement' => 'diagonal'])->assertUnprocessable()->assertJsonValidationErrors('placement');
        $this->postJson($url, ['placement_fill' => 'sometimes'])->assertUnprocessable()->assertJsonValidationErrors('placement_fill');
        $this->assertSame(DiscoveryStatus::New, $candidate->fresh()->status);
    }

    public function test_adding_to_a_map_that_is_gone_adds_nothing(): void
    {
        $map = Map::factory()->create();
        $mapId = $map->id;
        $map->delete(); // deleted after the request was validated
        $candidate = $this->candidate('10.101.7.11');

        try {
            app(PromoteCandidate::class)($candidate, ['map_id' => $mapId]);
            $this->fail('Expected TargetMapGone');
        } catch (TargetMapGone) {
        }

        // The whole Add rolled back: no device, and the host is still in the queue.
        $this->assertFalse(Device::where('mgmt_ip', '10.101.7.11')->exists());
        $this->assertSame(DiscoveryStatus::New, $candidate->fresh()->status);
    }

    public function test_a_map_deleted_during_add_is_a_conflict_not_a_server_error(): void
    {
        $this->actingAsUser();
        $candidate = $this->candidate('10.101.7.11');
        $this->mock(PromoteCandidate::class)->shouldReceive('__invoke')->andThrow(new TargetMapGone('That map was deleted.'));

        $this->postJson("/api/discovery-candidates/{$candidate->id}/approve")
            ->assertStatus(409)
            ->assertJsonPath('message', 'That map was deleted.');
    }

    // --- Promote (the Add button) -------------------------------------------------------------

    public function test_add_puts_the_device_on_its_subnets_map_only(): void
    {
        $default = Map::default(); // seeded by the migrations
        $site = Map::factory()->create();
        Subnet::factory()->create(['cidr' => '10.101.7.0/24', 'map_id' => $site->id]);

        $device = app(PromoteCandidate::class)($this->candidate('10.101.7.11'));

        $this->assertSame([$site->id], $this->mapsOf($device));
        $this->assertNotContains($default->id, $this->mapsOf($device));
    }

    public function test_the_most_specific_subnet_wins(): void
    {
        $region = Map::factory()->create();
        $building = Map::factory()->create();
        Subnet::factory()->create(['cidr' => '10.101.0.0/16', 'map_id' => $region->id]);
        Subnet::factory()->create(['cidr' => '10.101.7.0/24', 'map_id' => $building->id]);

        $inBuilding = app(PromoteCandidate::class)($this->candidate('10.101.7.11'));
        $elsewhere = app(PromoteCandidate::class)($this->candidate('10.101.9.5'));

        $this->assertSame([$building->id], $this->mapsOf($inBuilding));
        $this->assertSame([$region->id], $this->mapsOf($elsewhere));
    }

    public function test_a_subnet_without_a_map_uses_the_default_map_at_its_own_placement(): void
    {
        $default = Map::default(); // seeded by the migrations
        $this->place($default, 0, 0);
        $this->place($default, 240, 0);
        Subnet::factory()->create(['cidr' => '10.5.5.0/24', 'map_id' => null, 'placement' => 'top']);

        $device = app(PromoteCandidate::class)($this->candidate('10.5.5.5'));

        $this->assertSame([$default->id], $this->mapsOf($device));
        $this->assertSame([480.0, 0.0], $this->position($device, $default));
    }

    public function test_no_matching_subnet_means_the_default_map(): void
    {
        $default = Map::default(); // seeded by the migrations
        Subnet::factory()->create(['cidr' => '192.168.1.0/24', 'map_id' => Map::factory()->create()->id]);

        $device = app(PromoteCandidate::class)($this->candidate('10.9.9.9'));

        $this->assertSame([$default->id], $this->mapsOf($device));
    }

    public function test_an_agents_subnet_only_applies_to_hosts_that_agent_found(): void
    {
        $default = Map::default(); // seeded by the migrations
        $siteMap = Map::factory()->create();
        $agent = Agent::factory()->create();
        Subnet::factory()->create(['cidr' => '10.20.0.0/24', 'agent_id' => $agent->id, 'map_id' => $siteMap->id]);

        $viaAgent = app(PromoteCandidate::class)($this->candidate('10.20.0.5', $agent->id));
        $central = app(PromoteCandidate::class)($this->candidate('10.20.0.5'));

        $this->assertSame([$siteMap->id], $this->mapsOf($viaAgent));
        $this->assertSame([$default->id], $this->mapsOf($central));
    }

    public function test_devices_added_one_after_another_never_share_a_slot(): void
    {
        $site = Map::factory()->create();
        Subnet::factory()->create(['cidr' => '10.101.7.0/24', 'map_id' => $site->id, 'placement' => 'right']);

        $a = app(PromoteCandidate::class)($this->candidate('10.101.7.1'));
        $b = app(PromoteCandidate::class)($this->candidate('10.101.7.2'));
        $c = app(PromoteCandidate::class)($this->candidate('10.101.7.3'));

        $this->assertSame([0.0, 0.0], $this->position($a, $site));
        $this->assertSame([0.0, 144.0], $this->position($b, $site));
        $this->assertSame([0.0, 288.0], $this->position($c, $site));
    }

    public function test_an_existing_device_is_reused_and_left_where_it_is(): void
    {
        $default = Map::default(); // seeded by the migrations
        $site = Map::factory()->create();
        Subnet::factory()->create(['cidr' => '10.101.7.0/24', 'map_id' => $site->id]);
        $existing = Device::factory()->create(['mgmt_ip' => '10.101.7.11']);
        DeviceMapPosition::create(['device_id' => $existing->id, 'map_id' => $default->id, 'x' => 50, 'y' => 60]);

        $device = app(PromoteCandidate::class)($this->candidate('10.101.7.11'));

        $this->assertSame($existing->id, $device->id);
        $this->assertSame([$default->id], $this->mapsOf($device));
        $this->assertSame([50.0, 60.0], $this->position($device, $default));
    }

    // --- Subnet + candidate API ---------------------------------------------------------------

    public function test_a_subnet_stores_its_map_and_placement(): void
    {
        $this->actingAsUser();
        $map = Map::factory()->create();

        $id = $this->postJson('/api/subnets', ['cidr' => '10.101.7.0/24', 'map_id' => $map->id, 'placement' => 'bottom', 'placement_fill' => 'new'])
            ->assertCreated()
            ->assertJsonPath('data.map_id', $map->id)
            ->assertJsonPath('data.placement', 'bottom')
            ->assertJsonPath('data.placement_fill', 'new')
            ->json('data.id');

        $this->patchJson("/api/subnets/{$id}", ['map_id' => null, 'placement' => 'left', 'placement_fill' => 'gaps'])
            ->assertOk()
            ->assertJsonPath('data.map_id', null)
            ->assertJsonPath('data.placement', 'left')
            ->assertJsonPath('data.placement_fill', 'gaps');
    }

    public function test_a_new_subnet_defaults_to_the_default_map_down_the_right(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/subnets', ['cidr' => '10.101.8.0/24'])
            ->assertCreated()
            ->assertJsonPath('data.map_id', null)
            ->assertJsonPath('data.placement', 'right')
            ->assertJsonPath('data.placement_fill', 'gaps');
    }

    public function test_a_bad_map_or_placement_is_rejected(): void
    {
        $this->actingAsUser();

        $this->postJson('/api/subnets', ['cidr' => '10.101.7.0/24', 'map_id' => 999999])->assertUnprocessable();
        $this->postJson('/api/subnets', ['cidr' => '10.101.7.0/24', 'placement' => 'diagonal'])->assertUnprocessable();
        $this->postJson('/api/subnets', ['cidr' => '10.101.7.0/24', 'placement_fill' => 'sometimes'])->assertUnprocessable();
    }

    public function test_deleting_the_map_puts_the_subnet_back_on_the_default_map(): void
    {
        $map = Map::factory()->create();
        $subnet = Subnet::factory()->create(['cidr' => '10.101.7.0/24', 'map_id' => $map->id]);

        $map->delete();

        $this->assertNull($subnet->fresh()->map_id);
    }

    public function test_the_review_queue_says_which_map_add_will_use(): void
    {
        $this->actingAsUser();
        $default = Map::default(); // seeded by the migrations
        $site = Map::factory()->create(['name' => 'Building 7']);
        Subnet::factory()->create(['cidr' => '10.101.7.0/24', 'map_id' => $site->id, 'placement' => 'bottom', 'placement_fill' => 'new']);
        $this->candidate('10.101.7.11');
        $this->candidate('10.9.9.9');

        $rows = collect($this->getJson('/api/discovery-candidates')->assertOk()->json('data'))->keyBy('ip');

        $this->assertSame('Building 7', $rows['10.101.7.11']['target_map']['name']);
        $this->assertSame(['placement' => 'bottom', 'placement_fill' => 'new'], $rows['10.101.7.11']['target_placement']);
        $this->assertSame($default->name, $rows['10.9.9.9']['target_map']['name']);
        $this->assertSame(['placement' => 'right', 'placement_fill' => 'gaps'], $rows['10.9.9.9']['target_placement']);
    }
}
