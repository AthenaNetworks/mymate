<?php

namespace App\Models;

use App\Support\RestrictedPermissions;
use Database\Factories\UserFactory;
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
        // Features a restricted operator is let into on top of the maps (RestrictedPermissions
        // keys). A privilege like `restricted` - set explicitly after the admin gate, never fillable.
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
     * Features this operator may use beyond the map-viewing surface (RestrictedPermissions keys).
     * Admins and unrestricted operators have all of them. A restricted operator has the ones
     * granted to them directly plus those of every restricted group they're in - a grant only ever
     * adds a feature; what its rows show stays scoped to their maps. Memoised for the request.
     *
     * @return list<string>
     */
    public function permissionKeys(): array
    {
        if (! $this->isRestricted()) {
            return RestrictedPermissions::keys();
        }
        if ($this->memoPermissions !== null) {
            return $this->memoPermissions;
        }

        $granted = (array) ($this->permissions ?? []);
        $groupGrants = $this->groups()->where('user_groups.restricted', true)->pluck('user_groups.permissions');
        foreach ($groupGrants as $list) {
            $list = is_string($list) ? json_decode($list, true) : $list;
            $granted = array_merge($granted, (array) ($list ?? []));
        }

        return $this->memoPermissions = RestrictedPermissions::normalise($granted);
    }

    public function hasPermission(string $key): bool
    {
        return in_array($key, $this->permissionKeys(), true);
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

        // Walk the full map tree (unscoped) to add descendants of each granted map.
        $childrenOf = [];
        foreach (Map::withoutGlobalScopes()->get(['id', 'parent_map_id']) as $m) {
            $childrenOf[$m->parent_map_id][] = $m->id;
        }

        $out = [];
        $seen = [];
        $stack = $granted;
        while ($stack !== []) {
            $id = (int) array_pop($stack);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = $id;
            foreach ($childrenOf[$id] ?? [] as $child) {
                $stack[] = $child;
            }
        }

        return $this->memoMapIds = $out;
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
