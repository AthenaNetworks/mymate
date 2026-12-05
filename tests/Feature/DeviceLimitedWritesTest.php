<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two limited writes a role can grant (GitHub #122): moving a device's pin on the geo map and
 * editing its note. Map-scoped roles only grant them on their maps (and sub-maps), and every change
 * made through a role is recorded; an admin's isn't.
 */
class DeviceLimitedWritesTest extends TestCase
{
    use RefreshDatabase;

    private Map $north;

    private Map $northTown;

    private Map $south;

    private Device $northDevice;

    private Device $townDevice;

    private Device $southDevice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->north = Map::factory()->create(['name' => 'North']);
        $this->northTown = Map::factory()->create(['name' => 'North town', 'parent_map_id' => $this->north->id]);
        $this->south = Map::factory()->create(['name' => 'South']);
        $this->northDevice = $this->deviceOn($this->north, 'north-rtr');
        $this->townDevice = $this->deviceOn($this->northTown, 'town-ap');
        $this->southDevice = $this->deviceOn($this->south, 'south-rtr');
    }

    private function deviceOn(Map $map, string $name): Device
    {
        $device = Device::factory()->create(['name' => $name]);
        DeviceMapPosition::create(['device_id' => $device->id, 'map_id' => $map->id, 'x' => 0, 'y' => 0]);

        return $device;
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<Map>|null  $maps  null = not map-scoped
     */
    private function role(array $permissions, ?array $maps = null): Role
    {
        $role = new Role(['name' => 'Role '.uniqid()]);
        $role->permissions = $permissions;
        $role->map_scoped = $maps !== null;
        $role->save();
        $role->maps()->sync(array_map(fn (Map $m) => $m->id, $maps ?? []));

        return $role;
    }

    /** @param  list<string>  $permissions */
    private function operatorWith(array $permissions, ?array $maps = null): User
    {
        $user = User::factory()->create();
        $user->roles()->attach($this->role($permissions, $maps)->id);

        return $user;
    }

    private function move(Device $device, float $lat = -33.8688, float $lng = 151.2093)
    {
        return $this->patchJson("/api/devices/{$device->id}/location", ['latitude' => $lat, 'longitude' => $lng]);
    }

    // --- Without the permission ------------------------------------------------

    public function test_without_a_role_an_operator_can_do_neither(): void
    {
        foreach ([User::factory()->create(), $this->operatorWith(['outages'])] as $user) {
            $this->actingAs($user);
            $this->move($this->northDevice)->assertForbidden();
            $this->putJson("/api/devices/{$this->northDevice->id}/note", ['note' => 'hi'])->assertForbidden();
        }

        $this->assertNull($this->northDevice->fresh()->latitude);
        $this->assertNull($this->northDevice->fresh()->note);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_one_permission_does_not_grant_the_other(): void
    {
        $this->actingAs($this->operatorWith(['devices.location']));
        $this->putJson("/api/devices/{$this->northDevice->id}/note", ['note' => 'hi'])->assertForbidden();

        $this->actingAs($this->operatorWith(['devices.note']));
        $this->move($this->northDevice)->assertForbidden();
    }

    // --- Moving a pin --------------------------------------------------------------

    public function test_a_role_lets_an_operator_move_a_pin_and_the_move_is_recorded(): void
    {
        $user = $this->operatorWith(['devices.location']);
        $role = $user->roles()->first();

        $this->actingAs($user);
        $this->move($this->southDevice)->assertOk()
            ->assertJsonPath('data.latitude', -33.8688)
            ->assertJsonPath('data.geo_source', 'manual')
            ->assertJsonPath('data.can.location', true)
            ->assertJsonPath('data.can.note', false);

        $log = AuditLog::sole();
        $this->assertSame($user->id, $log->user_id);
        $this->assertSame($user->name, $log->user_name);
        $this->assertSame('devices.location', $log->action);
        $this->assertSame('device', $log->subject_type);
        $this->assertSame($this->southDevice->id, $log->subject_id);
        $this->assertSame('south-rtr', $log->subject_name);
        $this->assertSame([$role->id], $log->role_ids);
        $this->assertSame(['from' => null, 'to' => -33.8688], $log->changes['latitude']);
        $this->assertSame(['from' => null, 'to' => 151.2093], $log->changes['longitude']);

        // Moving it to where it already is changes nothing and records nothing.
        $this->move($this->southDevice)->assertOk();
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_the_permission_only_opens_its_own_endpoint(): void
    {
        $this->actingAs($this->operatorWith(['devices.location', 'devices.note']));

        // The general device update stays admin-only, coordinates included.
        $this->patchJson("/api/devices/{$this->northDevice->id}", ['latitude' => 1, 'longitude' => 1])->assertForbidden();
        $this->patchJson("/api/devices/{$this->northDevice->id}", ['name' => 'renamed'])->assertForbidden();
        $this->postJson("/api/devices/{$this->northDevice->id}/use-snmp-location")->assertForbidden();
        $this->deleteJson("/api/devices/{$this->northDevice->id}/map-positions")->assertForbidden();
        $this->assertSame('north-rtr', $this->northDevice->fresh()->name);
    }

    public function test_a_map_scoped_role_only_applies_on_its_maps_and_their_sub_maps(): void
    {
        $this->actingAs($this->operatorWith(['devices.location', 'devices.note'], [$this->north]));

        $this->move($this->northDevice)->assertOk();
        $this->move($this->townDevice)->assertOk();
        $this->move($this->southDevice)->assertForbidden();
        $this->putJson("/api/devices/{$this->southDevice->id}/note", ['note' => 'x'])->assertForbidden();
        $this->getJson("/api/devices/{$this->southDevice->id}")->assertOk()
            ->assertJsonPath('data.can.location', false)
            ->assertJsonPath('data.can.note', false);
        $this->getJson("/api/devices/{$this->townDevice->id}")->assertOk()
            ->assertJsonPath('data.can.location', true);

        $this->assertNull($this->southDevice->fresh()->latitude);
    }

    public function test_a_map_scoped_role_whose_maps_are_gone_grants_nowhere(): void
    {
        $user = $this->operatorWith(['devices.location'], [$this->south]);
        $this->south->delete();

        $this->actingAs($user);
        $this->move($this->northDevice)->assertForbidden();
        $this->move($this->southDevice)->assertForbidden();
        $this->assertSame([], $this->getJson('/api/user')->assertOk()->json('permission_maps')['devices.location']);
    }

    public function test_an_unscoped_and_a_scoped_role_combine_to_the_wider_one(): void
    {
        $user = $this->operatorWith(['devices.location'], [$this->north]);
        $user->roles()->attach($this->role(['devices.location'])->id);

        $this->actingAs($user);
        $this->move($this->southDevice)->assertOk();
    }

    public function test_the_log_credits_only_the_roles_that_cover_the_device(): void
    {
        $user = $this->operatorWith(['devices.note'], [$this->north]);
        $northRole = $user->roles()->sole();
        $southRole = $this->role(['devices.note'], [$this->south]);
        $anywhere = $this->role(['devices.note']);
        $user->roles()->attach([$southRole->id, $anywhere->id]);

        $this->actingAs($user);
        $this->putJson("/api/devices/{$this->townDevice->id}/note", ['note' => 'Rack 2'])->assertOk();

        $this->assertEqualsCanonicalizing([$northRole->id, $anywhere->id], AuditLog::sole()->role_ids);
    }

    public function test_a_role_never_reveals_maps_a_restricted_operator_cannot_see(): void
    {
        $user = User::factory()->create(['restricted' => true]);
        $user->maps()->attach($this->north->id);
        $user->roles()->attach($this->role(['devices.note'], [$this->north, $this->south])->id);

        $this->actingAs($user);
        $maps = $this->getJson('/api/user')->assertOk()->json('permission_maps')['devices.note'];
        $this->assertEqualsCanonicalizing([$this->north->id, $this->northTown->id], $maps);
        $this->putJson("/api/devices/{$this->northDevice->id}/note", ['note' => 'x'])->assertOk();
        $this->putJson("/api/devices/{$this->southDevice->id}/note", ['note' => 'x'])->assertNotFound();
    }

    public function test_a_restricted_operator_never_reaches_a_device_outside_their_maps(): void
    {
        $user = User::factory()->create(['restricted' => true]);
        $user->maps()->attach($this->north->id);
        $user->roles()->attach($this->role(['devices.location', 'devices.note'])->id);

        $this->actingAs($user);
        $this->move($this->northDevice)->assertOk();
        $this->move($this->southDevice)->assertNotFound();
        $this->putJson("/api/devices/{$this->southDevice->id}/note", ['note' => 'x'])->assertNotFound();
    }

    public function test_a_groups_role_grants_the_write_to_its_members(): void
    {
        $group = new UserGroup(['name' => 'Field']);
        $group->restricted = false;
        $group->save();
        $group->roles()->attach($this->role(['devices.note'], [$this->north])->id);
        $user = User::factory()->create();
        $user->groups()->attach($group->id);

        $this->actingAs($user);
        $this->putJson("/api/devices/{$this->northDevice->id}/note", ['note' => 'Rack 2'])->assertOk();
        $this->putJson("/api/devices/{$this->southDevice->id}/note", ['note' => 'Rack 2'])->assertForbidden();
    }

    // --- Notes -------------------------------------------------------------------

    public function test_a_role_lets_an_operator_set_and_clear_a_note(): void
    {
        $this->actingAs($this->operatorWith(['devices.note']));

        $this->putJson("/api/devices/{$this->northDevice->id}/note", ['note' => 'Moved to the site office, rack 2'])
            ->assertOk()->assertJsonPath('data.note', 'Moved to the site office, rack 2');
        $this->putJson("/api/devices/{$this->northDevice->id}/note", ['note' => null])
            ->assertOk()->assertJsonPath('data.note', null);

        $logs = AuditLog::orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame(['note' => ['from' => null, 'to' => 'Moved to the site office, rack 2']], $logs[0]->changes);
        $this->assertSame(['note' => ['from' => 'Moved to the site office, rack 2', 'to' => null]], $logs[1]->changes);
    }

    public function test_input_is_validated(): void
    {
        $this->actingAs($this->operatorWith(['devices.location', 'devices.note']));

        $this->patchJson("/api/devices/{$this->northDevice->id}/location", ['latitude' => 91, 'longitude' => 0])
            ->assertUnprocessable()->assertJsonValidationErrors('latitude');
        $this->patchJson("/api/devices/{$this->northDevice->id}/location", ['latitude' => 10])
            ->assertUnprocessable()->assertJsonValidationErrors('longitude');
        $this->putJson("/api/devices/{$this->northDevice->id}/note", [])
            ->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->putJson("/api/devices/{$this->northDevice->id}/note", ['note' => str_repeat('x', 5001)])
            ->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->assertDatabaseCount('audit_logs', 0);
    }

    // --- Admins ------------------------------------------------------------------------

    public function test_an_admin_uses_both_endpoints_and_is_not_recorded(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        $this->move($this->southDevice)->assertOk();
        $this->putJson("/api/devices/{$this->southDevice->id}/note", ['note' => 'core'])->assertOk()
            ->assertJsonPath('data.can.note', true);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    // --- The geo feed ------------------------------------------------------------------

    public function test_the_geo_feed_says_which_pins_the_caller_may_drag(): void
    {
        foreach ([$this->northDevice, $this->townDevice, $this->southDevice] as $d) {
            $d->update(['latitude' => -33, 'longitude' => 151]);
        }

        $this->actingAs(User::factory()->admin()->create())->getJson('/api/geo/devices')->assertOk()->assertJsonPath('meta.movable', true);
        $this->actingAs(User::factory()->create())->getJson('/api/geo/devices')->assertOk()->assertJsonPath('meta.movable', false);
        $this->actingAs($this->operatorWith(['devices.location']))->getJson('/api/geo/devices')->assertOk()->assertJsonPath('meta.movable', true);

        $ids = $this->actingAs($this->operatorWith(['devices.location'], [$this->north]))
            ->getJson('/api/geo/devices')->assertOk()->json('meta.movable');
        sort($ids);
        $this->assertSame([$this->northDevice->id, $this->townDevice->id], $ids);
    }
}
