<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\StoreUserRequest;
use App\Http\Requests\User\UpdateUserRequest;
use App\Models\User;
use App\Support\EngineLog;
use App\Support\PasskeyRecovery;
use App\Support\RestrictedAudience;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Operator account management. Reads are open to any authenticated operator
 * but the payload is *shaped by tier* - a non-admin sees only the roster (name + admin
 * badge, no email/timestamps), an admin sees the full record. Writes (store/update/
 * destroy) are gated by the `admin` route middleware, so this controller assumes the
 * caller is an admin on those actions and only enforces the lockout guards.
 */
class UserController extends Controller
{
    /** Roster - full detail for admins, name + role only for view-only operators. */
    public function index(Request $request): JsonResponse
    {
        $isAdmin = $request->user()->isAdmin();

        $users = User::query()
            ->orderByDesc('is_admin')
            ->orderBy('name')
            ->get()
            ->map(fn (User $u) => $this->shape($u, $isAdmin));

        return response()->json($users);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = new User;
        $user->name = $request->validated('name');
        $user->email = $request->validated('email');
        $ssoOnly = $request->boolean('sso_only');
        // SSO-only: no password at all (null, never a hash of ''), so password sign-in is refused.
        // Admin comes from their identity-provider role at the first sign-in, so it isn't set here.
        $user->password = $ssoOnly ? null : $request->validated('password'); // 'hashed' cast
        $user->is_admin = ! $ssoOnly && $request->boolean('is_admin'); // explicit - never mass-assigned
        $this->applyAccess($user, $request);
        $user->save();
        $this->syncMaps($user, $request);
        $this->syncGroups($user, $request);
        $this->syncRoles($user, $request);

        EngineLog::warning('auth: operator created', [
            'actor_id' => $request->user()->id,
            'user_id' => $user->id,
            'is_admin' => $user->is_admin,
            'sso_only' => $ssoOnly,
            'ip' => $request->ip(),
        ]);

        RestrictedAudience::forget(); // access changed - refresh who gets which live devices

        return response()->json($this->shape($user, true), 201);
    }

    public function update(UpdateUserRequest $request, User $user): JsonResponse
    {
        // Lockout guard: never demote the system's last admin (would leave nobody able to
        // manage operators - a one-way trap).
        if ($request->has('is_admin') && $user->is_admin && ! $request->boolean('is_admin') && $user->disabled_at === null && $this->adminCount() <= 1) {
            throw ValidationException::withMessages([
                'is_admin' => 'This is the only administrator - promote another operator before removing admin here.',
            ]);
        }
        // Disabling: never yourself, and never the last working administrator (same trap).
        if ($request->boolean('disabled') && $user->disabled_at === null) {
            if ($user->id === $request->user()->id) {
                throw ValidationException::withMessages(['disabled' => 'You cannot disable your own account.']);
            }
            if ($user->is_admin && $this->adminCount() <= 1) {
                throw ValidationException::withMessages(['disabled' => 'This is the only administrator - promote another operator before disabling this one.']);
            }
        }

        if ($request->has('name')) {
            $user->name = $request->validated('name');
        }
        if ($request->has('email')) {
            $user->email = $request->validated('email');
        }
        // Blank/absent password = keep the current one.
        if ($request->filled('password')) {
            $user->password = $request->validated('password'); // 'hashed' cast
        }
        if ($request->has('is_admin')) {
            $user->is_admin = $request->boolean('is_admin'); // explicit - never mass-assigned
        }
        $this->applyAccess($user, $request);
        if ($request->has('disabled')) {
            $off = $request->boolean('disabled');
            if ($off && $user->disabled_at === null) {
                $user->disabled_at = now();
                $user->disabled_reason = 'admin';
            } elseif (! $off) {
                $user->disabled_at = null; // lifts an SSO disable too - though the next SSO sign-in
                $user->disabled_reason = null; // without a role will switch it off again
            }
        }
        $user->save();
        $this->syncMaps($user, $request);
        $this->syncGroups($user, $request);
        $this->syncRoles($user, $request);

        EngineLog::warning('auth: operator updated', [
            'actor_id' => $request->user()->id,
            'user_id' => $user->id,
            'is_admin' => $user->is_admin,
            'disabled' => $user->disabled_at !== null,
            'role_ids' => $user->roles()->pluck('roles.id')->all(),
            'ip' => $request->ip(),
        ]);

        RestrictedAudience::forget(); // access changed - refresh who gets which live devices

        return response()->json($this->shape($user, true));
    }

