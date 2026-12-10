<?php

namespace App\Services\LookingGlass;

use App\Models\Device;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsClientException;
use App\Services\RouterOs\RouterOsConnection;
use App\Services\RouterOs\RouterOsTarget;

/**
 * The router looking glass (FR-45): ping, traceroute, route lookup and BGP summary run on a
 * MikroTik over the RouterOS API. Read-only commands only, and only validated values reach the
 * router - an IP address, a prefix, a count - as structured API words, never raw options.
 *
 * Called from RunLookingGlassJob; the controller has already checked the router is opted in.
 */
class LookingGlass
{
    public const COMMANDS = ['ping', 'traceroute', 'route', 'bgp'];

    public const MAX_PINGS = 10;

    public const MAX_HOPS = 30;

    /** Long enough for 30 silent hops at a second each, plus the slack RouterOS takes. */
    private const READ_TIMEOUT = 75;

    /** BGP route attributes worth a label, in display order. Any other bgp.* field is still shown. */
    public const BGP_LABELS = [
        'bgp.as-path' => 'AS path',
        'bgp.nexthop' => 'BGP next hop',
        'bgp.local-pref' => 'Local preference',
        'bgp.med' => 'MED',
        'bgp.origin' => 'Origin',
        'bgp.communities' => 'Communities',
        'bgp.large-communities' => 'Large communities',
        'bgp.ext-communities' => 'Extended communities',
        'bgp.atomic-aggregate' => 'Atomic aggregate',
        'bgp.weight' => 'Weight',
    ];

    public function __construct(private RouterOsClient $client) {}

    /** Why this router can't be used as a looking glass right now, or null when it can. */
    public static function ineligibleReason(Device $device): ?string
    {
        if (! $device->looking_glass) {
            return 'This router is not enabled as a looking glass.';
        }
        if ($device->mgmt_ip === null || $device->mgmt_ip === '') {
            return 'The router has no management IP.';
        }
        if ($device->agent_id !== null) {
            return "It's reached through a remote agent, which can't run looking-glass commands yet.";
        }
        if (RouterOsTarget::forConfig($device) === null) {
            return 'No RouterOS API login on the router. Add a RouterOS credential to it.';
        }

        return null;
    }

    /**
     * @param  'ping'|'traceroute'|'route'|'bgp'  $command
     * @return array<string, mixed>
     *
     * @throws LookingGlassException with a message for the operator
     */
    public function run(Device $device, string $command, ?string $target, int $count = 5): array
    {
        $reason = self::ineligibleReason($device);
        if ($reason !== null) {
            throw new LookingGlassException($reason);
        }
        $host = RouterOsTarget::forConfig($device);

        try {
            $conn = $this->client->open($host->withReadTimeout(self::READ_TIMEOUT));
        } catch (RouterOsClientException) {
            throw new LookingGlassException("Couldn't reach the RouterOS API on {$host->host}:{$host->port}. Is the API service enabled and allowed from this server?");
        }

        try {
            return match ($command) {
                'ping' => $this->ping($conn, (string) $target, max(1, min(self::MAX_PINGS, $count))),
                'traceroute' => $this->traceroute($conn, (string) $target),
                'route' => $this->route($conn, (string) $target),
                'bgp' => $this->bgp($conn),
                default => throw new LookingGlassException('Unknown command.'),
            };
        } catch (RouterOsClientException $e) {
            throw new LookingGlassException(self::explain($e->getMessage()));
        } finally {
            $conn->close();
        }
    }

    /** @return array<string, mixed> */
    private function ping(RouterOsConnection $conn, string $address, int $count): array
    {
        $rows = $conn->query('/tool/ping', ['address' => $address, 'count' => (string) $count]);
        self::throwOnTrap($rows);

        $replies = [];
        $last = [];
        foreach ($rows as $r) {
            if (isset($r['seq'])) {
                $replies[] = [
                    'seq' => (int) $r['seq'],
                    'host' => $r['host'] ?? null,
                    'time_ms' => self::ms($r['time'] ?? null),
                    'ttl' => isset($r['ttl']) ? (int) $r['ttl'] : null,
                    'size' => isset($r['size']) ? (int) $r['size'] : null,
                    'status' => ($r['status'] ?? '') !== '' ? $r['status'] : null,
                ];
            }
            $last = $r; // the running totals come on every row; the last has the final ones
        }

        return [
            'command' => 'ping',
            'target' => $address,
            'replies' => $replies,
            'sent' => (int) ($last['sent'] ?? count($replies)),
            'received' => (int) ($last['received'] ?? 0),
            'loss_pct' => (int) ($last['packet-loss'] ?? 100),
            'min_ms' => self::ms($last['min-rtt'] ?? null),
            'avg_ms' => self::ms($last['avg-rtt'] ?? null),
            'max_ms' => self::ms($last['max-rtt'] ?? null),
        ];
    }

