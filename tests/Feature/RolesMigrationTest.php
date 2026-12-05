<?php

namespace Tests\Feature;

use App\Models\Map;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The #108 grants (users.permissions, user_groups.permissions) move to roles without anyone's
 * access changing, and the move rolls back (GitHub #122).
 */
class RolesMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path('migrations/2026_12_06_000021_move_restricted_permissions_into_roles.php');
    }

    private function group(string $name, bool $restricted, ?array $permissions): UserGroup
    {
        $group = new UserGroup(['name' => $name]);
        $group->restricted = $restricted;
        $group->permissions = $permissions;
        $group->save();

        return $group;
    }

    public function test_grants_become_an_outages_role_and_access_is_unchanged(): void
    {
        $map = Map::factory()->create();
        $granted = User::factory()->create(['restricted' => true, 'permissions' => ['outages']]);
        $granted->maps()->attach($map->id);
        $plain = User::factory()->create(['restricted' => true, 'permissions' => null]);
        $plain->maps()->attach($map->id);
        $admin = User::factory()->admin()->create(['permissions' => ['outages']]);
        $field = $this->group('Field', true, ['outages']);
        $noc = $this->group('NOC', false, ['outages']);
        $viaGroup = User::factory()->create();
        $viaGroup->groups()->attach($field->id);
        // Restricted on their own and in an unrestricted group with the grant: that grant never
        // counted, so it mustn't start to.
        $nocMember = User::factory()->create(['restricted' => true]);
        $nocMember->maps()->attach($map->id);
        $nocMember->groups()->attach($noc->id);

        $this->migration()->up();

        $role = Role::where('name', 'Outages')->sole();
        $this->assertFalse($role->isBuiltIn());
        $this->assertFalse($role->map_scoped);
        $this->assertSame(['outages'], $role->permissionKeys());
        $this->assertSame([$granted->id], $role->users()->pluck('users.id')->all());
        $this->assertSame([$field->id], $role->groups()->pluck('user_groups.id')->all());

        foreach ([[$granted, true], [$plain, false], [$viaGroup, true], [$nocMember, false]] as [$user, $can]) {
            $this->assertSame($can, $user->fresh()->hasPermission('outages'), "user {$user->id}");
            $this->actingAs($user->fresh())->getJson('/api/outages')->assertStatus($can ? 200 : 403);
        }
        $this->assertTrue($admin->fresh()->hasPermission('outages'));

        // Rolling back writes the assignments back (a grant made since included) and drops the role.
        $late = User::factory()->create(['restricted' => true]);
        $late->roles()->attach($role->id);
        DB::table('users')->where('id', $granted->id)->update(['permissions' => null]);

        $this->migration()->down();

        $this->assertDatabaseMissing('roles', ['id' => $role->id]);
        $this->assertSame(['outages'], $granted->fresh()->permissions);
        $this->assertSame(['outages'], $late->fresh()->permissions);
        $this->assertNull($plain->fresh()->permissions);
        $this->assertSame(['outages'], $field->fresh()->permissions);
        $this->assertSame(['outages'], $noc->fresh()->permissions); // untouched
    }

    public function test_nothing_to_carry_over_makes_no_role(): void
    {
        User::factory()->create(['restricted' => true]);
        $this->group('NOC', false, ['outages']);

        $this->migration()->up();

        $this->assertSame(0, Role::whereNull('key')->count());
    }
}
