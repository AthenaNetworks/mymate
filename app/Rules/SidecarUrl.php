<?php

namespace App\Rules;

use App\Support\OutboundHostGuard;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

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
 * Used on save and again where each client is built ({@see problem()}), because the value can
 * also come from the environment or from a row stored before this check existed.
 */
class SidecarUrl implements ValidationRule
{
    /** scheme://host[:port][/base-path]: no user name, no "?", no "#", no spaces or backslashes. */
    private const SHAPE = '~\A(?<scheme>https?)://(?<host>\[[0-9a-f:.]+\]|[a-z0-9._\-]+)(?::(?<port>[0-9]{1,5}))?(?<path>/(?:[a-z0-9._\~\-/]|%[0-9a-f]{2})*)?\z~i';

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
     * can be used. Never repeats the URL itself: a refused one may hold credentials.
     */
    public static function problem(string $url): ?string
    {
        if (preg_match(self::SHAPE, $url, $m) !== 1 || (($m['port'] ?? '') !== '' && ((int) $m['port'] < 1 || (int) $m['port'] > 65535))) {
            return 'must be an address and nothing else, like http://127.0.0.1:8410 - a host, an optional port and base path, with no query string, fragment or credentials';
        }

        if (OutboundHostGuard::isLinkLocalOrMetadataHost($m['host'])) {
            return 'must not point at a link-local or cloud metadata address';
        }

        return null;
    }
}
