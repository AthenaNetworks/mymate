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
 * Features a restricted operator can be let into beyond the maps (App\Support\RestrictedPermissions),
 * granted per operator or per restricted group. Outages is the first. A grant opens the routes;
 * the rows they get stay scoped to their devices.
 */
class RestrictedPermissionsTest extends TestCase
{
    use RefreshDatabase;

    /** Two maps with a device and an ongoing outage each. Returns [mine, myDevice, theirs, theirDevice]. */
    private function twoMaps(): array
    {
        $mine = Map::factory()->create(['name' => 'Mine']);
        $theirs = Map::factory()->create(['name' => 'Theirs']);
        $myDevice = Device::factory()->create();
        $theirDevice = Device::factory()->create();
        DeviceMapPosition::create(['device_id' => $myDevice->id, 'map_id' => $mine->id, 'x' => 0, 'y' => 0]);
        DeviceMapPosition::create(['device_id' => $theirDevice->id, 'map_id' => $theirs->id, 'x' => 0, 'y' => 0]);
        Outage::factory()->for($myDevice)->create();
        Outage::factory()->for($theirDevice)->create();

        return [$mine, $myDevice, $theirs, $theirDevice];
    }

    /** @param  list<string>  $permissions */
    private function restrictedOn(Map $map, array $permissions = []): User
    {
        $user = User::factory()->create(['is_admin' => false, 'restricted' => true, 'permissions' => $permissions]);
        $user->maps()->attach($map->id);

        return $user;
    }

    /** @param  list<string>  $permissions */
    private function restrictedGroup(Map $map, array $permissions = [], bool $restricted = true): UserGroup
    {
        $group = new UserGroup(['name' => 'Field techs']);
        $group->restricted = $restricted;
        $group->permissions = $permissions;
        $group->save();
        $group->maps()->attach($map->id);

        return $group;
    }

    public function test_a_restricted_operator_without_the_grant_is_kept_out_of_outages(): void
    {
        [$mine] = $this->twoMaps();
        $this->actingAs($this->restrictedOn($mine));

        $this->getJson('/api/outages')->assertForbidden();
        $this->getJson('/api/outages/histogram?range=24h')->assertForbidden();
        $this->getJson('/api/outages/count')->assertForbidden();
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('can_view_outages', false)
            ->assertJsonPath('permissions', []);
    }

    public function test_their_own_grant_lets_them_see_outages_for_their_devices_only(): void
    {
        [$mine, $myDevice] = $this->twoMaps();
        $this->actingAs($this->restrictedOn($mine, ['outages']));

        $this->getJson('/api/outages')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_id', $myDevice->id)
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.open', 1);
        $this->getJson('/api/outages/histogram?range=24h')->assertOk();
        $this->getJson('/api/outages/count')->assertOk()->assertJsonPath('data.open', 1);
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('can_view_outages', true)
            ->assertJsonPath('permissions', ['outages']);
    }

    public function test_a_restricted_groups_grant_lets_its_members_in(): void
    {
        [$mine, $myDevice] = $this->twoMaps();
        $user = User::factory()->create(['is_admin' => false, 'restricted' => false]);
        $user->groups()->attach($this->restrictedGroup($mine, ['outages'])->id);
        $this->actingAs($user);

        $this->getJson('/api/outages')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.device_id', $myDevice->id);
        $this->getJson('/api/outages/count')->assertOk()->assertJsonPath('data.open', 1);
        $this->getJson('/api/user')->assertOk()->assertJsonPath('can_view_outages', true);
    }

    public function test_a_group_without_the_grant_adds_nothing(): void
    {
        [$mine] = $this->twoMaps();
        $user = User::factory()->create(['is_admin' => false, 'restricted' => false]);
        $user->groups()->attach($this->restrictedGroup($mine)->id);
        $this->actingAs($user);

        $this->getJson('/api/outages')->assertForbidden();
    }

