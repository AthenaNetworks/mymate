<?php

namespace App\Services\Syslog;

use App\Models\Device;
use App\Models\SyslogSource;
use Illuminate\Support\Facades\Cache;

/**
 * Which device a syslog sender IP belongs to (FR-41): the operator's assignment on the sender
 * first, else the device whose management IP it is - but only when exactly one device has that
 * IP (management IPs are only unique per agent, GitHub #49, so two sites can share 10.0.0.1 and
 * we can't tell which one sent it).
 *
 * The receiver keeps one of these in memory and calls refresh() on a timer, and straight away
 * when an assignment changes (the controller bumps VERSION_KEY), so the hot path is an array
 * lookup, never a query per message.
 */
class SourceResolver
{
    /** Bumped whenever an assignment changes; the receiver reloads when it sees a new value. */
    public const VERSION_KEY = 'syslog:sources-version';

    /** @var array<string, int> ip => device id, assignments */
    private array $assigned = [];

    /** @var array<string, int> ip => device id, unique management IPs */
    private array $mgmt = [];

    public function refresh(): void
    {
        $this->assigned = SyslogSource::query()
            ->whereNotNull('device_id')
            ->pluck('device_id', 'source_ip')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $this->mgmt = self::managementIps();
    }

    public function resolve(string $ip): ?int
    {
        return $this->assigned[$ip] ?? $this->mgmt[$ip] ?? null;
    }

    /** How a sender is matched, for the Senders tab: 'assigned', 'management_ip' or null. */
    public function matchedBy(string $ip): ?string
    {
        return isset($this->assigned[$ip]) ? 'assigned' : (isset($this->mgmt[$ip]) ? 'management_ip' : null);
    }

    /**
     * Management IP => device id, for IPs only one device has. Reads past the restricted-operator
     * scope on purpose: this is matching, not something shown to a user.
     *
     * @return array<string, int>
     */
    public static function managementIps(): array
    {
        $rows = Device::withoutGlobalScopes()
            ->whereNotNull('mgmt_ip')
            ->where('mgmt_ip', '!=', '')
            ->get(['id', 'mgmt_ip']);

        $map = [];
        $seen = [];
        foreach ($rows as $d) {
            $ip = self::normalise((string) $d->mgmt_ip);
            $seen[$ip] = ($seen[$ip] ?? 0) + 1;
            $map[$ip] = (int) $d->id;
        }

        return array_filter($map, fn (int $_, string $ip): bool => $seen[$ip] === 1, ARRAY_FILTER_USE_BOTH);
    }

    /** "::ffff:10.0.0.1" (an IPv4 sender on a dual-stack socket) is 10.0.0.1; IPv6 is compressed. */
    public static function normalise(string $ip): string
    {
        $ip = trim($ip);
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return $ip;
        }
        if (strlen($bin) === 16 && str_starts_with($bin, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($bin, 12));
        }

        return (string) inet_ntop($bin);
    }

    public static function bumpVersion(): void
    {
        Cache::forever(self::VERSION_KEY, (string) microtime(true));
    }
}
