<?php

namespace App\Actions\Alerts\Messages;

use App\Actions\Alerts\TrunkAlerts;
use App\Models\Device;
use App\Models\DeviceUnit;
use App\Models\NetworkInterface;
use App\Services\Trunks\TrunkEnd;
use App\Services\Trunks\TrunkEnds;
use App\Services\Trunks\TrunkState;
use Illuminate\Support\Collection;

/**
 * The `trunk` variables of a trunk alert: both ends and every cable between them, as they are when
 * the message is written. A device or trunk My Mate has comes with the address of its page; what it
 * only heard of comes with a name alone.
 */
final class TrunkContext
{
    /**
     * @param  string|null  $level  what the alert said when it fired
     * @return array<string, mixed>|null null when the trunk is gone
     */
    public static function for(int $trunkId, ?string $level): ?array
    {
        $trunk = NetworkInterface::find($trunkId);
        if ($trunk === null) {
            return null;
        }
        $state = new TrunkState($trunk, NetworkInterface::where('aggregate_interface_id', $trunkId)->orderBy('if_index')->get());
        $ends = app(TrunkEnds::class)->of([$state])[$trunkId] ?? [];
        $devices = Device::withoutGlobalScopes()->with('site')
            ->whereIntegerInRaw('id', array_filter([$trunk->device_id, ...array_map(fn (TrunkEnd $e) => $e->deviceId, $ends)]))
            ->get()->keyBy('id');
        $ports = NetworkInterface::whereIntegerInRaw('id', array_filter(array_map(fn (TrunkEnd $e) => $e->portId, $ends)))
            ->get(['id', 'oper_status'])->keyBy('id');

        $links = [];
        foreach ($state->members as $m) {
            $end = $ends[$m->id] ?? new TrunkEnd;
            $links[] = self::link(
                $m->name, $trunk->device_id, $m->id, $m->oper_status,
                $end->portName, $end->deviceId, $end->portId, $ports->get($end->portId)?->oper_status,
            );
        }

        $near = $devices->get($trunk->device_id);
        $maps = AlertContext::maps($devices->keys()->all());

        return self::shape($state, $level, [
            'name' => (string) $near?->name, 'ip' => $near?->mgmt_ip, 'unit' => null, 'down' => $near !== null && TrunkAlerts::isDown($near),
            'url' => self::url("/devices/{$trunk->device_id}"), 'trunk' => $trunk->name, 'trunk_url' => self::url("/devices/{$trunk->device_id}/ports/{$trunkId}"),
            'maps' => $maps[$trunk->device_id] ?? [],
        ], self::far($ends, $devices, $maps), $links, collect($ends)->max('seenAt'));
    }

    /**
     * Made-up data for previews: a trunk that lost one of its two ports.
     *
     * @param  array<string, mixed>  $device  the `device` variables of the same preview
     */
    public static function sample(array $device, bool $recovery): array
    {
        $deviceId = $device['id'];
        $up = $recovery ? 'up' : 'down';
        $member = fn (int $id, string $port, string $status): NetworkInterface => (new NetworkInterface)->forceFill(['id' => $id, 'name' => $port, 'oper_status' => $status, 'speed_mbps' => 10_000]);
        $trunk = (new NetworkInterface)->forceFill(['id' => 0, 'name' => 'Trk1', 'oper_status' => 'up', 'speed_mbps' => $recovery ? 20_000 : 10_000]);

        return self::shape(
            new TrunkState($trunk, new Collection([$member(1, '1/A1', 'up'), $member(2, '2/A1', $up)])), 'warning',
            ['name' => $device['name'], 'ip' => $device['ip'] ?? null, 'unit' => null, 'down' => false, 'url' => self::url("/devices/{$deviceId}"), 'trunk' => 'Trk1', 'trunk_url' => self::url("/devices/{$deviceId}/ports/0"), 'maps' => $device['maps']],
            ['name' => 'dist-sw-02', 'ip' => '10.20.0.3', 'unit' => null, 'down' => false, 'url' => self::url('/devices/0'), 'trunk' => 'bond1', 'trunk_url' => self::url('/devices/0/ports/0'), 'maps' => [['name' => 'North Yard', 'url' => self::url('/maps/1-north-yard')]]],
            [
                self::link('1/A1', $deviceId, 0, 'up', 'sfp-sfpplus1', 0, 0, 'up'),
                self::link('2/A1', $deviceId, 0, $up, 'sfp-sfpplus2', 0, 0, $up),
            ],
            null,
        );
    }

