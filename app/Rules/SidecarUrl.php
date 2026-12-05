<?php

namespace App\Rules;

use App\Support\OutboundHostGuard;
use App\Support\OutboundTarget;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use RuntimeException;

/**
 * The base URL of a sidecar My Mate calls with a bearer token: the Rusted backup engine and
 * the CMR controller. It has to be an address and nothing else - `scheme://host[:port][/base-path]`.
 *
 * The sidecar's own paths are appended to it, so anything after the base path swallows them:
 * with a trailing "?" the appended "/api/devices/x/config" becomes a query string, the request
 * goes to whatever path was typed, and the answer comes back to the browser as the "config".
 * A fragment does the same, and credentials in the URL would end up in logs.
 *
 * Loopback and private addresses are where these daemons live, so - unlike an alert webhook -
 * the URL is not run through {@see OutboundHostGuard::isSafeUrl()}. Link-local addresses and
 * the cloud metadata services are never a sidecar, and those are refused.
 *
 * Used on save ({@see problem()}) and again where each client is built ({@see pinned()}),
 * because the value can also come from the environment or from a row stored before this check
 * existed.
 */
class SidecarUrl implements ValidationRule
{
    /** scheme://host[:port][/base-path]: no user name, no "?", no "#", no spaces or backslashes. */
    private const SHAPE = '~\A(?<scheme>https?)://(?<host>\[[0-9a-f:.]+\]|[a-z0-9._\-]+)(?::(?<port>[0-9]{1,5}))?(?<path>/(?:[a-z0-9._\~\-/]|%[0-9a-f]{2})*)?\z~i';

    private const NOT_AN_ADDRESS = 'must be an address and nothing else, like http://127.0.0.1:8410 - a host, an optional port and base path, with no query string, fragment or credentials';

    private const LINK_LOCAL = 'must not point at a link-local or cloud metadata address';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return; // let the required rule handle emptiness
        }

        if (($problem = self::problem($value)) !== null) {
            $fail("The :attribute {$problem}.");
        }
    }

    /**
     * What is wrong with the URL, worded to follow "The ... URL " ("must ..."), or null when it
     * can be saved. Never repeats the URL itself: a refused one may hold credentials. A host
     * name that doesn't resolve is fine here - the sidecar may not be up yet.
     */
    public static function problem(string $url): ?string
    {
        if (! self::isPlainAddress($url)) {
            return self::NOT_AN_ADDRESS;
        }

        return OutboundHostGuard::inspectSidecarUrl($url)->isBlocked() ? self::LINK_LOCAL : null;
    }

    /**
     * For the clients: the URL checked once more, and the HTTP client options that send the
     * request to the addresses this check saw rather than to whatever a second lookup of the
     * name returns ({@see OutboundTarget::pinned()}). Throws - with the reason, never the URL -
     * when the sidecar can't be called, which here includes a name that doesn't resolve: the
     * request could only fail, or go to an address nobody checked.
     *
     * @param  string  $sidecar  what to call it in the message, e.g. "CMR controller"
     * @return array<string, mixed>
     */
    public static function pinned(string $url, string $sidecar): array
    {
        if (! self::isPlainAddress($url)) {
            throw new RuntimeException("The {$sidecar} URL can't be used: it ".self::NOT_AN_ADDRESS.'.');
        }

        $target = OutboundHostGuard::inspectSidecarUrl($url);
        if ($target->isBlocked()) {
            throw new RuntimeException("The {$sidecar} URL can't be used: it ".self::LINK_LOCAL.'.');
        }
        if ($target->isUnresolved()) {
            throw new RuntimeException("The {$sidecar} host name could not be resolved.");
        }

        return $target->pinned();
    }

    private static function isPlainAddress(string $url): bool
    {
        return preg_match(self::SHAPE, $url, $m) === 1
            && (($m['port'] ?? '') === '' || ((int) $m['port'] >= 1 && (int) $m['port'] <= 65535));
    }
}
