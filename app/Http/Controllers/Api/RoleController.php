<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Role\SaveRoleRequest;
use App\Models\Role;
use App\Models\User;
use App\Support\EngineLog;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Roles (GitHub #122): the built-in ones (today's access levels, read-only here) and custom ones an
 * admin defines and assigns to operators and groups. Every route is admin-only - a role decides
 * what someone can change, so it's as much a privilege as is_admin.
 */
class RoleController extends Controller
{
    public function index(): JsonResponse
    {
        $levels = $this->levelCounts();
        $roles = Role::query()
            ->with([
                'maps' => fn ($q) => $q->withoutGlobalScopes()->select('maps.id'),
                'users' => fn ($q) => $q->select('users.id'),
                'groups' => fn ($q) => $q->select('user_groups.id'),
            ])
            ->orderByRaw('key IS NULL')->orderBy('id')
            ->get()
            ->map(fn (Role $r) => $this->shape($r, $levels));

        return response()->json(['data' => $roles, 'meta' => ['permissions' => Permissions::catalogue()]]);
    }

    public function store(SaveRoleRequest $request): JsonResponse
    {
        $role = new Role;
        $role->fill($request->safe()->only(['name', 'description']));
        $role->permissions = Permissions::normalise($request->validated('permissions', []));
        $role->map_scoped = $request->boolean('map_scoped');
        $role->save();
        $this->syncRelations($role, $request);

        $this->log('created', $role, $request);

        return response()->json(['data' => $this->shape($this->loaded($role), $this->levelCounts())], 201);
    }

    public function update(SaveRoleRequest $request, Role $role): JsonResponse
    {
        $this->refuseBuiltIn($role);

        $role->fill($request->safe()->only(['name', 'description']));
        if ($request->has('permissions')) {
            $role->permissions = Permissions::normalise($request->validated('permissions'));
        }
        if ($request->has('map_scoped')) {
            $role->map_scoped = $request->boolean('map_scoped');
        }
        $role->save();
        $this->syncRelations($role, $request);

        $this->log('updated', $role, $request);

        return response()->json(['data' => $this->shape($this->loaded($role), $this->levelCounts())]);
    }

    /**
     * Deleting a role only ever takes access away from its holders, so unlike a group it may go while
     * still assigned.
     */
    public function destroy(Request $request, Role $role): Response
    {
        $this->refuseBuiltIn($role);

        $role->delete();
        $this->log('deleted', $role, $request);

        return response()->noContent();
    }

    private function loaded(Role $role): Role
    {
        $role->unsetRelations()->load([
            'maps' => fn ($q) => $q->withoutGlobalScopes()->select('maps.id'),
            'users' => fn ($q) => $q->select('users.id'),
            'groups' => fn ($q) => $q->select('user_groups.id'),
        ]);

        return $role;
    }

    private function refuseBuiltIn(Role $role): void
    {
        if ($role->isBuiltIn()) {
            throw ValidationException::withMessages([
                'role' => 'Built-in roles are the access levels and can\'t be changed. Set an operator\'s level on the operator instead.',
            ]);
        }
    }

    private function syncRelations(Role $role, Request $request): void
    {
        if ($request->has('map_ids')) {
            $role->maps()->sync(array_map('intval', (array) $request->input('map_ids', [])));
        }
        if ($request->has('user_ids')) {
            $role->users()->sync(array_map('intval', (array) $request->input('user_ids', [])));
        }
        if ($request->has('group_ids')) {
            $role->groups()->sync(array_map('intval', (array) $request->input('group_ids', [])));
        }
    }

    private function log(string $what, Role $role, Request $request): void
    {
        EngineLog::warning("auth: role {$what}", [
            'actor_id' => $request->user()->id,
            'role_id' => $role->id,
            'permissions' => $role->permissionKeys(),
            'map_scoped' => (bool) $role->map_scoped,
            'ip' => $request->ip(),
        ]);
    }

    /**
     * How many accounts hold each built-in role, read from the level columns as everywhere else.
     *
     * @return array<string, int>
     */
    private function levelCounts(): array
    {
        $total = User::query()->count();
        $admins = User::query()->where('is_admin', true)->count();
        // Same rule as User::isRestricted(): their own flag, or any restricted group they're in.
        $restricted = User::query()->where('is_admin', false)->where(fn ($q) => $q
            ->where('restricted', true)
            ->orWhereHas('groups', fn ($g) => $g->where('user_groups.restricted', true)))
            ->count();

        return [Role::ADMIN => $admins, Role::OPERATOR => $total - $admins - $restricted, Role::RESTRICTED => $restricted];
    }

    /**
     * @param  array<string, int>  $levels
     * @return array<string, mixed>
     */
    private function shape(Role $role, array $levels): array
    {
        $builtIn = $role->isBuiltIn();

        return [
            'id' => $role->id,
            'key' => $role->key,
            'name' => $role->name,
            'description' => $role->description,
            'built_in' => $builtIn,
            'permissions' => $role->permissionKeys(),
            'map_scoped' => ! $builtIn && (bool) $role->map_scoped,
            'map_ids' => $builtIn ? [] : $role->maps->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'user_ids' => $builtIn ? [] : $role->users->pluck('id')->map(fn ($id) => (int) $id)->all(),
            'group_ids' => $builtIn ? [] : $role->groups->pluck('id')->map(fn ($id) => (int) $id)->all(),
            // Built-in: accounts at that level. Custom: operators assigned directly (groups aside).
            'user_count' => $builtIn ? ($levels[$role->key] ?? 0) : $role->users->count(),
        ];
    }
}
