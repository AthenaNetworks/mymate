<?php

namespace App\Services\Tools;

use App\Support\OutboundHostGuard;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The Tools page's WHOIS lookup (FR-44): a domain, IP, CIDR or ASN, looked up over RDAP - the
 * JSON successor to WHOIS - at the registry IANA's bootstrap files name for it, and summarised
 * (registrar, dates, name servers, DNSSEC for a domain; name, range, country, organisation and
 * abuse contact for an IP or ASN), with the raw record alongside. A domain whose registry has no
 * RDAP falls back to classic port-43 WHOIS via whois.iana.org's referral, as raw text.
 *
 * Every registry URL and WHOIS server goes through the outbound-host guard and is connected to
 * at the address that was checked; redirects are followed by hand, https only, at most three.
 */
class WhoisLookup
{
    public const BOOTSTRAP = 'https://data.iana.org/rdap/';

    private const MAX_REDIRECTS = 3;

    private const MAX_RAW = 200_000;

    /** @var Closure(string, string): ?string|null tests only */
    private static ?Closure $port43 = null;

    /** Replace port-43 WHOIS with a fake: fn (host, query) => reply text or null. */
    public static function fakePort43(?Closure $fake): void
    {
        self::$port43 = $fake;
    }

    /**
     * What kind of thing the operator typed, normalised: ['asn', '13335'], ['ip', '1.1.1.1'],
     * ['ip', '1.1.1.0/24'], ['domain', 'example.com'], or null when it's none of them.
     *
     * @return array{0: 'asn'|'ip'|'domain', 1: string}|null
     */
    public static function classify(string $input): ?array
    {
        $q = trim($input);
        if (preg_match('/^(?:as)?(\d{1,10})$/i', $q, $m) && (int) $m[1] <= 4294967295) {
            return ['asn', (string) (int) $m[1]];
        }
        if (filter_var($q, FILTER_VALIDATE_IP) !== false) {
            return ['ip', $q];
        }
        if (preg_match('#^([0-9a-f:.]+)/(\d{1,3})$#i', $q, $m) && filter_var($m[1], FILTER_VALIDATE_IP) !== false) {
            $max = str_contains($m[1], ':') ? 128 : 32;

            return (int) $m[2] <= $max ? ['ip', $m[1].'/'.(int) $m[2]] : null;
        }
        $domain = rtrim(strtolower($q), '.');
        if (function_exists('idn_to_ascii') && preg_match('/[^\x00-\x7f]/', $domain)) {
            $domain = (string) idn_to_ascii($domain, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        }
        if (str_contains($domain, '.') && Targets::isHost($domain) && filter_var($domain, FILTER_VALIDATE_IP) === false) {
            return ['domain', $domain];
        }

        return null;
    }

    /**
     * @return array{query: string, kind: string, source: 'rdap'|'whois', server: string, summary: array<string, mixed>, raw: string}
     *
     * @throws WhoisException with a message for the operator
     */
    public function lookup(string $input): array
    {
        $what = self::classify($input);
        if ($what === null) {
            throw new WhoisException('Enter a domain, IP address, prefix or AS number.');
        }
        [$kind, $query] = $what;

        return Cache::remember('tools:whois:'.$kind.':'.$query, now()->addMinutes(15), function () use ($kind, $query) {
            $base = $this->rdapBase($kind, $query);
            if ($base === null) {
                if ($kind === 'domain') {
                    return $this->port43Domain($query);
                }
                throw new WhoisException('No registry is listed for that '.($kind === 'asn' ? 'AS number' : 'address').'.');
            }

            $path = match ($kind) {
                'asn' => 'autnum/'.$query,
                'ip' => 'ip/'.$query,
                default => 'domain/'.$query,
            };
            [$url, $json] = $this->fetchRdap(rtrim($base, '/').'/'.$path);

            return [
                'query' => $query,
                'kind' => $kind,
                'source' => 'rdap',
                'server' => (string) parse_url($url, PHP_URL_HOST),
                'summary' => $kind === 'domain' ? self::domainSummary($json) : self::networkSummary($json),
                'raw' => substr((string) json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, self::MAX_RAW),
            ];
        });
    }

    /** The RDAP base URL IANA lists for this domain / address / ASN, or null when there's none. */
    private function rdapBase(string $kind, string $query): ?string
    {
        $file = match ($kind) {
            'asn' => 'asn',
            'domain' => 'dns',
            default => str_contains($query, ':') ? 'ipv6' : 'ipv4',
        };
        $services = $this->bootstrap($file);

        $best = null;
        $bestScore = -1;
        foreach ($services as $service) {
            [$keys, $urls] = [$service[0] ?? [], $service[1] ?? []];
            $url = self::preferHttps($urls);
            if ($url === null) {
                continue;
            }
            foreach ($keys as $key) {
                $score = match ($kind) {
                    'asn' => self::asnScore((int) $query, (string) $key),
                    'domain' => self::domainScore($query, strtolower((string) $key)),
                    default => self::cidrScore(explode('/', $query)[0], (string) $key),
                };
                if ($score > $bestScore) {
                    [$best, $bestScore] = [$url, $score];
                }
            }
        }

        return $bestScore >= 0 ? $best : null;
    }

    /** @return list<array{0: list<string>, 1: list<string>}> IANA's services list, cached a day */
    private function bootstrap(string $file): array
    {
        $key = "tools:rdap-bootstrap:{$file}";
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $res = Http::timeout($this->timeout())->acceptJson()->get(self::BOOTSTRAP.$file.'.json');
        } catch (ConnectionException) {
            throw new WhoisException('Could not reach IANA to find the right registry.');
        }
        $services = $res->successful() ? $res->json('services') : null;
        if (! is_array($services)) {
            throw new WhoisException('Could not read IANA\'s registry list.');
        }
        Cache::put($key, $services, now()->addDay());

        return $services;
    }