    /** RouterOS sends the whole hop table again as each probe lands (a `.section` each); the last one is the result. */
    private function traceroute(RouterOsConnection $conn, string $address): array
    {
        $rows = $conn->query('/tool/traceroute', [
            'address' => $address,
            'count' => '1',
            'max-hops' => (string) self::MAX_HOPS,
            'use-dns' => 'no',
        ]);
        self::throwOnTrap($rows);

        $sections = [];
        foreach ($rows as $r) {
            $sections[(int) ($r['.section'] ?? 0)][] = $r;
        }
        $final = $sections === [] ? [] : $sections[max(array_keys($sections))];

        $hops = [];
        foreach ($final as $i => $r) {
            $hops[] = [
                'hop' => $i + 1,
                'address' => ($r['address'] ?? '') !== '' ? $r['address'] : null,
                'loss_pct' => (int) ($r['loss'] ?? 100),
                'last_ms' => self::ms($r['last'] ?? null),
                'avg_ms' => self::ms($r['avg'] ?? null),
                'best_ms' => self::ms($r['best'] ?? null),
                'worst_ms' => self::ms($r['worst'] ?? null),
                'status' => ($r['status'] ?? '') !== '' ? $r['status'] : null,
            ];
        }
        // Anything after the hop where the target answered is padding.
        $at = array_search($address, array_column($hops, 'address'), true);
        if ($at !== false) {
            $hops = array_slice($hops, 0, $at + 1);
        }

        return ['command' => 'traceroute', 'target' => $address, 'hops' => $hops, 'reached' => $at !== false];
    }

    /**
     * The longest prefix in the router's table covering an address (or that exact prefix), and
     * every path to it. All covering prefixes go in one OR'd query, so the router scans its table
     * once however big it is.
     *
     * @return array<string, mixed>
     */
    private function route(RouterOsConnection $conn, string $query): array
    {
        $candidates = self::coveringPrefixes($query);
        $where = array_map(fn (string $p): array => ['dst-address', $p], $candidates);
        $rows = $conn->query('/routing/route/print', [], $where, true);
        self::throwOnTrap($rows, 'Route lookup needs RouterOS 7.');

        $best = null;
        foreach ($rows as $r) {
            $len = (int) explode('/', (string) ($r['dst-address'] ?? '/-1'))[1];
            if ($best === null || $len > $best) {
                $best = $len;
            }
        }
        $matched = array_values(array_filter($rows, fn ($r) => $best !== null && (int) explode('/', (string) ($r['dst-address'] ?? '/-1'))[1] === $best));
        usort($matched, fn ($a, $b) => [($b['active'] ?? '') === 'true', -(int) ($a['distance'] ?? 255)] <=> [($a['active'] ?? '') === 'true', -(int) ($b['distance'] ?? 255)]);

        return [
            'command' => 'route',
            'target' => $query,
            'prefix' => $matched[0]['dst-address'] ?? null,
            'paths' => array_map(self::path(...), $matched),
        ];
    }

    /** @return list<string> an exact prefix as given, or every prefix covering an address, longest first */
    public static function coveringPrefixes(string $query): array
    {
        if (str_contains($query, '/')) {
            [$ip, $len] = explode('/', $query, 2);

            return [self::network($ip, (int) $len).'/'.(int) $len];
        }
        $max = str_contains($query, ':') ? 128 : 32;
        $out = [];
        for ($len = $max; $len >= 0; $len--) {
            $out[] = self::network($query, $len).'/'.$len;
        }

        return $out;
    }

    private static function network(string $ip, int $len): string
    {
        $bin = (string) inet_pton($ip);
        $bytes = strlen($bin);
        $out = '';
        for ($i = 0; $i < $bytes; $i++) {
            $bits = max(0, min(8, $len - $i * 8));
            $mask = $bits === 0 ? 0 : (0xFF << (8 - $bits)) & 0xFF;
            $out .= chr(ord($bin[$i]) & $mask);
        }

        return (string) inet_ntop($out);
    }

    /** @param  array<string, string>  $r */
    private static function path(array $r): array
    {
        $bgp = [];
        foreach (self::BGP_LABELS as $key => $label) {
            if (($r[$key] ?? '') !== '') {
                $bgp[] = ['key' => $key, 'label' => $label, 'value' => $r[$key]];
            }
        }
        foreach ($r as $key => $value) {
            if (str_starts_with($key, 'bgp.') && ! isset(self::BGP_LABELS[$key]) && $value !== '') {
                $bgp[] = ['key' => $key, 'label' => substr($key, 4), 'value' => $value];
            }
        }
        // Which protocol put it there: RouterOS flags the route with one of these.
        $protocol = null;
        foreach (['bgp' => 'BGP', 'ospf' => 'OSPF', 'static' => 'static', 'connect' => 'connected', 'rip' => 'RIP', 'dhcp' => 'DHCP', 'vpn' => 'VPN', 'modem' => 'modem'] as $flag => $name) {
            if (($r[$flag] ?? '') === 'true') {
                $protocol = $name;
                break;
            }
        }

        return [
            'dst' => $r['dst-address'] ?? null,
            'active' => ($r['active'] ?? '') === 'true',
            'protocol' => $protocol,
            'from' => $r['belongs-to'] ?? null,
            'gateway' => ($r['gateway'] ?? '') !== '' ? $r['gateway'] : null,
            'immediate_gw' => ($r['immediate-gw'] ?? '') !== '' ? $r['immediate-gw'] : null,
            'distance' => isset($r['distance']) ? (int) $r['distance'] : null,
            'table' => $r['routing-table'] ?? null,
            'blackhole' => ($r['blackhole'] ?? '') === 'true',
            'bgp' => $bgp,
        ];
    }

