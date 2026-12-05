<?php

namespace App\Http\Middleware;

use App\Support\EngineLog;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Only a known proxy gets to say who the client is.
 *
 * `X-Forwarded-For` decides `$request->ip()`, and with it the per-address rate limits (sign-in
 * above all) and the address written to the audit log. nginx passes the header to PHP exactly as
 * the browser sent it, so unless the connection comes from a proxy we were told about
 * (`mymate.trusted_proxies`, env MYMATE_TRUSTED_PROXIES - loopback by default, which covers a
 * Cloudflare Tunnel or proxy running on this box) the header is the client describing itself, and
 * anyone could pick a new address for every request. From such a peer it is removed, leaving the
 * address of whoever actually connected.
 *
 * The other forwarded headers (proto / host / port) are deliberately left alone: HTTPS detection
 * behind a TLS-terminating proxy depends on them, and they only affect the sender's own request.
 */
class IgnoreUntrustedForwardedFor
{
    private const HEADER = 'X-Forwarded-For';

    /** How often (seconds) the "ignored a forwarded address" hint is written to the engine log. */
    private const HINT_EVERY = 3600;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->headers->has(self::HEADER)) {
            return $next($request);
        }

        $peer = (string) $request->server->get('REMOTE_ADDR', '');
        if (! $this->trusted($peer)) {
            $request->headers->remove(self::HEADER);
            $this->hint($peer);
        }

        return $next($request);
    }

    private function trusted(string $peer): bool
    {
        $proxies = array_values(array_filter(array_map(
            fn ($entry): string => trim((string) $entry),
            (array) config('mymate.trusted_proxies', []),
        ), fn (string $entry): bool => $entry !== ''));

        if (in_array('*', $proxies, true)) {
            return true;
        }
        if ($peer === '' || $proxies === []) {
            return false;
        }

        return IpUtils::checkIp($peer, $proxies);
    }

    /**
     * A proxy that was never listed is the likely cause when every operator suddenly shares one
     * address (and one sign-in limit), so say so in the log - at most once an hour, and never at
     * the cost of the request.
     */
    private function hint(string $peer): void
    {
        try {
            if (Cache::add('mymate:untrusted-forwarded-for-hint', 1, self::HINT_EVERY)) {
                EngineLog::warning('proxy: ignored a forwarded client address from a peer that is not a trusted proxy', [
                    'peer' => $peer,
                    'fix' => 'if this is your reverse proxy, add its address to MYMATE_TRUSTED_PROXIES',
                ]);
            }
        } catch (Throwable) {
            // The log line is a convenience; a cache outage must not fail the request.
        }
    }
}