    /**
     * Remove every passkey (and recovery code) an operator has, when they've lost them: their next
     * password login sets up a new passkey, or goes straight in if passkeys aren't required.
     */
    public function resetPasskeys(Request $request, User $user, PasskeyRecovery $recovery): JsonResponse
    {
        $removed = $recovery->reset($user);

        EngineLog::warning('auth: operator passkeys reset', [
            'actor_id' => $request->user()->id,
            'user_id' => $user->id,
            'removed' => $removed,
            'ip' => $request->ip(),
        ]);

        return response()->json(['removed' => $removed]);
    }

    public function destroy(Request $request, User $user): Response
    {
        if ($user->id === $request->user()->id) {
            throw ValidationException::withMessages(['user' => 'You cannot delete your own account.']);
        }

        if ($user->is_admin && $this->adminCount() <= 1) {
            throw ValidationException::withMessages(['user' => 'You cannot delete the only administrator.']);
        }

        $user->delete();

        EngineLog::warning('auth: operator deleted', [
            'actor_id' => $request->user()->id,
            'user_id' => $user->id,
            'ip' => $request->ip(),
        ]);

        RestrictedAudience::forget(); // access changed - refresh who gets which live devices

        return response()->noContent();
    }

    /** Administrators who can actually sign in - a disabled admin can't manage anything. */
    private function adminCount(): int
    {
        return User::query()->where('is_admin', true)->whereNull('disabled_at')->count();
    }

    /**
     * Apply the restricted-access privilege (GitHub #28). Explicit, never mass-assigned. Restricted
     * and admin are mutually exclusive - an admin sees everything, so restriction is meaningless
     * there and we clear it to avoid a confusing half-state.
     */
    private function applyAccess(User $user, Request $request): void
    {
        if ($request->has('restricted')) {
            $user->restricted = $request->boolean('restricted') && ! $user->is_admin;
        }
        if ($user->is_admin) {
            $user->restricted = false;
        }
        // Exclude this operator from a mandatory-passkey rule (wallboard/kiosk). Explicit privilege.
        if ($request->has('passkey_exempt')) {
            $user->passkey_exempt = $request->boolean('passkey_exempt');
        }
    }

    /** Sync the operator's granted maps when the payload carries them (admins have no grants). */
    private function syncMaps(User $user, Request $request): void
    {
        if (! $request->has('map_ids')) {
            return;
        }
        $ids = $user->restricted ? array_map('intval', (array) $request->input('map_ids', [])) : [];
        $user->maps()->sync($ids);
    }

    /**
     * Sync the operator's groups (GitHub #28) when the payload carries them. Admins see everything,
     * so they're never left in a group - becoming admin drops any memberships, same as it clears
     * the restricted flag.
     */
    private function syncGroups(User $user, Request $request): void
    {
        if ($user->is_admin) {
            $user->groups()->detach();

            return;
        }
        if ($request->has('group_ids')) {
            $user->groups()->sync(array_map('intval', (array) $request->input('group_ids', [])));
        }
    }

    /**
     * Sync the operator's custom roles (GitHub #122) when the payload carries them. An admin already
     * has every permission, so becoming admin drops their roles, same as their groups.
     */
    private function syncRoles(User $user, Request $request): void
    {
        if ($user->is_admin) {
            $user->roles()->detach();

            return;
        }
        if ($request->has('role_ids')) {
            $user->roles()->sync(array_map('intval', (array) $request->input('role_ids', [])));
        }
    }

    /**
     * Tier-shaped payload. Passwords are never present (model `$hidden`); a non-admin also
     * never sees email or timestamps - "can view the roster, not sensitive data".
     *
     * @return array<string, mixed>
     */
    private function shape(User $user, bool $forAdmin): array
    {
        $base = [
            'id' => $user->id,
            'name' => $user->name,
            'is_admin' => (bool) $user->is_admin,
        ];

        if (! $forAdmin) {
            return $base;
        }

        return [
            ...$base,
            'restricted' => (bool) $user->restricted,
            'map_ids' => $user->restricted ? $user->maps()->withoutGlobalScopes()->pluck('maps.id')->all() : [],
            // Built-in role (the access level) and custom roles held directly (GitHub #122).
            'level' => $user->level(),
            'role_ids' => $user->roles()->pluck('roles.id')->map(fn ($id) => (int) $id)->all(),
            'group_ids' => $user->groups()->pluck('user_groups.id')->map(fn ($id) => (int) $id)->all(),
            'passkey_exempt' => (bool) $user->passkey_exempt,
            'email' => $user->email,
            'created_at' => $user->created_at?->toIso8601String(),
            // Single sign-on: linked to a provider identity; SSO-created accounts have no password.
            'sso' => $user->usesSso(),
            'has_password' => $user->hasPassword(),
            'sso_last_login_at' => $user->sso_last_login_at?->toIso8601String(),
            'disabled' => $user->disabled_at !== null,
            'disabled_reason' => $user->disabled_reason, // 'admin' | 'sso' | null
        ];
    }
}