    /**
     * GET an RDAP URL: guarded, pinned, redirects followed by hand.
     *
     * @return array{0: string, 1: array<string, mixed>} the final URL and the decoded record
     */
    private function fetchRdap(string $url): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            if (! str_starts_with($url, 'https://')) {
                throw new WhoisException('The registry sent us to a non-https address; not followed.');
            }
            $target = OutboundHostGuard::inspectUrl($url);
            if (! $target->isSafe()) {
                throw new WhoisException('The registry address isn\'t one this server may contact.');
            }
            try {
                $res = Http::timeout($this->timeout())
                    ->withoutRedirecting()
                    ->withOptions($target->pinned())
                    ->accept('application/rdap+json, application/json')
                    ->get($url);
            } catch (ConnectionException) {
                throw new WhoisException('The registry ('.parse_url($url, PHP_URL_HOST).') didn\'t answer.');
            }

            if ($res->redirect()) {
                $next = (string) $res->header('Location');
                if ($next === '') {
                    break;
                }
                $url = str_starts_with($next, '/') ? preg_replace('#^(https://[^/]+).*$#', '$1', $url).$next : $next;

                continue;
            }
            if ($res->status() === 404) {
                throw new WhoisException('The registry ('.parse_url($url, PHP_URL_HOST).') has no record of that.');
            }
            if ($res->status() === 429) {
                throw new WhoisException('The registry is rate-limiting lookups; try again in a minute.');
            }
            $json = $res->json();
            if (! $res->successful() || ! is_array($json)) {
                throw new WhoisException('The registry ('.parse_url($url, PHP_URL_HOST).') answered with an error ('.$res->status().').');
            }

