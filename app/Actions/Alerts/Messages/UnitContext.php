<?php

namespace App\Actions\Alerts\Messages;

use App\Actions\Alerts\UnitCover;
use App\Models\Device;
use App\Models\DeviceFailover;
use App\Models\DeviceUnit;
use App\Models\NetworkInterface;
use App\Services\Trunks\TrunkState;
use App\Services\Units\UnitCables;
use App\Services\Units\UnitsState;

/** The `units` variables of a unit alert: every unit as it is when the message is written. */
final class UnitContext
{
    /** The most trunks listed one by one. */
    private const LISTED = 10;

    /**
     * @param  array<string, mixed>  $evidence  what the alert was about when it fired
     * @return array<string, mixed>|null null when the device has no units any more
     */
    public static function for(Device $device, array $evidence): ?array
    {
        $state = UnitsState::of($device);
        if ($state->units->isEmpty()) {
            return null;
        }
        $kind = $evidence['kind'] ?? 'down';
        $about = $state->units->whereIn('id', $evidence['units'] ?? []);
        $failover = $kind === 'change' ? DeviceFailover::find($evidence['failover'] ?? 0) : null;
        $link = $kind === 'link' ? $state->link() : null;

        return [
            'kind' => $kind,
            'level' => $evidence['level'] ?? 'warning',
            'headline' => match (true) {
                $failover !== null => "{$failover->to_name} took over from {$failover->from_name}",
                $kind === 'link' => $link !== null ? "chassis link, {$link['up']} of {$link['total']} ports up" : 'chassis link',
                $about->isNotEmpty() => $about->map(fn (DeviceUnit $u) => $u->name.' '.($kind === 'standby' ? implode(' and ', $state->notReady($u)) ?: $state->describe($u) : $state->describe($u)))->implode(', '),
                default => $state->summary(),
            },
            'summary' => rtrim($state->summary(), '.'),
            'list' => $state->units->map(fn (DeviceUnit $u) => [
                'name' => $u->name, 'role' => $u->role, 'serial' => $u->serial, 'ok' => $u->ready,
                'state' => ucfirst(self::state($state, $u)),
            ])->all(),
            'failover_at' => $state->failover?->at,
            'included' => self::included($state, $about->filter(fn (DeviceUnit $u) => ! $u->ready)->all()),
            'url' => self::url("/devices/{$device->id}?tab=units"),
        ];
    }

    private static function state(UnitsState $state, DeviceUnit $unit): string
    {
        if ($unit->down_since !== null) {
            return (string) preg_replace('/^is /', '', $state->downText($unit));
        }
        $wrong = $state->notReady($unit);

        return $wrong !== [] ? (string) preg_replace('/^is /', '', implode(', ', $wrong)) : ($unit->synced === true && $unit->role !== 'active' ? 'up, in sync' : 'up');
    }

    /**
     * The trunks these units took down or left on fewer ports.
     *
     * @param  array<int, DeviceUnit>  $units
     * @return list<array{name: string, device: string, url: string, text: string}>
     */
    private static function included(UnitsState $state, array $units): array
    {
        $cables = app(UnitCables::class);
        $ports = [];
        foreach ($units as $unit) {
            if ($unit->down_since !== null) {
                $ports += $state->isHa() ? UnitCover::portsOf($state, $unit, $cables) : array_fill_keys($cables->ownPorts($unit), true);
            } elseif (($lost = $state->lostTrunks($unit)) !== []) {
                $ports += $cables->farEnds($unit, true, array_merge(...array_values($lost)));
            }
        }
        if ($ports === []) {
            return [];
        }
        $trunkIds = NetworkInterface::whereIntegerInRaw('id', array_keys($ports))->whereNotNull('aggregate_interface_id')->distinct()->pluck('aggregate_interface_id');
        $members = NetworkInterface::whereIntegerInRaw('aggregate_interface_id', $trunkIds)->get()->groupBy('aggregate_interface_id');

        $gone = $fewer = [];
        foreach (NetworkInterface::with('device:id,name')->whereIntegerInRaw('id', $trunkIds)->orderBy('if_index')->get() as $trunk) {
            if (! (new TrunkState($trunk, $members[$trunk->id]))->inUse) {
                continue;
            }
            $total = $members[$trunk->id]->count();
            $left = $members[$trunk->id]->filter(fn (NetworkInterface $m) => ! isset($ports[$m->id]) && $m->oper_status !== 'down')->count();
            $row = ['name' => $trunk->name, 'device' => (string) $trunk->device?->name, 'url' => self::url("/devices/{$trunk->device_id}/ports/{$trunk->id}")];
            if ($left === 0) {
                $gone[] = $row + ['text' => 'is down'];
            } else {
                $fewer[] = $row + ['text' => "is on {$left} of {$total} ports"];
            }
        }
        $all = [...$gone, ...$fewer];
        if (count($all) <= self::LISTED) {
            return $all;
        }
        $more = count($all) - self::LISTED;
        $list = array_slice($all, 0, self::LISTED);
        $list[self::LISTED - 1]['text'] .= ", and {$more} more ".($more === 1 ? 'trunk' : 'trunks');

        return $list;
    }

    /** Made-up data for previews: a firewall pair whose first unit died. */
    public static function sample(bool $recovery, \DateTimeInterface $at): array
    {
        return [
            'kind' => 'change',
            'level' => 'critical',
            'headline' => 'fw-b took over from fw-a',
            'summary' => $recovery ? 'fw-b is active. fw-a is on standby and in sync' : 'fw-b is active. fw-a is not answering',
            'list' => [
                ['name' => 'fw-a', 'role' => $recovery ? 'standby' : null, 'serial' => 'SERIAL-A', 'ok' => $recovery, 'state' => $recovery ? 'Up, in sync' : 'Not answering'],
                ['name' => 'fw-b', 'role' => 'active', 'serial' => 'SERIAL-B', 'ok' => true, 'state' => 'Up'],
            ],
            'failover_at' => $at,
            'included' => $recovery ? [] : [['name' => 'Trk1', 'device' => 'core-sw-01', 'url' => self::url('/devices/0/ports/0'), 'text' => 'is down']],
            'url' => self::url('/devices/0?tab=units'),
        ];
    }

    public static function label(array $units): string
    {
        return match ($units['kind']) {
            'change' => $units['level'] === 'critical' ? 'FAILOVER, NO STANDBY' : 'FAILOVER',
            'standby' => 'STANDBY NOT READY',
            'link' => 'CHASSIS LINK',
            default => 'UNIT DOWN',
        };
    }

    /** "fw-pair (10.0.0.1): fw-b took over from fw-a", or how things are now once it's over. */
    public static function subject(array $units, ?array $device, bool $recovery): string
    {
        $name = $device === null ? '' : $device['name'].($device['ip'] ? " ({$device['ip']})" : '').': ';

        return $name.($recovery ? $units['summary'] : $units['headline']);
    }

    private static function url(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }
}