    public function test_admins_and_unrestricted_operators_have_every_feature(): void
    {
        $this->twoMaps();

        $this->actingAs(User::factory()->create(['is_admin' => false]));
        $this->getJson('/api/outages')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/outages/count')->assertOk()->assertJsonPath('data.open', 2);
        $this->getJson('/api/user')->assertOk()
            ->assertJsonPath('can_view_outages', true)
            ->assertJsonPath('permissions', ['outages']);

        $this->actingAs(User::factory()->admin()->create());
        $this->getJson('/api/outages')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_an_admin_grants_and_removes_a_permission_on_an_operator(): void
    {
        [$mine] = $this->twoMaps();
        $user = $this->restrictedOn($mine);

        $this->actingAs(User::factory()->admin()->create())
            ->putJson("/api/users/{$user->id}", ['permissions' => ['outages']])
            ->assertOk()
            ->assertJsonPath('permissions', ['outages']);
        $this->assertSame(['outages'], $user->fresh()->permissions);

        $this->actingAs($user->fresh())->getJson('/api/outages')->assertOk();

        $this->actingAs(User::factory()->admin()->create())
            ->putJson("/api/users/{$user->id}", ['permissions' => []])
            ->assertOk()
            ->assertJsonPath('permissions', []);
        $this->actingAs($user->fresh())->getJson('/api/outages')->assertForbidden();
    }

    public function test_an_admin_grants_a_permission_on_a_group(): void
    {
        [$mine] = $this->twoMaps();
        $admin = User::factory()->admin()->create();

        $id = $this->actingAs($admin)
            ->postJson('/api/user-groups', ['name' => 'Field techs', 'restricted' => true, 'map_ids' => [$mine->id], 'permissions' => ['outages']])
            ->assertCreated()
            ->assertJsonPath('permissions', ['outages'])
            ->json('id');

        $this->actingAs($admin)->putJson("/api/user-groups/{$id}", ['permissions' => []])
            ->assertOk()
            ->assertJsonPath('permissions', []);
        $this->assertSame([], UserGroup::find($id)->permissions);
    }

    public function test_a_non_admin_cannot_set_permissions(): void
    {
        [$mine] = $this->twoMaps();
        $user = $this->restrictedOn($mine);
        $group = $this->restrictedGroup($mine);
        $operator = User::factory()->create(['is_admin' => false]);

        $this->actingAs($operator)->putJson("/api/users/{$user->id}", ['permissions' => ['outages']])->assertForbidden();
        $this->actingAs($operator)->putJson("/api/users/{$operator->id}", ['permissions' => ['outages']])->assertForbidden();
        $this->actingAs($operator)->putJson("/api/user-groups/{$group->id}", ['permissions' => ['outages']])->assertForbidden();

        $this->assertSame([], $user->fresh()->permissions);
        $this->assertSame([], $group->fresh()->permissions);
        // And the roster an operator can read doesn't show them.
        $this->actingAs($operator)->getJson('/api/users')->assertOk()->assertJsonMissingPath('0.permissions');
    }

    public function test_unknown_permission_keys_are_rejected(): void
    {
        [$mine] = $this->twoMaps();
        $user = $this->restrictedOn($mine);
        $group = $this->restrictedGroup($mine);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->putJson("/api/users/{$user->id}", ['permissions' => ['outages', 'backups']])
            ->assertUnprocessable()->assertJsonValidationErrors('permissions.1');
        $this->actingAs($admin)->putJson("/api/user-groups/{$group->id}", ['permissions' => ['settings']])
            ->assertUnprocessable()->assertJsonValidationErrors('permissions.0');
        $this->actingAs($admin)->putJson("/api/users/{$user->id}", ['permissions' => 'outages'])
            ->assertUnprocessable()->assertJsonValidationErrors('permissions');

        $this->assertSame([], $user->fresh()->permissions);
    }

    public function test_making_an_operator_admin_clears_their_grants(): void
    {
        [$mine] = $this->twoMaps();
        $user = $this->restrictedOn($mine, ['outages']);

        $this->actingAs(User::factory()->admin()->create())
            ->putJson("/api/users/{$user->id}", ['is_admin' => true])
            ->assertOk()
            ->assertJsonPath('permissions', []);
    }
}
