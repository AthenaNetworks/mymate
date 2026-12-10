<?php

namespace App\Services\Tools;

use Closure;

/**
 * The Tools page's NTP check (FR-44): a few SNTP v4 client queries (RFC 4330) to UDP 123, and
 * what the server says about itself - stratum, reference, leap indicator, root delay and
 * dispersion - plus its offset from this server's clock and the round trip, per sample and for
 * the best one (the lowest round trip, the most trustworthy offset).
 *
 * Offset and delay use the standard four timestamps: t1 we sent, t2 it received, t3 it sent,
 * t4 we received. offset = ((t2 - t1) + (t3 - t4)) / 2, delay = (t4 - t1) - (t3 - t2).
 */
class NtpCheck
{
    public const SAMPLES = 3;

    /** Seconds between the NTP epoch (1900) and the Unix epoch (1970). */
    private const EPOCH = 2208988800;

    private const LEAP = [0 => 'none', 1 => 'last minute has 61 seconds', 2 => 'last minute has 59 seconds', 3 => 'not synchronised'];

    private const KISS = [
        'DENY' => 'access denied by the server', 'RSTR' => 'access restricted by the server', 'RATE' => 'rate limited: asked too often',
        'INIT' => 'not synchronised yet', 'STEP' => 'stepping its clock', 'AUTH' => 'authentication failed', 'NKEY' => 'no key',
    ];

    /** @var Closure(string, string, float): ?string|null tests only */
    private static ?Closure $transport = null;

    /** Replace the network with a fake: fn (host, request packet, timeout) => reply packet or null. */
    public static function fakeTransport(?Closure $transport): void
    {
        self::$transport = $transport;
    }

    /** @return array{host: string, address: ?string, answered: bool, samples: list<array<string, mixed>>, best: ?array<string, mixed>, error: ?string} */
    public function check(string $host): array
    {
        $address = filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : (self::$transport !== null ? $host : self::resolve($host));
        if ($address === null) {
            return ['host' => $host, 'address' => null, 'answered' => false, 'samples' => [], 'best' => null, 'error' => "{$host} doesn't resolve."];
        }

        $timeout = max(0.5, (float) config('mymate.tools.ntp.timeout', 2));
        $samples = [];
        for ($i = 0; $i < self::SAMPLES; $i++) {
            $sample = $this->sample($address, $timeout);
            $samples[] = $sample;
            if ($sample === null || ($sample['kiss'] ?? null) !== null) {
                break; // no answer, or it told us to go away: asking again won't help
            }
            if ($i < self::SAMPLES - 1) {
                usleep(200_000);
            }
        }

        $answered = array_values(array_filter($samples));
        if ($answered === []) {
            return [
                'host' => $host, 'address' => $address, 'answered' => false, 'samples' => [], 'best' => null,
                'error' => "No answer from {$address} on UDP 123 within {$timeout}s: it isn't an NTP server, or the port is filtered.",
            ];
        }

        $usable = array_values(array_filter($answered, fn ($s) => $s['kiss'] === null));
        usort($usable, fn ($a, $b) => $a['delay_ms'] <=> $b['delay_ms']);

        return ['host' => $host, 'address' => $address, 'answered' => true, 'samples' => $answered, 'best' => $usable[0] ?? $answered[0], 'error' => null];
    }

    /** @return array<string, mixed>|null */
    private function sample(string $address, float $timeout): ?array
    {
        // LI 0, version 4, mode 3 (client); the transmit timestamp is our t1, echoed back as origin.
        $t1 = microtime(true);
        $packet = chr((0 << 6) | (4 << 3) | 3).str_repeat("\0", 39).self::toNtp($t1);
        $reply = $this->send($address, $packet, $timeout);
        $t4 = microtime(true);

        return $reply === null ? null : self::parse($reply, $packet, $t1, $t4);
    }

