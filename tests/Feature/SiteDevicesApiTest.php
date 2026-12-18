<?php

namespace Tests\Feature;

use App\Enums\DeviceType;
use App\Models\Device;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A site's devices on the Sites page: listing, adding and removing by hand, finding ones to add. */
class SiteDevicesApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_shows_blocks_and_how_devices_got_there(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create();
        Device::factory()->create(['site_id' => $site->id, 'mgmt_ip' => '10.4.0.1', 'site_source' => 'suggested']);
        Device::factory()->create(['site_id' => $site->id, 'mgmt_ip' => '10.4.0.2', 'site_source' => 'suggested']);
        Device::factory()->create(['site_id' => $site->id, 'mgmt_ip' => '10.13.0.5', 'site_source' => 'manual']);

        $this->getJson('/api/sites')->assertOk()
            ->assertJsonPath('data.0.blocks', ['10.4.x', '10.13.x'])
            ->assertJsonPath('data.0.sources', ['suggested' => 2, 'manual' => 1]);
    }

    public function test_several_sites_get_one_kind(): void
    {
        $this->actingAsUser();
        $a = Site::factory()->create(['kind' => 'other']);
        $b = Site::factory()->create(['kind' => 'other']);
        $c = Site::factory()->create(['kind' => 'other']);

        $this->postJson('/api/sites/kind', ['site_ids' => [$a->id, $b->id, 999999], 'kind' => 'tower'])
            ->assertOk()->assertJsonPath('data.updated', 2);
        $this->assertSame(['tower', 'tower', 'other'], [$a->fresh()->kind, $b->fresh()->kind, $c->fresh()->kind]);

        $this->postJson('/api/sites/kind', ['site_ids' => [$a->id], 'kind' => 'no-such-kind'])->assertUnprocessable();
        $this->postJson('/api/sites/kind', ['site_ids' => [], 'kind' => 'tower'])->assertUnprocessable();
    }

    public function test_only_admins_change_kinds_in_bulk(): void
    {
        $this->actingAs(User::factory()->create());
        $site = Site::factory()->create(['kind' => 'other']);

        $this->postJson('/api/sites/kind', ['site_ids' => [$site->id], 'kind' => 'tower'])->assertForbidden();
        $this->assertSame('other', $site->fresh()->kind);
    }

    public function test_devices_are_listed_added_and_removed_by_hand(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create();
        $other = Site::factory()->create();
        $a = Device::factory()->create(['name' => 'A', 'site_id' => $site->id, 'site_source' => 'suggested']);
        $b = Device::factory()->create(['name' => 'B', 'site_id' => $other->id, 'site_source' => 'import']);
        $c = Device::factory()->create(['name' => 'C']);

        $this->getJson("/api/sites/{$site->id}/devices")->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.site_source', 'suggested');

        $this->postJson("/api/sites/{$site->id}/devices", ['device_ids' => [$b->id, $c->id]])->assertOk()->assertJsonPath('data.assigned', 2);
        $this->assertSame([$site->id, 'manual'], [$b->fresh()->site_id, $b->fresh()->site_source]);

        // Removing only touches devices at this site, and remembers "no site" as a manual choice.
        $this->postJson("/api/sites/{$other->id}/devices/remove", ['device_ids' => [$a->id]])->assertOk()->assertJsonPath('data.removed', 0);
        $this->postJson("/api/sites/{$site->id}/devices/remove", ['device_ids' => [$a->id]])->assertOk()->assertJsonPath('data.removed', 1);
        $this->assertSame([null, 'manual'], [$a->fresh()->site_id, $a->fresh()->site_source]);
    }

    public function test_candidates_by_search_behind_a_device_or_address_range(): void
    {
        $this->actingAsUser();
        $site = Site::factory()->create(['name' => 'Sullivan IN']);
        $router = Device::factory()->create(['name' => 'Field1 router', 'device_type' => DeviceType::Router, 'mgmt_ip' => '10.138.1.1']);
        $ap = Device::factory()->create(['name' => 'Field1 AP2', 'device_type' => DeviceType::Ap, 'mgmt_ip' => '10.138.0.22', 'parent_device_id' => $router->id]);
        $here = Device::factory()->create(['name' => 'Office SW1', 'mgmt_ip' => '10.122.0.11', 'site_id' => $site->id]);
        Device::factory()->create(['name' => 'ISP', 'device_type' => DeviceType::Internet, 'mgmt_ip' => '203.0.113.9']);

        $q = $this->getJson("/api/sites/{$site->id}/candidates?q=field1")->assertOk();
        $this->assertSame(['Field1 AP2', 'Field1 router'], array_column($q->json('data'), 'name'));
        $this->assertSame('Field1 router', $q->json('data.0.grouping'));
        $this->assertFalse($q->json('data.0.here'));

        $this->assertEqualsCanonicalizing([$router->id, $ap->id], array_column($this->getJson("/api/sites/{$site->id}/candidates?behind={$router->id}")->json('data'), 'id'));

        $r = $this->getJson("/api/sites/{$site->id}/candidates?cidr=10.122.0.0/16")->assertOk();
        $this->assertSame([$here->id], array_column($r->json('data'), 'id'));
        $this->assertTrue($r->json('data.0.here'));
        $this->assertSame(['id' => $site->id, 'name' => 'Sullivan IN'], $r->json('data.0.site'));

        $this->getJson("/api/sites/{$site->id}/candidates?cidr=10.122.0.0/40")->assertStatus(422);
        $this->getJson("/api/sites/{$site->id}/candidates")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_only_admins_change_a_sites_devices(): void
    {
        $this->actingAs(User::factory()->create());
        $site = Site::factory()->create();
        $d = Device::factory()->create();

        $this->getJson("/api/sites/{$site->id}/devices")->assertOk();
        $this->postJson("/api/sites/{$site->id}/devices", ['device_ids' => [$d->id]])->assertForbidden();
    }
}
