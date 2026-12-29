<?php

namespace App\Services\Trunks;

use App\Models\NetworkInterface;
use Illuminate\Support\Collection;

/**
 * How a trunk is doing against what's expected of it. The same rules as the Ports tab
 * (resources/js/features/device-page/lib/trunks.ts):
 *
 * - One that is down, was never seen up and has no member up isn't in use: an empty slot a switch
 *   always lists, or a bond set up ahead of time. It never has a problem.
 * - Expected is every member, unless the trunk was told to expect fewer (`expected_members`).
 * - Fewer up than expected is a warning. No member up, or the trunk itself down, is critical.
 */
final readonly class TrunkState
{
    public int $total;

    public int $up;

    public int $expected;

    public bool $inUse;

    /** @var 'warning'|'critical'|null */
    public ?string $level;

    /** @param  Collection<int, NetworkInterface>  $members */
    public function __construct(public NetworkInterface $trunk, public Collection $members)
    {
        // A member with no state yet isn't known to be down.
        $down = $members->where('oper_status', 'down')->count();
        $this->total = $members->count();
        $this->up = $this->total - $down;
        $this->expected = min(max(1, $trunk->expected_members ?? $this->total), max(1, $this->total));

        $this->inUse = $trunk->trunk_seen_up_at !== null || $trunk->oper_status !== 'down' || $members->contains('oper_status', 'up');
        $this->level = match (true) {
            ! $this->inUse => null,
            $trunk->oper_status === 'down', $this->total > 0 && $this->up === 0 => 'critical',
            $this->total > 0 && $this->up < $this->expected => 'warning',
            default => null,
        };
    }

    /** Mbps the trunk could carry with every member up; null when no member's speed is known. */
    public function fullMbps(): ?int
    {
        $fastest = (int) $this->members->max('speed_mbps');

        return $fastest > 0 ? $fastest * $this->total : null;
    }

    /** "1 of 2 ports up", with what was expected when that isn't all of them. */
    public function count(): string
    {
        if ($this->total === 0) {
            return 'member ports unknown';
        }
        $ports = $this->total === 1 ? 'port' : 'ports';

        return "{$this->up} of {$this->total} {$ports} up".($this->expected < $this->total ? ", {$this->expected} expected" : '');
    }

    /** "10G of 20G", or null when it's down or running at full speed. */
    public function speed(): ?string
    {
        $now = (int) $this->trunk->speed_mbps;
        $full = $this->fullMbps();

        return $this->trunk->oper_status === 'up' && $now > 0 && $full !== null && $full > $now
            ? self::mbps($now).' of '.self::mbps($full) : null;
    }

    public static function mbps(int $mbps): string
    {
        return $mbps >= 1000 ? rtrim(rtrim(number_format($mbps / 1000, 1, '.', ''), '0'), '.').'G' : "{$mbps}M";
    }
}
