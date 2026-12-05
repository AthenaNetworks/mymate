<?php

namespace App\Support;

use Closure;

/**
 * Guards server-initiated outbound requests to operator-supplied targets (alert webhooks,
 * NOCgenie, the SSO provider, the LibreNMS import, SMTP settings) to block SSRF. Resolves the
 * host and rejects loopback, link-local (incl. the cloud metadata address 169.254.169.254),
 * "this network", and reserved/multicast ranges - i.e. PHP's FILTER_FLAG_NO_RES_RANGE
 * semantics, applied to a *resolved* IP so a hostname can't launder around it - plus the cloud
 * metadata services that sit outside those ranges.
 *
 * RFC1918 and public ranges are deliberately allowed: an internal-IP Messenger
 * webhook and an internal SMTP relay are both legitimate, already-shipped
 * use cases - this only blocks ranges with zero legitimate use as an alert/mail
 * destination. The same goes for 100.64.0.0/10 (carrier-grade NAT, and what overlay VPNs
 * hand out) and IPv6 unique-local space: internal networks, allowed but for the one metadata
 * address in each.
 *
 * Called at both save-time (validation) and send-time (immediately before the request fires).
 * The send-time check on its own does NOT close the DNS-rebinding gap: the HTTP client looks
 * the name up again, and a name can answer differently each time. What closes it is sending
 * the request to the addresses that were checked - {@see OutboundTarget::pinned()}, which
 * every guarded HTTP caller passes to the client. What stays open:
 *
 *  - SMTP. The mailer resolves the host itself and can't be handed an address without
 *    breaking certificate checks, so mail is checked before each send but not pinned.
 *  - A forward proxy (HTTPS_PROXY and friends). The proxy does the lookup, so neither the
 *    check here nor the pin decides where the request ends up.
 *  - A PHP without the curl extension: no pin (the packages and the Docker image ship curl).
 *
 * A name that doesn't resolve is not treated as safe. At save-time that is a validation error
 * of its own; at send-time callers treat it as a failure that may pass ({@see OutboundTarget}).
 */
class OutboundHostGuard
{
    /** A host name once normalised: letters, digits, hyphens and (for internal names) underscores. */
    private const HOST_NAME = '/\A(?=.{1,253}\z)[a-z0-9_-]{1,63}(?:\.[a-z0-9_-]{1,63})*\z/';

    /** Replaces the system lookup - tests only ({@see resolveUsing()}). */
    private static ?Closure $resolver = null;

    public static function isSafeUrl(string $url): bool
    {
        return self::inspectUrl($url)->isSafe();
    }

    public static function isSafeHost(string $host): bool
    {
        return self::inspect($host)->isSafe();
    }

    /** The verdict on a URL's host, with the port the request will use (for the pin). */
    public static function inspectUrl(string $url): OutboundTarget
    {
        [$host, $port] = self::hostAndPort($url);

        return $host === null ? OutboundTarget::blocked() : self::inspect($host, $port);
    }

    /**
     * The verdict on a host: an address in any notation, or a name judged by every address
     * it resolves to. With a port, a safe name comes with those addresses to pin.
     */
    public static function inspect(string $host, ?int $port = null): OutboundTarget
    {
        return self::verdict($host, $port, self::isSafeAddress(...));
    }

    /**
     * The verdict on a sidecar's URL (the Rusted engine, the CMR controller). Those live on
     * loopback or a private address - which inspectUrl() refuses or has no opinion on - so
     * here only link-local addresses and the cloud metadata services block: a sidecar is
     * never at one of those.
     */
    public static function inspectSidecarUrl(string $url): OutboundTarget
    {
        [$host, $port] = self::hostAndPort($url);

        return $host === null
            ? OutboundTarget::blocked()
            : self::verdict($host, $port, static fn (string $ip): bool => ! self::isLinkLocalOrMetadata($ip));
    }