    /** @return array<string, mixed>|null null when it isn't a valid reply to our packet */
    public static function parse(string $reply, string $request, float $t1, float $t4): ?array
    {
        if (strlen($reply) < 48) {
            return null;
        }
        $first = ord($reply[0]);
        $mode = $first & 0x07;
        // A server answers in mode 4 (or 5, broadcast) and echoes our transmit time as its origin.
        if (($mode !== 4 && $mode !== 5) || substr($reply, 24, 8) !== substr($request, 40, 8)) {
            return null;
        }

        $li = $first >> 6;
        $stratum = ord($reply[1]);
        $refId = substr($reply, 12, 4);
        $t2 = self::fromNtp(substr($reply, 32, 8));
        $t3 = self::fromNtp(substr($reply, 40, 8));

        $kiss = null;
        if ($stratum === 0) {
            $code = rtrim($refId, "\0");
            $kiss = ['code' => $code, 'meaning' => self::KISS[$code] ?? 'refused'];
        }

        return [
            'version' => ($first >> 3) & 0x07,
            'stratum' => $stratum,
            'leap' => self::LEAP[$li],
            'reference' => self::reference($stratum, $refId),
            'poll_s' => 2 ** self::signedByte($reply[2]),
            'precision_s' => 2 ** self::signedByte($reply[3]),
            'root_delay_ms' => round(self::fixed16($reply, 4) * 1000, 3),
            'root_dispersion_ms' => round(self::fixed16($reply, 8) * 1000, 3),
            'reference_time' => self::isoOrNull(self::fromNtp(substr($reply, 16, 8))),
            'server_time' => self::isoOrNull($t3),
            'offset_ms' => round((($t2 - $t1) + ($t3 - $t4)) / 2 * 1000, 3),
            'delay_ms' => round((($t4 - $t1) - ($t3 - $t2)) * 1000, 3),
            'kiss' => $kiss,
        ];
    }

    private function send(string $address, string $packet, float $timeout): ?string
    {
        if (self::$transport !== null) {
            return (self::$transport)($address, $packet, $timeout);
        }

        $host = str_contains($address, ':') ? "[{$address}]" : $address;
        $sock = @stream_socket_client("udp://{$host}:123", $errno, $errstr, $timeout);
        if ($sock === false) {
            return null;
        }
        $sec = (int) $timeout;
        stream_set_timeout($sock, $sec, (int) (($timeout - $sec) * 1e6));
        @fwrite($sock, $packet);
        $data = @fread($sock, 512);
        fclose($sock);

        return is_string($data) && $data !== '' ? $data : null;
    }

    private static function resolve(string $host): ?string
    {
        $ip = gethostbyname($host);
        if ($ip !== $host && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }
        $v6 = @dns_get_record($host, DNS_AAAA);

        return is_array($v6) && isset($v6[0]['ipv6']) ? $v6[0]['ipv6'] : null;
    }

    /** Stratum 1: a source code such as GPS or PPS. Higher: the upstream server's IPv4 (an IPv6 upstream shows as a hash). */
    private static function reference(int $stratum, string $refId): string
    {
        if ($stratum <= 1) {
            $code = rtrim($refId, "\0");

            return preg_match('/^[\x20-\x7e]{1,4}$/', $code) ? $code : bin2hex($refId);
        }

        return implode('.', array_map('ord', str_split($refId)));
    }

    public static function toNtp(float $unix): string
    {
        $secs = (int) floor($unix);
        $frac = (int) (($unix - $secs) * 4294967296);

        return pack('NN', ($secs + self::EPOCH) & 0xFFFFFFFF, $frac & 0xFFFFFFFF);
    }

    public static function fromNtp(string $bytes): float
    {
        ['s' => $s, 'f' => $f] = unpack('Ns/Nf', $bytes);
        if ($s === 0 && $f === 0) {
            return 0.0;
        }

        return $s - self::EPOCH + $f / 4294967296;
    }

    private static function fixed16(string $reply, int $at): float
    {
        ['i' => $i, 'f' => $f] = unpack('ni/nf', substr($reply, $at, 4));

        return $i + $f / 65536;
    }

    private static function signedByte(string $b): int
    {
        $v = ord($b);

        return $v > 127 ? $v - 256 : $v;
    }

    private static function isoOrNull(float $unix): ?string
    {
        return $unix <= 0 ? null : gmdate('Y-m-d\TH:i:s', (int) $unix).sprintf('.%03dZ', (int) (($unix - floor($unix)) * 1000));
    }
}
