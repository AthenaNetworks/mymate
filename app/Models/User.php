<?php

namespace App\Models;

use App\Support\Permissions;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\PasskeyAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * An operator account. Auth is Sanctum SPA (stateful cookie session);
 * `HasApiTokens` is kept for optional personal access tokens.  adds a single
 * `is_admin` tier: admins manage operator accounts, normal operators are view-only.
 * Passkeys (WebAuthn) are supported via PasskeyAuthenticatable - an operator can add one
 * as a second factor, and an admin can require them fleet-wide (see auth settings).
 */
class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable;

    // NOTE: `is_admin` is deliberately NOT fillable - the admin tier is a privilege, so
    // it's set explicitly in the controller *after* the admin gate, never from a mass-
    // assigned payload. An operator cannot self-escalate by smuggling it into a request.
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
        'passkey_recovery_codes', // hashes, but still never in JSON
        'sso_issuer',
        'sso_subject',
    ];

    protected $casts = [
        'email_verified_at' => 'datetime',
        'password' => 'hashed', // auto-hash on set
        'is_admin' => 'boolean',
        // Like is_admin, `restricted` is a privilege set explicitly after the admin gate.
        'restricted' => 'boolean',
        // Excludes this operator from a mandatory-passkey requirement (eg a wallboard/kiosk
        // account on a TV). Also a privilege - set explicitly after the admin gate, never fillable.
        'passkey_exempt' => 'boolean',
        // The #108 feature grants, replaced by roles (GitHub #122). No longer read or written; kept
        // until a later release so the upgrade can be rolled back.
        'permissions' => 'array',
        'passkey_recovery_codes' => 'array', // hashes only (App\Support\PasskeyRecovery)
        // Single sign-on: linked to an identity at the provider (issuer + subject). Set by
        // ResolveSsoUser only, never fillable. Such an account may have no password at all.
        'sso_last_login_at' => 'datetime',
        // Switched off by an admin or by SSO (`disabled_reason`): no sessions, no API keys.
        'disabled_at' => 'datetime',
    ];

    /** @var array<int>|null memoised per-request visibility sets */
    private ?array $memoMapIds = null;

    private ?array $memoDeviceIds = null;

    private ?bool $memoGroupRestricted = null;

    /** @var list<string>|null */
    private ?array $memoPermissions = null;

    /** @var Collection<int, Role>|null */
    private ?Collection $memoRoles = null;

    /** Linked to a single sign-on identity. */
    public function usesSso(): bool
    {
        return $this->sso_subject !== null;
    }

    /** Has a password, so may use the password login (SSO-created accounts don't). */
    public function hasPassword(): bool
    {
        return is_string($this->password) && $this->password !== '';
    }

    /** Admins can manage operator accounts; normal operators are view-only. */
    public function isAdmin(): bool
    {
        return (bool) $this->is_admin;
    }

    /**
     * A restricted operator only sees the maps they've been granted (GitHub #28). Precedence:
     *
     *  1. Their own `restricted` flag, exactly as before groups existed.
     *  2. Admins are never restricted by a group - admin sees everything.
     *  3. Otherwise they're restricted if ANY of their groups is. The most restrictive group wins,
     *     so dropping someone into "Field techs" can't be undone by also being in a read-only-
     *     everything group. Fails closed.
     *
     * Everything that scopes reads (Visibility, the global scopes, RestrictedAccess, /api/user)
     * goes through here, so group restriction is enforced wherever the per-user one is.
     */
    public function isRestricted(): bool
    {
        if ($this->restricted) {
            return true;
        }
        if ($this->is_admin) {
            return false;
        }

        return $this->memoGroupRestricted ??= $this->groups()->where('user_groups.restricted', true)->exists();
    }

    /**
     * The built-in role this account holds (GitHub #122): its access level, read from is_admin and
     * isRestricted() exactly as before roles existed.
     */
    public function level(): string
    {
        if ($this->isAdmin()) {
            return Role::ADMIN;
        }

        return $this->isRestricted() ? Role::RESTRICTED : Role::OPERATOR;
    }

    /** Custom roles assigned to this operator directly. */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'role_user');
    }

    /**
     * Custom roles this operator holds, directly or through any of their groups, with their maps.
     * An admin holds none that matter (they have everything). Memoised for the request.
     *
     * @return Collection<int, Role>
     */
    public function customRoles(): Collection
    {
        if ($this->memoRoles !== null) {
            return $this->memoRoles;
        }
        if ($this->isAdmin()) {
            return $this->memoRoles = new Collection;
        }

        $groupIds = $this->groups()->pluck('user_groups.id')->all();

        return $this->memoRoles = Role::query()
            ->whereNull('key')
            ->where(function ($q) use ($groupIds): void {
                $q->whereIn('id', fn ($s) => $s->select('role_id')->from('role_user')->where('user_id', $this->id));
                if ($groupIds !== []) {
                    $q->orWhereIn('id', fn ($s) => $s->select('role_id')->from('role_user_group')->whereIn('user_group_id', $groupIds));
                }
            })
            ->with(['maps' => fn ($m) => $m->withoutGlobalScopes()->select('maps.id')])
            ->orderBy('id')
            ->get();
    }

    /**
     * Permissions this operator holds (App\Support\Permissions keys): their level's, plus those of
     * every custom role they hold. An admin has all of them, an operator every read, a restricted
     * operator none until a role gives one. A role only ever adds. Memoised for the request.
     *
     * @return list<string>
     */
    public function permissionKeys(): array
    {
        if ($this->memoPermissions !== null) {
            return $this->memoPermissions;
        }

        $keys = $this->levelPermissionKeys();
        foreach ($this->customRoles() as $role) {
            $keys = array_merge($keys, $role->permissionKeys());
        }

        return $this->memoPermissions = Permissions::normalise($keys);
    }

    public function hasPermission(string $key): bool
    {
        return in_array($key, $this->permissionKeys(), true);
    }

    /**
     * Where a permission applies: null for anywhere this operator can see, else the map ids (sub-maps
     * included) of the map-limited roles granting it. Empty when they don't hold it at all. Reads
     * are never map-limited: what they show is bounded by the operator's own visibility.
     *
     * @return list<int>|null
     */
    public function permissionMapIds(string $key): ?array
    {
        if (! $this->hasPermission($key)) {
            return [];
        }
        if (in_array($key, $this->levelPermissionKeys(), true) || ! Permissions::isWrite($key)) {
            return null;
        }

        $maps = [];
        foreach ($this->rolesGranting($key) as $role) {
            if (! $role->map_scoped) {
                return null;
            }
            $maps = array_merge($maps, $role->maps->pluck('id')->all());
        }

        $maps = Map::withDescendants($maps);

        // A role may name maps this operator can't see. Those grant nothing (the device scope hides
        // their devices) and their ids aren't theirs to learn, so leave them out.
        return $this->isRestricted() ? array_values(array_intersect($maps, $this->visibleMapIds())) : $maps;
    }

    /**
     * May this operator use the permission on this device? Visibility is already enforced by the
     * device's global scope (a restricted operator's route binding 404s the rest), so this only adds
     * the map limit of the roles granting it.
     */
    public function hasPermissionOnDevice(string $key, Device $device): bool
    {
        $maps = $this->permissionMapIds($key);
        if ($maps === null) {
            return $this->hasPermission($key);
        }

        return $maps !== [] && DeviceMapPosition::where('device_id', $device->id)->whereIn('map_id', $maps)->exists();
    }

    /**
     * The custom roles granting a permission (for the audit log).
     *
     * @return Collection<int, Role>
     */
    public function rolesGranting(string $key): Collection
    {
        return $this->customRoles()->filter(fn (Role $r) => in_array($key, $r->permissionKeys(), true))->values();
    }

    /**
     * The custom roles granting a permission on this device: the unscoped ones, and the map-limited
     * ones with the device on one of their maps or sub-maps. The audit log credits only these.
     *
     * @return Collection<int, Role>
     */
    public function rolesGrantingOnDevice(string $key, Device $device): Collection
    {
        $deviceMaps = DeviceMapPosition::where('device_id', $device->id)->pluck('map_id')->map(fn ($id) => (int) $id)->all();

        return $this->rolesGranting($key)
            ->filter(fn (Role $r) => ! $r->map_scoped
                || array_intersect($deviceMaps, Map::withDescendants($r->maps->pluck('id')->all())) !== [])
            ->values();
    }

    /** @return list<string> */
    private function levelPermissionKeys(): array
    {
        return Role::builtInPermissionKeys($this->level());
    }

    /** Maps explicitly granted to this operator. */
    public function maps(): BelongsToMany
    {
        return $this->belongsToMany(Map::class, 'map_user');
    }

    /** Named groups this operator belongs to (GitHub #28). */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, 'user_group_user');
    }

    /**
     * Map ids this operator may see: the granted maps plus all their sub-maps (grant a region,
     * see its towns). Computed without the visibility scope to avoid recursing through it, and
     * memoised for the request.
     *
     * The granted set is the union of their own grants (only when they're individually restricted,
     * same as before groups) and the maps of every restricted group they're in. A read-only-
     * everything group adds nothing here, it just doesn't restrict.
     *
     * @return array<int>
     */
    public function visibleMapIds(): array
    {
        if ($this->memoMapIds !== null) {
            return $this->memoMapIds;
        }

        // withoutGlobalScopes so resolving the grant doesn't recurse through the visibility scope.
        $granted = $this->restricted ? $this->maps()->withoutGlobalScopes()->pluck('maps.id')->all() : [];

        $groupIds = $this->is_admin ? [] : $this->groups()->where('user_groups.restricted', true)->pluck('user_groups.id')->all();
        if ($groupIds !== []) {
            $granted = array_merge($granted, DB::table('map_user_group')
                ->whereIn('user_group_id', $groupIds)->pluck('map_id')->all());
        }

        return $this->memoMapIds = Map::withDescendants($granted);
    }

    /**
     * Device ids this operator may see: every device placed on a visible map.
     *
     * @return array<int>
     */
    public function visibleDeviceIds(): array
    {
        if ($this->memoDeviceIds !== null) {
            return $this->memoDeviceIds;
        }

        return $this->memoDeviceIds = DeviceMapPosition::whereIn('map_id', $this->visibleMapIds())
            ->pluck('device_id')->unique()->map(fn ($id) => (int) $id)->all();
    }
}
