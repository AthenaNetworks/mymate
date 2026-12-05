<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pins what each access level can do on a handful of representative endpoints, so the role
 * system (GitHub #122) can be checked against today's behaviour: an admin does everything, an
 * operator reads everything and writes nothing, a restricted operator reads only their maps and
 * the map-viewing surface. Written before the roles change and kept unchanged by it.
 */
class AccessLevelBaselineTest extends TestCase
{
    use RefreshDatabase;

    private Map $mine;

    private Device $myDevice;

    private Device $theirDevice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mine = Map::factory()->create(['name' => 'Mine']);
        $theirs = Map::factory()->create(['name' => 'Theirs']);
        $this->myDevice = Device::factory()->create();
        $this->theirDevice = Device::factory()->create();
        DeviceMapPosition::create(['device_id' => $this->myDevice->id, 'map_id' => $this->mine->id, 'x' => 0, 'y' => 0]);
        DeviceMapPosition::create(['device_id' => $this->theirDevice->id, 'map_id' => $theirs->id, 'x' => 0, 'y' => 0]);
        Outage::factory()->for($this->myDevice)->create();
        Outage::factory()->for($this->theirDevice)->create();
    }

    private function restricted(): User
    {
        $user = User::factory()->create(['restricted' => true]);
        $user->maps()->attach($this->mine->id);

        return $user;
    }

    public function test_an_admin_reads_and_writes_everything(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->getJson('/api/devices')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/outages')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/user-groups')->assertOk();
        $this->getJson('/api/agents')->assertOk();
        $this->patchJson("/api/devices/{$this->theirDevice->id}", ['latitude' => -33.5, 'longitude' => 151.2])->assertOk();
        $this->patchJson("/api/devices/{$this->theirDevice->id}", ['name' => 'renamed'])->assertOk();
        $this->postJson('/api/maps', ['name' => 'New'])->assertCreated();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('is_admin', true)
            ->assertJsonPath('restricted', false)
            ->assertJsonPath('can_view_outages', true);
    }

    public function test_an_operator_reads_everything_and_writes_nothing(): void
    {
        $this->actingAs(User::factory()->create());

        $this->getJson('/api/devices')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/outages')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/agents')->assertOk();
        $this->getJson('/api/user-groups')->assertForbidden();
        $this->patchJson("/api/devices/{$this->myDevice->id}", ['latitude' => -33.5, 'longitude' => 151.2])->assertForbidden();
        $this->patchJson("/api/devices/{$this->myDevice->id}", ['name' => 'renamed'])->assertForbidden();
        $this->postJson('/api/maps', ['name' => 'New'])->assertForbidden();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('is_admin', false)
            ->assertJsonPath('restricted', false)
            ->assertJsonPath('can_view_outages', true)
            ->assertJsonPath('permissions', ['outages']);

        $this->assertNull($this->myDevice->fresh()->latitude);
    }

    public function test_a_restricted_operator_reads_only_their_maps_and_writes_nothing(): void
    {
        $this->actingAs($this->restricted());

        $this->getJson('/api/devices')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/devices/{$this->myDevice->id}")->assertOk();
        $this->getJson("/api/devices/{$this->theirDevice->id}")->assertNotFound();
        $this->getJson('/api/outages')->assertForbidden();
        $this->getJson('/api/agents')->assertForbidden();
        $this->getJson('/api/user-groups')->assertForbidden();
        $this->patchJson("/api/devices/{$this->myDevice->id}", ['latitude' => -33.5, 'longitude' => 151.2])->assertForbidden();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('is_admin', false)
            ->assertJsonPath('restricted', true)
            ->assertJsonPath('can_view_outages', false)
            ->assertJsonPath('permissions', []);
    }

    public function test_a_restricted_group_restricts_its_members_and_an_unrestricted_one_does_not(): void
    {
        $restrictedGroup = new UserGroup(['name' => 'Field']);
        $restrictedGroup->restricted = true;
        $restrictedGroup->save();
        $restrictedGroup->maps()->attach($this->mine->id);
        $openGroup = new UserGroup(['name' => 'NOC']);
        $openGroup->restricted = false;
        $openGroup->save();

        $field = User::factory()->create();
        $field->groups()->attach($restrictedGroup->id);
        $noc = User::factory()->create();
        $noc->groups()->attach($openGroup->id);

        $this->actingAs($field)->getJson('/api/devices')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($field)->getJson('/api/outages')->assertForbidden();
        $this->actingAs($noc)->getJson('/api/devices')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($noc)->getJson('/api/outages')->assertOk();
        $this->actingAs($noc)->patchJson("/api/devices/{$this->myDevice->id}", ['name' => 'x'])->assertForbidden();
    }

    public function test_self_service_writes_follow_the_level(): void
    {
        // An operator manages their own API keys; a restricted operator is kept to the map surface.
        $this->actingAs(User::factory()->create())->postJson('/api/api-tokens', ['name' => 'script'])->assertCreated();
        $this->actingAs($this->restricted())->postJson('/api/api-tokens', ['name' => 'script'])->assertForbidden();
    }
}
