<?php

namespace App\Support;

/**
 * Everything a role can grant (GitHub #122). Two kinds:
 *
 *  - `read`: a feature a restricted operator (GitHub #28) is kept out of until a role gives it to
 *    them. Opening it never widens what they see: its controller scopes the rows to their devices.
 *    Admins and unrestricted operators have every read already (the built-in Operator role).
 *  - `write`: one narrow change a non-admin may make, through its own endpoint. Only admins have
 *    these by default. A role scoped to maps grants it only for devices placed on those maps (or
 *    their sub-maps); every change made with one is written to the audit log.
 *
 * Default deny: a custom role grants exactly the keys it lists. Settings, credentials, agents and
 * operator management stay admin-only - there's deliberately no key for them.
 *
 * Adding one: add its key here with the route names it opens, then make sure its controller scopes
 * a read to the operator's devices, or checks hasPermissionOnDevice() and records a write.
 */
final class Permissions
{
    public const READ = 'read';

    public const WRITE = 'write';

    /**
     * key => kind, label, and the route names it opens. A read's routes are prefixes matched on a
     * dot boundary (see RestrictedAccess); a write's are exact route names.
     */
    public const ALL = [
        // OutageController scopes the rows to the operator's devices. Carried over from #108.
        'outages' => ['kind' => self::READ, 'label' => 'View outages', 'routes' => ['outages']],
        // Drag a device's pin on the geo map (sets its own latitude/longitude).
        'devices.location' => ['kind' => self::WRITE, 'label' => 'Move devices on the geo map', 'routes' => ['devices.location.update']],
        'devices.note' => ['kind' => self::WRITE, 'label' => 'Edit device notes', 'routes' => ['devices.note.update']],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    /** @return list<string> */
    public static function readKeys(): array
    {
        return self::ofKind(self::READ);
    }

    /** @return list<string> */
    public static function writeKeys(): array
    {
        return self::ofKind(self::WRITE);
    }

    public static function isWrite(string $key): bool
    {
        return (self::ALL[$key]['kind'] ?? null) === self::WRITE;
    }

    /** @return list<string> */
    public static function routes(string $key): array
    {
        return self::ALL[$key]['routes'] ?? [];
    }

    /** The write permission a route needs, or null when the route isn't a role-gated write. */
    public static function writeForRoute(string $routeName): ?string
    {
        foreach (self::writeKeys() as $key) {
            if (in_array($routeName, self::ALL[$key]['routes'], true)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Keep only known keys, once each, in the order of ALL (stored lists stay tidy, and a key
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

    /** @return list<array{key: string, kind: string, label: string}> */
    public static function catalogue(): array
    {
        $out = [];
        foreach (self::ALL as $key => $p) {
            $out[] = ['key' => $key, 'kind' => $p['kind'], 'label' => $p['label']];
        }

        return $out;
    }

    /** @return list<string> */
    private static function ofKind(string $kind): array
    {
        return array_keys(array_filter(self::ALL, fn (array $p) => $p['kind'] === $kind));
    }
}
