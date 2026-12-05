<?php

namespace App\Models;

use App\Support\Permissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A named set of permissions (GitHub #122), assigned to operators and groups.
 *
 * Built-in roles (`key` set) are today's access levels and can't be edited, deleted or assigned
 * here: an account holds exactly one of them, read from users.is_admin / users.restricted (and its
 * groups), which SSO, the lockout guards and every admin check already use.
 *
 *  - admin: everything.
 *  - operator: reads everything (every read permission), changes nothing.
 *  - restricted: reads only their granted maps and the map-viewing surface.
 *
 * Custom roles add permissions on top of that level, and only add: a custom role never takes
 * anything away. A `map_scoped` role grants its write permissions only for devices on its maps (or
 * their sub-maps); otherwise for every device the operator can see.
 *
 * `permissions` and `map_scoped` are privileges like users.is_admin, so they aren't fillable.
 */
class Role extends Model
{
    public const ADMIN = 'admin';

    public const OPERATOR = 'operator';

    public const RESTRICTED = 'restricted';

    protected $fillable = ['name', 'description'];

    protected $casts = [
        'permissions' => 'array',
        // Writes only apply on this role's maps. Explicit rather than "has maps", so a role whose
        // last map is deleted grants nowhere rather than everywhere.
        'map_scoped' => 'boolean',
    ];

    public function isBuiltIn(): bool
    {
        return $this->key !== null;
    }

    /**
     * What this role grants. A built-in role's set comes from the code, so it can't drift from what
     * the level actually does.
     *
     * @return list<string>
     */
    public function permissionKeys(): array
    {
        return $this->isBuiltIn() ? self::builtInPermissionKeys($this->key) : Permissions::normalise($this->permissions);
    }

    /** @return list<string> */
    public static function builtInPermissionKeys(string $key): array
    {
        return match ($key) {
            self::ADMIN => Permissions::keys(),
            self::OPERATOR => Permissions::readKeys(),
            default => [],
        };
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'role_user');
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, 'role_user_group');
    }

    /** Maps this role's writes are limited to (plus their sub-maps). None = no map limit. */
    public function maps(): BelongsToMany
    {
        return $this->belongsToMany(Map::class, 'map_role');
    }
}