    /** @return array{?string, ?int} the URL's host and the port a request to it uses */
    private static function hostAndPort(string $url): array
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! is_string($parts['host'] ?? null) || $parts['host'] === '') {
            return [null, null];
        }

        return [$parts['host'], $parts['port'] ?? match (strtolower((string) ($parts['scheme'] ?? ''))) {
            'https' => 443,
            'http' => 80,
            default => null,
        }];
    }

    /** @param  callable(string): bool  $allowed  whether an address may be contacted */
    private static function verdict(string $host, ?int $port, callable $allowed): OutboundTarget
    {
        $name = self::normalise($host);
        if ($name === null) {
            return OutboundTarget::blocked();
        }

        $literal = self::literal($name);
        $ips = $literal !== null ? [$literal] : self::lookup($name);
        if ($ips === []) {
            return OutboundTarget::unresolved();
        }

        foreach ($ips as $ip) {
            if (! $allowed($ip)) {
                return OutboundTarget::blocked();
            }
        }

        if ($literal !== null || $port === null) {
            return OutboundTarget::safe();
        }

        // Both spellings of the name: curl looks one written with a trailing dot up as written.
        $addresses = implode(',', $ips);

        return OutboundTarget::safe(["{$name}:{$port}:{$addresses}", "{$name}.:{$port}:{$addresses}"]);
    }

    /**
     * Swap the system lookup for a callback (host name in, list of IP addresses out; an empty
     * list means the name doesn't resolve), or pass null to restore it. For tests, which must
     * not wait on - or get different answers from - real DNS.
     *
     * @param  (Closure(string): list<string>)|null  $resolver
     */
    public static function resolveUsing(?Closure $resolver): void
    {
        self::$resolver = $resolver;
    }

    /**
     * The host as it will be looked up, or null when it isn't a host: brackets off an IPv6
     * literal, an internationalised name converted to ASCII, lower-cased, no trailing dot.
     *
     * Only plain names get past this. The HTTP client is free to interpret anything else in
     * its own way - percent-escapes, or lookalike digits that IDNA folds into plain ones
     * ("①②⑦.⓪.⓪.①" is 127.0.0.1) - so the conversion is done here, explicitly, and the
     * converted form is what gets checked.
     */
    private static function normalise(string $host): ?string
    {
        // parse_url() leaves the brackets on an IPv6 literal ("[::1]"); they mean nothing else.
        if (str_starts_with($host, '[')) {
            $host = str_ends_with($host, ']') ? substr($host, 1, -1) : '';

            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? strtolower($host) : null;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return strtolower($host); // a bare IPv6 address (a mail host, a management IP)
        }

        if (preg_match('/[^\x21-\x7E]/', $host) === 1) {
            $host = self::toAscii($host);
            if ($host === null) {
                return null;
            }
        }

        $host = strtolower($host);
        if (str_ends_with($host, '.')) {
            $host = substr($host, 0, -1); // "127.0.0.1." and "localhost." are still those hosts
        }

        return preg_match(self::HOST_NAME, $host) === 1 ? $host : null;
    }

    /**
     * An internationalised name in the ASCII form it resolves under, or null if it has none.
     * The two IDNA mappings in use (transitional and not) disagree on a few characters - ß, ς,
     * the zero-width joiners - and send such a name to two different places; which one the
     * HTTP client picks is its business, so a name they disagree on is refused.
     */
    private static function toAscii(string $host): ?string
    {
        if (! function_exists('idn_to_ascii')) {
            return null; // no intl extension: can't tell what the name becomes, so don't guess
        }

        $strict = @idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        $loose = @idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return is_string($strict) && $strict !== '' && $strict === $loose ? $strict : null;
    }

    /** The IP address a normalised host stands for when it is one, in any notation; else null. */
    private static function literal(string $name): ?string
    {
        if (filter_var($name, FILTER_VALIDATE_IP) !== false) {
            return $name;
        }

        // curl/most HTTP clients accept inet_aton-style alternate IPv4 notation
        // (decimal "2130706433", octal "0177.0.0.1", hex "0x7f.0.0.1", short-form
        // "127.1") that filter_var() does NOT recognise as an IP - without this,
        // such a host would be looked up as a name, not resolve, and never be seen for
        // the 127.0.0.1 it is in practice. Confirmed via `curl -v http://2130706433/` etc.
        return self::parseInetAtonStyle($name);
    }

    /**
     * Every address a name resolves to, the way the HTTP client (and the mailer) will resolve
     * it: getaddrinfo(), which reads the hosts file as well as DNS. dns_get_record() asks DNS
     * only, so "localhost" and any other hosts-file name looked unresolvable to it while the
     * request itself went to loopback.
     *
     * @return list<string>
     */
    private static function lookup(string $name): array
    {
        if (self::$resolver !== null) {
            return array_values((self::$resolver)($name));
        }

        $ips = [];
        if (function_exists('socket_addrinfo_lookup')) {
            foreach (@socket_addrinfo_lookup($name, null, ['ai_socktype' => SOCK_STREAM]) ?: [] as $info) {
                $address = socket_addrinfo_explain($info)['ai_addr'] ?? [];
                $ips[] = $address['sin_addr'] ?? $address['sin6_addr'] ?? null;
            }
        } else {
            // No sockets extension: the hosts file and A records through gethostbynamel(), AAAA
            // records from DNS. (A hosts-file name with only an IPv6 address is missed, and so
            // comes back unresolved - refused, not allowed.)
            $ips = @gethostbynamel($name) ?: [];
            foreach (@dns_get_record($name, DNS_AAAA) ?: [] as $record) {
                $ips[] = $record['ipv6'] ?? null;
            }
        }

        return array_values(array_unique(array_filter($ips, 'is_string')));
    }

    private static function isSafeAddress(string $ip): bool
    {
        $ip = self::unmapped($ip);

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) !== false
            && ! self::isMulticast($ip)
            && ! self::isLinkLocalOrMetadata($ip);
    }

    /**
     * An IPv4-mapped IPv6 address (::ffff:a.b.c.d) connects to the IPv4 address inside it, so
     * that is the one to judge. Done here rather than left to filter_var(), whose answer
     * depends on the PHP version: 8.3 calls ::ffff:127.0.0.1 unreserved, 8.4 calls every
     * mapped address reserved.
     */
    private static function unmapped(string $ip): string
    {
        return self::isIpv4Mapped($ip) ? (string) inet_ntop(substr((string) inet_pton($ip), 12)) : $ip;
    }

    /** Is this ::ffff:a.b.c.d (however it is written)? */
    public static function isIpv4Mapped(string $ip): bool
    {
        $bin = @inet_pton($ip);

        return $bin !== false && strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10)."\xFF\xFF");
    }

    /**
     * 169.254.0.0/16 and fe80::/10, plus the metadata services that sit outside link-local
     * space: AWS's IPv6 endpoint and Alibaba Cloud's. Compared as bytes, so the way an address
     * happens to be written doesn't matter.
     */
    private static function isLinkLocalOrMetadata(string $ip): bool
    {
        $bin = @inet_pton(self::unmapped($ip));
        if ($bin === false) {
            return false;
        }

        if (strlen($bin) === 4) {
            return str_starts_with($bin, "\xA9\xFE") || $bin === inet_pton('100.100.100.200');
        }

        return (ord($bin[0]) === 0xFE && (ord($bin[1]) & 0xC0) === 0x80) || $bin === inet_pton('fd00:ec2::254');
    }

    /**
     * FILTER_FLAG_NO_RES_RANGE covers 240.0.0.0/4 but not 224.0.0.0/4 (IPv4 multicast),
     * and does not cover ff00::/8 (IPv6 multicast) either - add both explicitly.
     */
    private static function isMulticast(string $ip): bool
    {
        if (($long = ip2long($ip)) !== false) {
            return ($long & 0xF0000000) === 0xE0000000; // 224.0.0.0/4
        }

        $bin = @inet_pton($ip);

        return $bin !== false && strlen($bin) === 16 && ord($bin[0]) === 0xFF; // ff00::/8
    }

    /** Parses a dotted/decimal/octal/hex IPv4 host the way inet_aton()-based resolvers do. */
    private static function parseInetAtonStyle(string $host): ?string
    {
        if ($host === '' || ! preg_match('/^[0-9a-fA-Fx.]+$/', $host)) {
            return null;
        }

        $parts = explode('.', $host);
        if (count($parts) > 4 || in_array('', $parts, true)) {
            return null;
        }

        $values = [];
        foreach ($parts as $part) {
            $value = self::parseUnsignedPart($part);
            if ($value === null) {
                return null;
            }
            $values[] = $value;
        }

        $count = count($values);
        foreach (array_slice($values, 0, -1) as $v) {
            if ($v > 0xFF) {
                return null; // every part except the last must fit in one byte
            }
        }

        $last = $values[$count - 1];
        $lastMax = match ($count) {
            1 => 0xFFFFFFFF,
            2 => 0xFFFFFF,
            3 => 0xFFFF,
            default => 0xFF,
        };
        if ($last > $lastMax) {
            return null;
        }

        $ip = $last;
        for ($i = 0; $i < $count - 1; $i++) {
            $ip |= $values[$i] << (8 * (3 - $i));
        }

        return long2ip($ip & 0xFFFFFFFF);
    }

    /** One dot-separated part as hex ("0x..."), octal ("0..."), or decimal - else null. */
    private static function parseUnsignedPart(string $part): ?int
    {
        if (preg_match('/^0[xX]([0-9a-fA-F]+)$/', $part, $m)) {
            return hexdec($m[1]);
        }
        if (preg_match('/^0([0-7]*)$/', $part, $m)) {
            return $m[1] === '' ? 0 : octdec($m[1]);
        }
        if (preg_match('/^[1-9][0-9]*$/', $part)) {
            return (int) $part;
        }

        return null;
    }
}
