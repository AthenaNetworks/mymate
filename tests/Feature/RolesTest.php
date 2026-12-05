<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\DeviceMapPosition;
use App\Models\Map;
use App\Models\Outage;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Roles (GitHub #122): built-in roles are the access levels; custom roles add permissions to
 * operators and groups. Read permissions (outages, from #108) open a feature to a restricted
 * operator with rows still scoped to their maps.
 */
class RolesTest extends TestCase
{
    use RefreshDatabase;

    private Map $mine;

    private Device $myDevice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mine = Map::factory()->create(['name' => 'Mine']);
        $theirs = Map::factory()->create(['name' => 'Theirs']);
        $this->myDevice = Device::factory()->create();
        $theirDevice = Device::factory()->create();
        DeviceMapPosition::create(['device_id' => $this->myDevice->id, 'map_id' => $this->mine->id, 'x' => 0, 'y' => 0]);
        DeviceMapPosition::create(['device_id' => $theirDevice->id, 'map_id' => $theirs->id, 'x' => 0, 'y' => 0]);
        Outage::factory()->for($this->myDevice)->create();
        Outage::factory()->for($theirDevice)->create();
    }

    /** @param  list<string>  $permissions */
    private function role(string $name, array $permissions): Role
    {
        $role = new Role(['name' => $name]);
        $role->permissions = $permissions;
        $role->save();

        return $role;
    }

    private function restricted(): User
    {
        $user = User::factory()->create(['restricted' => true]);
        $user->maps()->attach($this->mine->id);

        return $user;
    }

    private function restrictedGroup(bool $restricted = true): UserGroup
    {
        $group = new UserGroup(['name' => 'Field techs']);
        $group->restricted = $restricted;
        $group->save();
        $group->maps()->attach($this->mine->id);

        return $group;
    }

    // --- Built-in roles -------------------------------------------------------

    public function test_the_built_in_roles_are_the_access_levels(): void
    {
        $this->restricted();
        User::factory()->count(2)->create();
        $admin = User::factory()->admin()->create();

        $res = $this->actingAs($admin)->getJson('/api/roles')->assertOk();
        $builtIn = collect($res->json('data'))->where('built_in', true)->keyBy('key');

        $this->assertSame(['admin', 'operator', 'restricted'], $builtIn->keys()->all());
        $this->assertSame(1, $builtIn['admin']['user_count']);
        $this->assertSame(2, $builtIn['operator']['user_count']);
        $this->assertSame(1, $builtIn['restricted']['user_count']);
        $this->assertSame(['outages', 'devices.location', 'devices.note'], $builtIn['admin']['permissions']);
        $this->assertSame(['outages'], $builtIn['operator']['permissions']);
        $this->assertSame([], $builtIn['restricted']['permissions']);
        $this->assertSame(['outages', 'devices.location', 'devices.note'], array_column($res->json('meta.permissions'), 'key'));

        $this->assertSame('admin', $admin->level());
        $this->assertSame('restricted', User::where('restricted', true)->first()->level());
    }

    public function test_built_in_roles_cannot_be_edited_or_deleted(): void
    {
        $operator = Role::where('key', 'operator')->first();
        $this->actingAs(User::factory()->admin()->create());

        $this->putJson("/api/roles/{$operator->id}", ['permissions' => ['devices.note']])
            ->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->deleteJson("/api/roles/{$operator->id}")->assertUnprocessable();
        $this->assertDatabaseHas('roles', ['id' => $operator->id, 'name' => 'Operator']);
    }

    // --- Managing custom roles ------------------------------------------------

    public function test_an_admin_creates_edits_and_deletes_a_custom_role(): void
    {
        $user = User::factory()->create();
        $group = $this->restrictedGroup();
        $this->actingAs(User::factory()->admin()->create());

        $id = $this->postJson('/api/roles', [
            'name' => 'Site editors',
            'description' => 'Division managers',
            'permissions' => ['devices.note', 'devices.location'],
            'map_scoped' => true,
            'map_ids' => [$this->mine->id],
            'user_ids' => [$user->id],
            'group_ids' => [$group->id],
        ])->assertCreated()
            ->assertJsonPath('data.built_in', false)
            ->assertJsonPath('data.permissions', ['devices.location', 'devices.note'])
            ->assertJsonPath('data.map_scoped', true)
            ->assertJsonPath('data.map_ids', [$this->mine->id])
            ->assertJsonPath('data.user_ids', [$user->id])
            ->assertJsonPath('data.group_ids', [$group->id])
            ->json('data.id');

        $this->putJson("/api/roles/{$id}", ['permissions' => ['devices.note'], 'map_scoped' => false, 'user_ids' => []])
            ->assertOk()
            ->assertJsonPath('data.permissions', ['devices.note'])
            ->assertJsonPath('data.map_scoped', false)
            ->assertJsonPath('data.user_ids', [])
            ->assertJsonPath('data.group_ids', [$group->id]);

        // Deleting a role only takes access away, so it may go while still assigned.
        $this->deleteJson("/api/roles/{$id}")->assertNoContent();
        $this->assertDatabaseMissing('roles', ['id' => $id]);
        $this->assertDatabaseMissing('role_user_group', ['role_id' => $id]);
    }

    public function test_role_input_is_validated(): void
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        // Default deny: there is no key for settings, credentials, agents or operators.
        $this->postJson('/api/roles', ['name' => 'Too much', 'permissions' => ['settings']])
            ->assertUnprocessable()->assertJsonValidationErrors('permissions.0');
        $this->postJson('/api/roles', ['name' => 'Admins', 'user_ids' => [$admin->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('user_ids');
        $this->postJson('/api/roles', ['name' => 'Operator'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson('/api/roles', ['name' => 'Bad map', 'map_ids' => [999999]])
            ->assertUnprocessable()->assertJsonValidationErrors('map_ids.0');
    }

    public function test_only_an_admin_can_see_or_manage_roles(): void
    {
        $role = $this->role('Notes', ['devices.note']);

        foreach ([User::factory()->create(), $this->restricted()] as $user) {
            $this->actingAs($user);
            $this->getJson('/api/roles')->assertForbidden();
            $this->postJson('/api/roles', ['name' => 'Mine', 'permissions' => ['devices.note']])->assertForbidden();
            $this->putJson("/api/roles/{$role->id}", ['user_ids' => [$user->id]])->assertForbidden();
            $this->deleteJson("/api/roles/{$role->id}")->assertForbidden();
            $this->putJson("/api/users/{$user->id}", ['role_ids' => [$role->id]])->assertForbidden();
        }
        $this->assertDatabaseCount('role_user', 0);
    }

    // --- Assigning roles ------------------------------------------------------

    public function test_an_admin_assigns_roles_to_an_operator_and_a_group(): void
    {
        $role = $this->role('Notes', ['devices.note']);
        $user = User::factory()->create();
        $group = $this->restrictedGroup();
        $this->actingAs(User::factory()->admin()->create());

        $this->putJson("/api/users/{$user->id}", ['role_ids' => [$role->id]])
            ->assertOk()->assertJsonPath('role_ids', [$role->id])->assertJsonPath('level', 'operator');
        $this->putJson("/api/user-groups/{$group->id}", ['role_ids' => [$role->id]])
            ->assertOk()->assertJsonPath('role_ids', [$role->id]);

        // Built-in roles are the level, not an assignment.
        $builtIn = Role::where('key', 'admin')->first();
        $this->putJson("/api/users/{$user->id}", ['role_ids' => [$builtIn->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('role_ids.0');
        $this->putJson("/api/user-groups/{$group->id}", ['role_ids' => [$builtIn->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('role_ids.0');

        $this->postJson('/api/users', ['name' => 'New', 'email' => 'new@example.com', 'password' => 'Str0ngPassword', 'role_ids' => [$role->id]])
            ->assertCreated()->assertJsonPath('role_ids', [$role->id]);
    }

    public function test_making_an_operator_admin_drops_their_roles(): void
    {
        $role = $this->role('Notes', ['devices.note']);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        $this->actingAs(User::factory()->admin()->create())
            ->putJson("/api/users/{$user->id}", ['is_admin' => true])
            ->assertOk()->assertJsonPath('role_ids', [])->assertJsonPath('level', 'admin');
    }

    // --- What roles grant -----------------------------------------------------

    public function test_a_role_gives_a_restricted_operator_outages_for_their_devices_only(): void
    {
        $user = $this->restricted();
        $user->roles()->attach($this->role('Outages', ['outages'])->id);
        $this->actingAs($user);

        $this->getJson('/api/outages')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_id', $this->myDevice->id);
        $this->getJson('/api/outages/histogram?range=24h')->assertOk();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('can_view_outages', true)
            ->assertJsonPath('permissions', ['outages'])
            ->assertJsonPath('level', 'restricted');
    }

    public function test_a_groups_role_applies_to_its_members(): void
    {
        $group = $this->restrictedGroup();
        $group->roles()->attach($this->role('Outages', ['outages'])->id);
        $user = User::factory()->create();
        $user->groups()->attach($group->id);
        $this->actingAs($user);

        $this->getJson('/api/outages')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/user')->assertOk()->assertJsonPath('can_view_outages', true);
    }

    public function test_a_custom_role_grants_only_what_it_lists(): void
    {
        $user = $this->restricted();
        $user->roles()->attach($this->role('Notes', ['devices.note'])->id);
        $this->actingAs($user);

        $this->getJson('/api/outages')->assertForbidden();
        $this->getJson('/api/agents')->assertForbidden();
        $this->getJson('/api/credentials')->assertForbidden();
        $this->getJson('/api/settings')->assertForbidden();
        $this->deleteJson("/api/devices/{$this->myDevice->id}")->assertForbidden();
        $this->patchJson("/api/devices/{$this->myDevice->id}", ['name' => 'x'])->assertForbidden();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('permissions', ['devices.note'])
            ->assertJsonPath('permission_maps', ['devices.note' => null]);
    }

    public function test_an_operator_with_a_write_role_is_still_read_only_elsewhere(): void
    {
        $user = User::factory()->create();
        $user->roles()->attach($this->role('Field', ['devices.location', 'devices.note'])->id);
        $this->actingAs($user);

        $this->postJson('/api/maps', ['name' => 'New'])->assertForbidden();
        $this->deleteJson("/api/devices/{$this->myDevice->id}")->assertForbidden();
        $this->getJson('/api/user-groups')->assertForbidden();
        $this->getJson('/api/audit-log')->assertForbidden();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('level', 'operator')
            ->assertJsonPath('permissions', ['outages', 'devices.location', 'devices.note']);
    }

    public function test_permission_maps_show_where_a_map_scoped_role_applies(): void
    {
        $sub = Map::factory()->create(['name' => 'Sub', 'parent_map_id' => $this->mine->id]);
        $role = $this->role('North editors', ['devices.location']);
        $role->map_scoped = true;
        $role->save();
        $role->maps()->attach($this->mine->id);
        $user = User::factory()->create();
        $user->roles()->attach($role->id);

        $maps = $this->actingAs($user)->getJson('/api/user')->assertOk()->json('permission_maps')['devices.location'];
        sort($maps);
        $this->assertSame([$this->mine->id, $sub->id], $maps);

        $this->actingAs(User::factory()->admin()->create())->getJson('/api/user')->assertOk()
            ->assertJsonPath('permission_maps', ['devices.location' => null, 'devices.note' => null]);
    }
}