            return [$url, $json];
        }

        throw new WhoisException('Too many redirects from the registry.');
    }

    /** Classic WHOIS for a domain whose registry has no RDAP: ask IANA who serves the TLD, then ask them. */
    private function port43Domain(string $domain): array
    {
        $tld = substr((string) strrchr('.'.$domain, '.'), 1);
        $iana = $this->port43('whois.iana.org', $tld);
        $server = ($iana !== null && preg_match('/^(?:refer|whois):\s*(\S+)/mi', $iana, $m)) ? strtolower($m[1]) : null;
        if ($server === null) {
            throw new WhoisException("No RDAP or WHOIS server is known for .{$tld}.");
        }
        if (! OutboundHostGuard::isSafeHost($server)) {
            throw new WhoisException('The WHOIS server for that domain isn\'t one this server may contact.');
        }
        $text = $this->port43($server, $domain);
        if ($text === null || trim($text) === '') {
            throw new WhoisException("The WHOIS server ({$server}) didn't answer.");
        }

        return [
            'query' => $domain,
            'kind' => 'domain',
            'source' => 'whois',
            'server' => $server,
            'summary' => [],
            'raw' => substr(mb_scrub(trim($text), 'UTF-8'), 0, self::MAX_RAW),
        ];
    }

    private function port43(string $host, string $query): ?string
    {
        if (self::$port43 !== null) {
            return (self::$port43)($host, $query);
        }

        $timeout = $this->timeout();
        $sock = @fsockopen($host, 43, $errno, $errstr, $timeout);
        if ($sock === false) {
            return null;
        }
        stream_set_timeout($sock, $timeout);
        fwrite($sock, $query."\r\n");
        $out = '';
        while (! feof($sock) && strlen($out) < self::MAX_RAW) {
            $chunk = fread($sock, 8192);
            if ($chunk === false || stream_get_meta_data($sock)['timed_out']) {
                break;
            }
            $out .= $chunk;
        }
        fclose($sock);

        return $out === '' ? null : $out;
    }

    private function timeout(): int
    {
        return max(2, (int) config('mymate.tools.whois.timeout', 8));
    }

    /** @param  list<string>  $urls */
    private static function preferHttps(array $urls): ?string
    {
        foreach ($urls as $u) {
            if (str_starts_with((string) $u, 'https://')) {
                return (string) $u;
            }
        }

        return null;
    }

    /** Longest matching suffix wins ("com.au" over "au"); -1 = no match. */
    private static function domainScore(string $domain, string $tld): int
    {
        return ($domain === $tld || str_ends_with($domain, '.'.$tld)) ? substr_count($tld, '.') + 1 : -1;
    }

    /** "1-1876" or "13335": 0 when the ASN is in range (narrower ranges score higher), else -1. */
    private static function asnScore(int $asn, string $range): int
    {
        [$lo, $hi] = array_pad(explode('-', $range, 2), 2, null);
        $lo = (int) $lo;
        $hi = $hi === null ? $lo : (int) $hi;

        return ($asn >= $lo && $asn <= $hi) ? (int) max(0, 4294967295 - ($hi - $lo)) : -1;
    }

    /** Prefix length when $ip is inside $cidr (longest prefix wins), else -1. */
    private static function cidrScore(string $ip, string $cidr): int
    {
        [$net, $len] = array_pad(explode('/', $cidr, 2), 2, null);
        $a = @inet_pton($ip);
        $b = @inet_pton((string) $net);
        if ($a === false || $b === false || strlen($a) !== strlen($b)) {
            return -1;
        }
        $len = $len === null ? strlen($a) * 8 : (int) $len;
        $bytes = intdiv($len, 8);
        $bits = $len % 8;
        if (substr($a, 0, $bytes) !== substr($b, 0, $bytes)) {
            return -1;
        }
        if ($bits > 0) {
            $mask = (0xFF << (8 - $bits)) & 0xFF;
            if ((ord($a[$bytes]) & $mask) !== (ord($b[$bytes]) & $mask)) {
                return -1;
            }
        }

        return $len;
    }

    /** @param  array<string, mixed>  $j */
    private static function domainSummary(array $j): array
    {
        $ns = [];
        foreach ((array) ($j['nameservers'] ?? []) as $n) {
            if (is_array($n) && isset($n['ldhName'])) {
                $ns[] = strtolower((string) $n['ldhName']);
            }
        }

        return array_filter([
            'name' => $j['unicodeName'] ?? $j['ldhName'] ?? null,
            'registrar' => self::entityName($j, 'registrar'),
            'registrant' => self::entityName($j, 'registrant'),
            'status' => array_values(array_map('strval', (array) ($j['status'] ?? []))),
            'registered' => self::event($j, 'registration'),
            'expires' => self::event($j, 'expiration'),
            'changed' => self::event($j, 'last changed'),
            'nameservers' => $ns,
            'dnssec' => isset($j['secureDNS']['delegationSigned']) ? (bool) $j['secureDNS']['delegationSigned'] : null,
            'abuse' => self::entityEmail($j, 'abuse'),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** @param  array<string, mixed>  $j */
    private static function networkSummary(array $j): array
    {
        $range = null;
        if (isset($j['startAddress'], $j['endAddress'])) {
            $range = $j['startAddress'].' - '.$j['endAddress'];
        } elseif (isset($j['startAutnum'])) {
            $range = ($j['startAutnum'] === ($j['endAutnum'] ?? null)) ? 'AS'.$j['startAutnum'] : 'AS'.$j['startAutnum'].' - AS'.($j['endAutnum'] ?? '?');
        }
        $cidrs = [];
        foreach ((array) ($j['cidr0_cidrs'] ?? []) as $c) {
            if (is_array($c) && isset($c['length'])) {
                $cidrs[] = ($c['v4prefix'] ?? $c['v6prefix'] ?? '?').'/'.$c['length'];
            }
        }

        return array_filter([
            'name' => $j['name'] ?? null,
            'handle' => $j['handle'] ?? null,
            'range' => $range,
            'cidr' => $cidrs,
            'type' => $j['type'] ?? null,
            'country' => $j['country'] ?? null,
            'organisation' => self::entityName($j, 'registrant'),
            'abuse' => self::entityEmail($j, 'abuse'),
            'registered' => self::event($j, 'registration'),
            'changed' => self::event($j, 'last changed'),
            'status' => array_values(array_map('strval', (array) ($j['status'] ?? []))),
        ], fn ($v) => $v !== null && $v !== []);
    }

    /** @param  array<string, mixed>  $j */
    private static function event(array $j, string $action): ?string
    {
        foreach ((array) ($j['events'] ?? []) as $e) {
            if (is_array($e) && ($e['eventAction'] ?? null) === $action && isset($e['eventDate'])) {
                return (string) $e['eventDate'];
            }
        }

        return null;
    }

    /** The vCard "fn" of the first entity (searched depth-first) with this role. */
    private static function entityName(array $j, string $role): ?string
    {
        $e = self::findEntity($j, $role);
        $fn = $e === null ? null : self::vcard($e, 'fn');

        return $fn ?? ($e['handle'] ?? null);
    }

    private static function entityEmail(array $j, string $role): ?string
    {
        $e = self::findEntity($j, $role);

        return $e === null ? null : self::vcard($e, 'email');
    }

    /** @return array<string, mixed>|null */
    private static function findEntity(array $j, string $role, int $depth = 0): ?array
    {
        if ($depth > 4) {
            return null;
        }
        foreach ((array) ($j['entities'] ?? []) as $e) {
            if (is_array($e) && in_array($role, (array) ($e['roles'] ?? []), true)) {
                return $e;
            }
        }
        foreach ((array) ($j['entities'] ?? []) as $e) {
            if (is_array($e) && ($found = self::findEntity($e, $role, $depth + 1)) !== null) {
                return $found;
            }
        }

        return null;
    }

    private static function vcard(array $entity, string $field): ?string
    {
        foreach ((array) ($entity['vcardArray'][1] ?? []) as $prop) {
            if (is_array($prop) && ($prop[0] ?? null) === $field && is_string($prop[3] ?? null) && trim($prop[3]) !== '') {
                return trim($prop[3]);
            }
        }

        return null;
    }
}
