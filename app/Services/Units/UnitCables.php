<?php

namespace App\Services\Units;

use App\Models\DeviceUnit;
use App\Models\DeviceUnitPort;
use App\Models\NetworkInterface;
use Illuminate\Support\Facades\DB;

/**
 * The ports in My Mate that a unit's cables end on: the ones on the unit itself where the device
 * lists them (a chassis), and the ones at the other end, from the neighbour history. That keeps what
 * was there, so it still answers once the unit is gone.
 */
class UnitCables
{
    /** A row this much older than its port's newest is about something plugged in before. */
    private const SAME_READING_MINUTES = 10;

    /**
     * The far ends of a unit's cables.
     *
     * @param  list<string>|null  $ports  only these ports of the unit
     * @return array<int, string> interface id on the other device => the unit's port
     */
    public function farEnds(DeviceUnit $unit, bool $ha, ?array $ports = null): array
    {
        $rows = DB::table('neighbor_sightings as s')->whereNotNull('s.interface_id')->where('s.device_id', '!=', $unit->device_id)
            ->when($ha, fn ($q) => $q->whereRaw('lower(s.remote_name) = ?', [strtolower($unit->name)]),
                fn ($q) => $q->where('s.remote_device_id', $unit->device_id))
            ->get(['s.interface_id', 's.remote_ports', 's.last_seen_at']);
        if ($rows->isEmpty()) {
            return [];
        }
        $newest = DB::table('neighbor_sightings')->whereIntegerInRaw('interface_id', $rows->pluck('interface_id')->unique())
            ->groupBy('interface_id')->selectRaw('interface_id, max(last_seen_at) as at')->pluck('at', 'interface_id');
        $mine = array_map(strtolower(...), $ports ?? ($ha ? $unit->ports->pluck('name')->all() : $this->chassisPorts($unit)));

        $out = [];
        foreach ($rows->sortBy('last_seen_at') as $row) {
            if (strtotime((string) $newest[$row->interface_id]) - strtotime((string) $row->last_seen_at) > self::SAME_READING_MINUTES * 60) {
                continue;
            }
            foreach (array_map(strval(...), (array) json_decode((string) $row->remote_ports, true)) as $name) {
                if (in_array(strtolower($name), $mine, true)) {
                    $out[(int) $row->interface_id] = $name;
                    break;
                }
            }
        }

        return $out;
    }

    /** @return list<string> */
    private function chassisPorts(DeviceUnit $unit): array
    {
        return NetworkInterface::where('device_id', $unit->device_id)->where('name', 'like', "{$unit->position}/%")->pluck('name')->all();
    }

    /** @return list<int> the device's own ports on a chassis */
    public function ownPorts(DeviceUnit $unit): array
    {
        return NetworkInterface::where('device_id', $unit->device_id)->where('name', 'like', "{$unit->position}/%")->pluck('id')->all();
    }

    /**
     * The ports joining a device's chassis to each other, on any of them.
     *
     * @return list<int>
     */
    public function linkPorts(int $deviceId): array
    {
        $ifIndexes = DeviceUnitPort::where('is_link', true)->whereIn('device_unit_id', DeviceUnit::where('device_id', $deviceId)->select('id'))->pluck('if_index');

        return NetworkInterface::where('device_id', $deviceId)->whereIn('if_index', $ifIndexes)->pluck('id')->all();
    }
}