    /** @return array<string, mixed> */
    private function bgp(RouterOsConnection $conn): array
    {
        $sessions = $conn->query('/routing/bgp/session/print');
        self::throwOnTrap($sessions, 'BGP summary needs RouterOS 7.');
        $connections = $conn->query('/routing/bgp/connection/print');
        self::throwOnTrap($connections, 'BGP summary needs RouterOS 7.');

        $peers = [];
        $seen = [];
        foreach ($sessions as $s) {
            $established = ($s['established'] ?? '') === 'true' || ($s['uptime'] ?? '') !== '';
            $peers[] = [
                'name' => $s['name'] ?? '?',
                'remote_address' => $s['remote.address'] ?? null,
                'remote_as' => $s['remote.as'] ?? null,
                'role' => $s['local.role'] ?? (($s['ebgp'] ?? null) !== null ? 'ebgp' : null),
                'state' => $established ? 'established' : 'down',
                'uptime' => ($s['uptime'] ?? '') !== '' ? $s['uptime'] : null,
                'prefixes' => isset($s['prefix-count']) ? (int) $s['prefix-count'] : null,
                'last_down' => ($s['last-stopped'] ?? '') !== '' ? $s['last-stopped'] : null,
            ];
            $seen[preg_replace('/-\d+$/', '', (string) ($s['name'] ?? ''))] = true;
        }
        // Configured peers with no session at all: disabled, or never got as far as a session.
        foreach ($connections as $c) {
            $name = (string) ($c['name'] ?? '');
            if ($name === '' || isset($seen[$name])) {
                continue;
            }
            $peers[] = [
                'name' => $name,
                'remote_address' => isset($c['remote.address']) ? preg_replace('#/(32|128)$#', '', $c['remote.address']) : null,
                'remote_as' => $c['remote.as'] ?? null,
                'role' => $c['local.role'] ?? null,
                'state' => ($c['disabled'] ?? '') === 'true' ? 'disabled' : 'idle',
                'uptime' => null,
                'prefixes' => null,
                'last_down' => null,
            ];
        }
        usort($peers, fn ($a, $b) => [$a['state'] !== 'established', $a['name']] <=> [$b['state'] !== 'established', $b['name']]);

        return ['command' => 'bgp', 'target' => null, 'peers' => $peers];
    }

    /** RouterOS refuses a command with one `message` row (a `!trap`), not an exception. */
    private static function throwOnTrap(array $rows, ?string $unknownCommand = null): void
    {
        if (count($rows) === 1 && isset($rows[0]['message']) && count($rows[0]) === 1) {
            $msg = (string) $rows[0]['message'];
            if ($unknownCommand !== null && str_contains($msg, 'no such command')) {
                throw new LookingGlassException($unknownCommand);
            }
            throw new LookingGlassException(self::explain($msg));
        }
    }

    private static function explain(string $message): string
    {
        if (preg_match('/not enough permissions|permission/i', $message)) {
            return 'The router refused: the RouterOS login My Mate uses lacks the permission for this (the "test" policy for ping and traceroute, "read" for routes).';
        }
        if (preg_match('/timeout|timed out/i', $message)) {
            return 'The router took too long to answer.';
        }

        return 'The router said: '.mb_strimwidth(preg_replace('/^RouterOS query failed: /', '', $message) ?? $message, 0, 200, '...');
    }

    /** "12ms", "1s200ms", "850us", "timeout" -> milliseconds, or null. */
    public static function ms(?string $v): ?float
    {
        if ($v === null || $v === '' || ! preg_match('/\d/', $v)) {
            return null;
        }
        $total = 0.0;
        preg_match_all('/(\d+(?:\.\d+)?)(ms|us|s|m)/', $v, $m, PREG_SET_ORDER);
        if ($m === []) {
            return is_numeric($v) ? (float) $v : null;
        }
        foreach ($m as [, $n, $unit]) {
            $total += (float) $n * match ($unit) {
                'm' => 60000.0,
                's' => 1000.0,
                'ms' => 1.0,
                'us' => 0.001,
            };
        }

        return round($total, 3);
    }
}
