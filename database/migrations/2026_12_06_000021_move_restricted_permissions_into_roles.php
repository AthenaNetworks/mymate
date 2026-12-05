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
 * The old columns are left in place, untouched, so the code can be rolled back. down() rewrites
 * them from the role assignments (so grants made since survive a rollback and grants revoked since
 * stay revoked) and drops the migrated roles. The columns themselves go in a later release.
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
        // Every custom role that grants an old key counts, not only the ones made above, so a grant
        // made after the upgrade isn't lost by rolling back. Map-limited ones too: the limit only
        // ever applied to writes, and the old keys are all reads.
        $roles = DB::table('roles')->whereNull('key')->get(['id', 'permissions']);
        $restrictedGroups = DB::table('user_groups')->where('restricted', true)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $users = [];
        $groups = [];
        foreach ($roles as $role) {
            $keys = array_values(array_intersect(array_keys(self::ROLES), (array) json_decode((string) $role->permissions, true)));
            if ($keys === []) {
                continue;
            }
            foreach (DB::table('role_user')->where('role_id', $role->id)->pluck('user_id') as $id) {
                $users[(int) $id] = array_merge($users[(int) $id] ?? [], $keys);
            }
            foreach (DB::table('role_user_group')->where('role_id', $role->id)->pluck('user_group_id') as $id) {
                $id = (int) $id;
                if (in_array($id, $restrictedGroups, true)) {
                    $groups[$id] = array_merge($groups[$id] ?? [], $keys);

                    continue;
                }
                // The old code only read grants on restricted groups, so hand an unrestricted
                // group's grant to its members directly.
                foreach (DB::table('user_group_user')->where('user_group_id', $id)->pluck('user_id') as $uid) {
                    $users[(int) $uid] = array_merge($users[(int) $uid] ?? [], $keys);
                }
            }
        }

        // Rewrite the old columns from the roles rather than adding to them: they still hold the
        // pre-upgrade grants, and one revoked since must not come back with the old code.
        DB::table('users')->whereNotNull('permissions')->update(['permissions' => null]);
        DB::table('user_groups')->whereNotNull('permissions')->update(['permissions' => null]);
        foreach ($users as $id => $keys) {
            DB::table('users')->where('id', $id)->where('is_admin', false)->update(['permissions' => json_encode(array_values(array_unique($keys)))]);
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
