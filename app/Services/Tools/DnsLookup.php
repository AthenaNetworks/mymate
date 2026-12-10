<?php

namespace App\Services\Tools;

use Closure;
use React\Dns\Config\Config;
use React\Dns\Model\Message;
use React\Dns\Model\Record;
use React\Dns\Protocol\BinaryDumper;
use React\Dns\Protocol\Parser;
use React\Dns\Query\Query;

/**
 * The Tools page's DNS lookup (FR-44): asks one resolver - this server's, or one the operator
 * names by IP - for a record type, and reports what came back the way `dig` would: answers with
 * TTLs, the response code, the AA / RA / AD flags, the authority section when there's no answer,
 * and how long it took.
 *
 * Synchronous and dependency-free: ReactPHP's DNS message encoder and parser over a plain
 * blocking UDP socket, retried over TCP when the answer comes back truncated. No `dig` binary.
 */
class DnsLookup
{
    public const TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'TXT', 'SOA', 'SRV', 'CAA', 'PTR'];

    /** What "All" asks for, in this order. */
    public const ALL = ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'TXT', 'SOA', 'CAA'];

    private const RCODES = [0 => 'NOERROR', 1 => 'FORMERR', 2 => 'SERVFAIL', 3 => 'NXDOMAIN', 4 => 'NOTIMP', 5 => 'REFUSED'];

    /** @var Closure(string, string, bool, float): ?string|null tests only */
    private static ?Closure $transport = null;

    /** Replace the network with a fake: fn (server, packet, tcp, timeout) => raw reply or null. */
    public static function fakeTransport(?Closure $transport): void
    {
        self::$transport = $transport;
    }

    /** The resolver this server uses: the first nameserver in /etc/resolv.conf. */
    public static function systemResolver(): ?string
    {
        try {
            $servers = Config::loadSystemConfigBlocking()->nameservers;
        } catch (\Throwable) {
            return null;
        }
        foreach ($servers as $s) {
            // Entries can carry a scope ("fe80::1%eth0") or be written as a URL by newer React.
            $ip = preg_replace('/^(?:udp|tcp):\/\/|%.*$/', '', (string) $s);
            $ip = trim((string) $ip, '[]');
            if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                return $ip;
            }
        }

        return null;
    }

    /** An IP becomes its reverse name (PTR); anything else is used as is, lower-cased, no trailing dot. */
    public static function queryName(string $name): string
    {
        $name = trim($name);
        if (filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return implode('.', array_reverse(explode('.', $name))).'.in-addr.arpa';
        }
        if (filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $hex = bin2hex((string) inet_pton($name));

            return implode('.', array_reverse(str_split($hex))).'.ip6.arpa';
        }

        return rtrim(strtolower($name), '.');
    }

    /**
     * @param  string  $type  one of TYPES, or 'ALL'
     * @return array{name: string, server: string, queries: list<array<string, mixed>>}
     */
    public function lookup(string $name, string $type, ?string $server): array
    {
        $server ??= self::systemResolver() ?? '127.0.0.1';
        $isIp = filter_var(trim($name), FILTER_VALIDATE_IP) !== false;
        $qname = self::queryName($name);
        // An IP asked for anything but PTR means the reverse lookup.
        $types = $isIp ? ['PTR'] : ($type === 'ALL' ? self::ALL : [$type]);

        $queries = [];
        foreach ($types as $t) {
            $result = $this->query($qname, $t, $server);
            $queries[] = $result;
            if (! $result['ok']) {
                break; // a resolver that didn't answer once won't for the next type: don't wait 8 times
            }
        }

        return ['name' => $qname, 'server' => $server, 'queries' => $queries];
    }

    /** @return array<string, mixed> one question and its answer */
    private function query(string $name, string $type, string $server): array
    {
        $timeout = max(0.5, (float) config('mymate.tools.dns.timeout', 3));
        $request = Message::createRequestForQuery(new Query($name, (int) constant(Message::class.'::TYPE_'.$type), Message::CLASS_IN));
        $packet = (new BinaryDumper)->toBinary($request);
        // Set AD in the query: a validating resolver then reports whether the answer was
        // DNSSEC-validated (RFC 6840 5.7). The encoder has no field for it.
        $packet[3] = chr(ord($packet[3]) | 0x20);

        $started = microtime(true);
        $raw = $this->send($server, $packet, false, $timeout);
        $tcp = false;
        $reply = $raw === null ? null : $this->parse($raw, $request->id);
        if ($reply !== null && $reply->tc) {
            $tcpRaw = $this->send($server, $packet, true, $timeout);
            $tcpReply = $tcpRaw === null ? null : $this->parse($tcpRaw, $request->id);
            if ($tcpReply !== null) {
                [$raw, $reply, $tcp] = [$tcpRaw, $tcpReply, true];
            }
        }
        $ms = (int) round((microtime(true) - $started) * 1000);

        if ($reply === null || $raw === null) {
            return ['type' => $type, 'ok' => false, 'error' => "No answer from {$server} within {$timeout}s.", 'time_ms' => $ms];
        }

        return [
            'type' => $type,
            'ok' => true,
            'rcode' => self::RCODES[$reply->rcode] ?? (string) $reply->rcode,
            'flags' => [
                'aa' => (bool) $reply->aa,
                'ra' => (bool) $reply->ra,
                'ad' => (ord($raw[3] ?? "\0") & 0x20) !== 0,
                'tc' => (bool) $reply->tc,
            ],
            'tcp' => $tcp,
            'answers' => array_map(self::record(...), $reply->answers),
            'authority' => $reply->answers === [] ? array_map(self::record(...), $reply->authority) : [],
            'time_ms' => $ms,
        ];
    }

    private function parse(string $raw, int $id): ?Message
    {
        try {
            $msg = (new Parser)->parseMessage($raw);
        } catch (\Throwable) {
            return null;
        }

        return $msg->id === $id && $msg->qr ? $msg : null;
    }

    private function send(string $server, string $packet, bool $tcp, float $timeout): ?string
    {
        if (self::$transport !== null) {
            return (self::$transport)($server, $packet, $tcp, $timeout);
        }

        $host = str_contains($server, ':') ? "[{$server}]" : $server;
        $sock = @stream_socket_client(($tcp ? 'tcp' : 'udp')."://{$host}:53", $errno, $errstr, $timeout);
        if ($sock === false) {
            return null;
        }
        $sec = (int) $timeout;
        stream_set_timeout($sock, $sec, (int) (($timeout - $sec) * 1e6));

        try {
            if (! $tcp) {
                @fwrite($sock, $packet);
                $data = @fread($sock, 65535);

                return is_string($data) && $data !== '' ? $data : null;
            }

            @fwrite($sock, pack('n', strlen($packet)).$packet);
            $len = $this->readExactly($sock, 2);
            if ($len === null) {
                return null;
            }

            return $this->readExactly($sock, unpack('n', $len)[1]);
        } finally {
            fclose($sock);
        }
    }

    /** @param  resource  $sock */
    private function readExactly($sock, int $n): ?string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = @fread($sock, $n - strlen($buf));
            if (! is_string($chunk) || $chunk === '' || stream_get_meta_data($sock)['timed_out']) {
                return null;
            }
            $buf .= $chunk;
        }

        return $buf;
    }

    /** @return array{name: string, type: string, ttl: int, data: string} */
    private static function record(Record $r): array
    {
        $type = self::typeName($r->type);
        $d = $r->data;
        $data = match (true) {
            $r->type === Message::TYPE_MX && is_array($d) => "{$d['priority']} {$d['target']}",
            $r->type === Message::TYPE_SRV && is_array($d) => "{$d['priority']} {$d['weight']} {$d['port']} {$d['target']}",
            $r->type === Message::TYPE_SOA && is_array($d) => "{$d['mname']} {$d['rname']} {$d['serial']} {$d['refresh']} {$d['retry']} {$d['expire']} {$d['minimum']}",
            $r->type === Message::TYPE_CAA && is_array($d) => "{$d['flag']} {$d['tag']} \"{$d['value']}\"",
            ($r->type === Message::TYPE_TXT || $r->type === Message::TYPE_SPF) && is_array($d) => implode(' ', array_map(fn ($s) => '"'.addcslashes((string) $s, '"\\').'"', $d)),
            is_string($d) && mb_check_encoding($d, 'UTF-8') => $d,
            is_string($d) => '\\# '.strlen($d).' '.bin2hex($d),
            default => (string) json_encode($d),
        };

        return ['name' => (string) $r->name, 'type' => $type, 'ttl' => (int) $r->ttl, 'data' => mb_scrub($data, 'UTF-8')];
    }

    private static function typeName(int $type): string
    {
        static $names = null;
        if ($names === null) {
            $names = [];
            foreach ((new \ReflectionClass(Message::class))->getConstants() as $k => $v) {
                if (str_starts_with($k, 'TYPE_')) {
                    $names[$v] = substr($k, 5);
                }
            }
        }

        return $names[$type] ?? "TYPE{$type}";
    }
}
