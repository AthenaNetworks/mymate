<?php

namespace App\Support;

/**
 * Extra features a restricted operator (GitHub #28) can be let into, one key at a time. By default
 * RestrictedAccess keeps them to the map-viewing surface; an admin grants a key to the operator
 * (users.permissions) or to a restricted group they're in (user_groups.permissions), and the
 * routes under that key open up for them. Rows stay scoped by the usual device/map visibility, so
 * a grant decides whether they can open the feature, never which devices it shows.
 *
 * Admins and unrestricted operators have every feature already; grants don't apply to them.
 *
 * Adding a feature: add its key and route-name prefixes here, then make sure its controller scopes
 * what it reads to the operator's devices before granting it to anyone.
 */
final class RestrictedPermissions
{
    /** feature key => route-name prefixes it opens (matched on a dot boundary, see RestrictedAccess). */
    public const ROUTES = [
        // OutageController scopes the rows to the operator's devices.
        'outages' => ['outages'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ROUTES);
    }

    /**
     * Keep only known keys, once each, in the order of ROUTES (stored lists stay tidy, and a key
     * dropped from the code stops counting without a migration).
     *
     * @param  mixed  $keys
     * @return list<string>
     */
    public static function normalise($keys): array
    {
        $given = is_array($keys) ? array_map('strval', $keys) : [];

        return array_values(array_intersect(self::keys(), $given));
    }
}
