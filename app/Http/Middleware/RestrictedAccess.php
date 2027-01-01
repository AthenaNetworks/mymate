<?php

namespace App\Http\Middleware;

use App\Support\RestrictedPermissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Confine a restricted operator (GitHub #28) to the read-only map-viewing surface. The global
 * scopes on Device/Map/Link already limit *which* rows they see and route-model binding 404s the
 * rest, but sibling endpoints (outages, alert history, discovery, agents, config backups, settings)
 * query device-referencing tables directly and would leak names. Rather than scope each one, this
 * allows a restricted user only the endpoints the map + device inspector need and refuses the rest.
 *
 * Beyond that, features in RestrictedPermissions (the Outages page so far) open up for an operator
 * granted them, directly or through a restricted group; the feature's controller still scopes the
 * rows to their devices.
 *
 * Runs after auth:sanctum. Admins and ordinary (unrestricted) operators bypass entirely.
 */
class RestrictedAccess
{
    /** Route-name prefixes a restricted operator may reach (reads; writes are still admin-only). */
    private const ALLOWED = [
        'user', 'account.password', 'map.config',
        'maps', 'links', 'interfaces', 'devices', 'probes',
        // The Geo page's feeds; GeoController scopes both to the operator's devices. The address
        // lookup for the Geo page's search returns only coordinates, nothing from the database.
        'geo.devices', 'geo.backhauls', 'geocode',
        // Smokeshow's menu and devices: read through the same scopes, and without sites.
        'smokeshow',
    ];

    /**
     * Carve-outs inside an allowed prefix that stay off-limits: config backups carry secrets, and
     * a device's neighbour data names devices, addresses and MACs beyond the granted maps.
     */
    private const DENIED = ['devices.backups', 'devices.neighbors'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! $user->isRestricted()) {
            return $next($request);
        }

        $name = (string) ($request->route()?->getName() ?? '');
        $allowed = self::matches($name, self::ALLOWED) && ! self::matches($name, self::DENIED);
        if (! $allowed) {
            foreach (RestrictedPermissions::ROUTES as $key => $prefixes) {
                if (self::matches($name, $prefixes) && $user->hasPermission($key)) {
                    $allowed = true;
                    break;
                }
            }
        }

        abort_unless($allowed, 403, 'Your account is limited to the maps you have been granted.');

        return $next($request);
    }

    /**
     * Match a route name against a set of name segments on a dot boundary: the name must equal a
     * segment or start with "<segment>.". This stops "user" from also matching "users.index" (the
     * roster) - a prefix match would leak it.
     *
     * @param  array<string>  $segments
     */
    private static function matches(string $name, array $segments): bool
    {
        foreach ($segments as $segment) {
            if ($name === $segment || str_starts_with($name, $segment.'.')) {
                return true;
            }
        }

        return false;
    }
}