    /** "TRUNK DOWN" or "TRUNK LOST A PORT". */
    public static function label(array $trunk): string
    {
        return $trunk['level'] === 'critical' ? 'TRUNK DOWN' : 'TRUNK LOST A PORT';
    }

    /** "core-1 (10.0.0.1) Trk21 to tor-1 bond1: 1 of 2 ports up", for a subject or a text message. */
    public static function subject(array $trunk): string
    {
        [$a, $b] = [$trunk['near'], $trunk['far']];
        $far = $b === null ? '' : ' to '.trim(implode(' ', array_filter([$b['name'], $b['unit'], $b['trunk']])));

        return $a['name'].($a['ip'] ? " ({$a['ip']})" : '')." {$a['trunk']}{$far}: {$trunk['count']}";
    }

    /** @return array<string, mixed> */
    private static function shape(TrunkState $state, ?string $level, array $near, ?array $far, array $links, ?\DateTimeInterface $seenAt): array
    {
        return [
            'level' => $level ?? $state->level ?? 'warning',
            'name' => $state->trunk->name,
            'up' => $state->up, 'total' => $state->total, 'expected' => $state->expected,
            'count' => $state->trunk->oper_status === 'down' && $state->up > 0 ? "down, {$state->count()}" : $state->count(),
            'speed' => $state->speed(),
            'near' => $near, 'far' => $far, 'links' => $links,
            'far_seen_at' => $seenAt,
        ];
    }

    /**
     * The other end as a whole, null when nothing is known or the cables go to different places (an
     * MLAG pair): the list of cables names each one then.
     *
     * @param  array<int, TrunkEnd>  $ends
     * @param  Collection<int, Device>  $devices
     * @param  array<int, list<array{name: string, url: string}>>  $maps
     */
    private static function far(array $ends, Collection $devices, array $maps): ?array
    {
        $known = collect($ends)->filter(fn (TrunkEnd $e) => $e->deviceId !== null || $e->heardAs !== null);
        if ($known->unique(fn (TrunkEnd $e) => $e->deviceId ?? $e->heardAs)->count() !== 1) {
            return null;
        }
        $end = $known->first(fn (TrunkEnd $e) => $e->trunkName !== null) ?? $known->first();
        $device = $devices->get($end->deviceId);

        return [
            'name' => $device?->name ?? $end->heardAs,
            'ip' => $device?->mgmt_ip,
            // The unit of a pair, when the device isn't known by the name on the cable.
            'unit' => $device !== null && $end->heardAs !== null && $end->heardAs !== $device->name ? self::unit($device, $end->heardAs) : null,
            'down' => $device !== null && TrunkAlerts::isDown($device),
            'url' => $device !== null ? self::url("/devices/{$device->id}") : null,
            'trunk' => $end->trunkName,
            'trunk_url' => $end->trunkId !== null ? self::url("/devices/{$end->deviceId}/ports/{$end->trunkId}") : null,
            'maps' => $maps[$end->deviceId ?? 0] ?? [],
        ];
    }

    /** "HA2 (standby)", or just the name when the pair's units aren't known. */
    private static function unit(Device $device, string $name): string
    {
        $unit = $device->units->first(fn (DeviceUnit $u) => strtolower($u->name) === strtolower($name));
        $role = $unit?->down_since !== null ? 'down' : $unit?->role;

        return $name.($role !== null ? " ({$role})" : '');
    }

    /** One cable; it's down when either end says so. */
    private static function link(string $from, int $fromDevice, int $fromId, ?string $fromStatus, ?string $to, ?int $toDevice, ?int $toId, ?string $toStatus): array
    {
        return [
            'from' => $from, 'from_url' => self::url("/devices/{$fromDevice}/ports/{$fromId}"),
            'to' => $to, 'to_url' => $toId !== null ? self::url("/devices/{$toDevice}/ports/{$toId}") : null,
            'down' => $fromStatus === 'down' || $toStatus === 'down',
        ];
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }
}
