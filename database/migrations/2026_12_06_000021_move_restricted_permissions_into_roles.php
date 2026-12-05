<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Carry the #108 feature grants (users.permissions, user_groups.permissions) over to roles
 * (GitHub #122), without changing anyone's access:
 *
 *  - each granted key becomes a custom role, eg "Outages" granting `outages`, with no map limit;
 *  - every operator holding the key gets that role, and so does every *restricted* group holding
 *    it. An unrestricted group's grant never counted (its members already had every read), so it
 *    isn't carried over: as a role it would start counting for members restricted some other way.
 *
 * The old columns are left in place, untouched, so the code can be rolled back. down() writes the
 * role assignments back into them (so grants made since still survive a rollback) and drops the
 * migrated roles. The columns themselves go in a later release.
 */
return new class extends Migration
{
    /** Old key => the role it becomes. Only `outages` ever existed. */
    private const ROLES = ['outages' => 'Outages'];

    public function up(): void
    {
        foreach (self::ROLES as $key => $name) {
            $userIds = $this->holders('users', $key);
            $groupIds = $this->holders('user_groups', $key, restrictedOnly: true);
            if ($userIds === [] && $groupIds === []) {
                continue;
            }

            $now = now();
            $roleId = DB::table('roles')->insertGetId([
                'name' => $this->freeName($name),
                'description' => 'Carried over from the per-operator feature grants.',
                'permissions' => json_encode([$key]),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('role_user')->insert(array_map(fn ($id) => ['role_id' => $roleId, 'user_id' => $id], $userIds));
            DB::table('role_user_group')->insert(array_map(fn ($id) => ['role_id' => $roleId, 'user_group_id' => $id], $groupIds));
        }
    }

    public function down(): void
    {
        // Every custom role without a map limit that grants an old key counts, not only the ones
        // made above, so a grant made after the upgrade isn't lost by rolling back.
        $roles = DB::table('roles')->whereNull('key')->where('map_scoped', false)->get(['id', 'name', 'permissions']);

        $users = [];
        $groups = [];
        foreach ($roles as $role) {
            $keys = array_values(array_intersect(array_keys(self::ROLES), (array) json_decode((string) $role->permissions, true)));
            if ($keys === []) {
                continue;
            }
            foreach (DB::table('role_user')->where('role_id', $role->id)->pluck('user_id') as $id) {
                $users[$id] = array_merge($users[$id] ?? [], $keys);
            }
            foreach (DB::table('role_user_group')->where('role_id', $role->id)->pluck('user_group_id') as $id) {
                $groups[$id] = array_merge($groups[$id] ?? [], $keys);
            }
        }

        foreach ($users as $id => $keys) {
            DB::table('users')->where('id', $id)->update(['permissions' => json_encode(array_values(array_unique($keys)))]);
        }
        foreach ($groups as $id => $keys) {
            DB::table('user_groups')->where('id', $id)->update(['permissions' => json_encode(array_values(array_unique($keys)))]);
        }

        DB::table('roles')->whereNull('key')->where('description', 'Carried over from the per-operator feature grants.')->delete();
    }

    /** @return list<int> */
    private function holders(string $table, string $key, bool $restrictedOnly = false): array
    {
        $q = DB::table($table)->whereNotNull('permissions');
        if ($restrictedOnly) {
            $q->where('restricted', true);
        }
        if ($table === 'users') {
            $q->where('is_admin', false); // an admin's grants were always cleared and meant nothing
        }

        $ids = [];
        foreach ($q->get(['id', 'permissions']) as $row) {
            if (in_array($key, (array) json_decode((string) $row->permissions, true), true)) {
                $ids[] = (int) $row->id;
            }
        }

        return $ids;
    }

    /** "Outages", or "Outages (2)" if an admin somehow already has a role by that name. */
    private function freeName(string $name): string
    {
        $candidate = $name;
        for ($i = 2; DB::table('roles')->where('name', $candidate)->exists(); $i++) {
            $candidate = "{$name} ({$i})";
        }

        return $candidate;
    }
};
