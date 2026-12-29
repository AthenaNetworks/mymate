<?php

namespace App\Services\Units;

use App\Models\Device;
use App\Models\NetworkInterface;
use App\Services\Polling\SnmpDeviceMetricsDriver;
use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpClientException;
use App\Services\Snmp\SnmpCredential;
use App\Support\EngineLog;

/**
 * Reads the units of a device that is several boxes behind one address, over SNMP:
 *
 *  - FortiGate HA (FORTINET-FORTIGATE-MIB). The active unit is the one whose serial answers. Every
 *    unit's own ports are read through the same address by adding its serial to the community,
 *    which SNMP v3 has no equivalent for.
 *  - HP / Aruba VSF (HP-VSF-VC-MIB): the chassis, their roles, and the ports that join them.
 */
class UnitReader
{
    private const TYPES_PORT = [6, 117]; // ethernetCsmacd, gigabitEthernet

    /** hpicfVsfVCMemberState => [state, role]. The ones left out (unused, only provisioned) aren't there. */
    private const VSF_STATES = [
        1 => ['missing', null], 3 => ['up', 'active'], 4 => ['up', 'standby'], 5 => ['up', 'member'],
        6 => ['down', null], 7 => ['starting', null], 8 => ['down', null], 9 => ['down', null],
        10 => ['unknown', null], 11 => ['starting', 'standby'],
    ];

    private const VSF_TOPOLOGIES = [1 => 'chain', 2 => 'ring', 3 => 'mesh', 4 => 'partial mesh'];

    public function __construct(private SnmpClient $snmp) {}

    /** Which kind of units this make of device can have, by its sysObjectID. */
    public function kindFor(Device $device): ?string
    {
        $cred = $this->credential($device);
        if ($cred === null) {
            return null;
        }
        $oid = config('mymate.snmp.oids.sys_object_id');
        try {
            $id = ltrim((string) ($this->values($device, $cred, [$oid])[0] ?? ''), '.');
        } catch (SnmpClientException) {
            return null;
        }
        foreach (config('mymate.units.object_ids') as $prefix => $kind) {
            if (str_starts_with($id.'.', $prefix.'.')) {
                return $kind;
            }
        }

        return null;
    }

    /** @return UnitReading|null null when it couldn't be read, so what's stored should stay */
    public function read(Device $device, string $kind): ?UnitReading
    {
        $cred = $this->credential($device);
        if ($cred === null) {
            return null;
        }
        try {
            return $kind === 'ha' ? $this->fortigate($device, $cred) : $this->vsf($device, $cred);
        } catch (SnmpClientException $e) {
            EngineLog::debug('units: read failed', ['device_id' => $device->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** The serial of the HA unit answering right now; null when it can't be told. */
    public function answering(Device $device): ?string
    {
        $cred = $this->credential($device);
        try {
            $serial = $cred === null ? null : $this->values($device, $cred, [config('mymate.units.fortigate.serial')])[0];
        } catch (SnmpClientException) {
            return null;
        }

        return $serial !== null && trim($serial) !== '' ? trim($serial) : null;
    }

    private function fortigate(Device $device, SnmpCredential $cred): ?UnitReading
    {
        $oids = config('mymate.units.fortigate');
        [$mode, $serial] = $this->values($device, $cred, [$oids['mode'], $oids['serial']]);
        if ($mode === null || $serial === null) {
            return null;
        }
        if ((int) $mode === 1) {
            return new UnitReading('ha'); // standalone
        }

        $rows = self::table($this->snmp->walk((string) $device->mgmt_ip, $cred, $oids['units']));
        $units = [];
        foreach ($rows[2] ?? [] as $n => $key) {
            $key = trim($key);
            if ($key === '') {
                continue;
            }
            $active = $key === trim($serial);
            $own = $this->ownPorts($device, $cred, $key);
            $units[] = new UnitRow(
                key: $key,
                position: (int) $n,
                name: trim($rows[11][$n] ?? '') ?: "Unit {$n}",
                serial: $key,
                role: $active ? 'active' : ((int) $mode === 2 ? 'member' : 'standby'),
                synced: isset($rows[12][$n]) ? (int) $rows[12][$n] === 1 : null,
                uptime: $own['uptime'],
                ports: $own['ports'],
            );
        }
        // The unit that answered is always in its own table, or this isn't a reading to go by.
        if (! in_array('active', array_column($units, 'role'), true)) {
            return null;
        }

        return new UnitReading('ha', (int) $mode === 2 ? 'active-active' : 'active-passive', $units, trim($serial));
    }

    /**
     * A unit's own ports, asked for by name. Not being able to says nothing about the unit: only the
     * cluster's list does.
     *
     * @return array{uptime: ?int, ports: array<int, array{name: string, up: bool, link: bool}>|null}
     */
    private function ownPorts(Device $device, SnmpCredential $cred, string $serial): array
    {
        $none = ['uptime' => null, 'ports' => null];
        if ($cred->version === '3') {
            return $none;
        }
        $own = new SnmpCredential(version: $cred->version, community: "{$cred->community}-{$serial}");
        $oids = config('mymate.snmp.oids');
        $host = (string) $device->mgmt_ip;
        try {
            [$answers, $ticks] = $this->values($device, $own, [config('mymate.units.fortigate.serial'), $oids['sys_uptime']]);
            if (trim((string) $answers) !== $serial) {
                return $none;
            }
            $names = $this->snmp->walk($host, $own, $oids['if_name']);
            $types = $this->snmp->walk($host, $own, $oids['if_type']);
            $status = $this->snmp->walk($host, $own, $oids['if_oper_status']);
        } catch (SnmpClientException) {
            return $none;
        }
        $ports = [];
        foreach ($status as $ifIndex => $up) {
            if (isset($names[$ifIndex]) && in_array((int) ($types[$ifIndex] ?? 0), self::TYPES_PORT, true)) {
                $ports[(int) $ifIndex] = ['name' => $names[$ifIndex], 'up' => (int) $up === 1, 'link' => false];
            }
        }
        $ticks = SnmpDeviceMetricsDriver::timeticks($ticks);

        return ['uptime' => $ticks === null ? null : intdiv($ticks, 100), 'ports' => $ports === [] ? null : $ports];
    }

    private function vsf(Device $device, SnmpCredential $cred): ?UnitReading
    {
        $oids = config('mymate.units.vsf');
        $host = (string) $device->mgmt_ip;
        $members = self::table($this->snmp->walk($host, $cred, $oids['members']));
        if (($members[9] ?? []) === []) {
            return $device->units_kind === null ? new UnitReading('chassis') : null;
        }
        [$topology] = $this->values($device, $cred, [$oids['topology']]);
        $ports = $this->vsfPorts($device, $this->snmp->walk($host, $cred, $oids['port_status']));

        $units = [];
        $active = null;
        foreach ($members[9] as $n => $state) {
            [$state, $role] = self::VSF_STATES[(int) $state] ?? [null, null];
            if ($state === null) {
                continue;
            }
            if ($role === 'active') {
                $active = (string) $n;
            }
            $uptime = SnmpDeviceMetricsDriver::timeticks($members[11][$n] ?? null);
            $units[] = new UnitRow(
                key: (string) $n,
                position: (int) $n,
                name: "Chassis {$n}",
                serial: trim($members[14][$n] ?? '') ?: null,
                model: trim($members[10][$n] ?? '') ?: null,
                role: $role,
                state: $state,
                uptime: $state === 'up' && $uptime !== null ? intdiv($uptime, 100) : null,
                ports: $ports[(int) $n] ?? null,
            );
        }

        return new UnitReading('chassis', self::VSF_TOPOLOGIES[(int) $topology] ?? null, $units, $active);
    }

    /**
     * The ports joining the chassis, by the chassis they're on.
     *
     * @param  array<int|string, string>  $status  ifIndex => 1 when connected
     * @return array<int, array<int, array{name: string, up: bool, link: bool}>>
     */
    private function vsfPorts(Device $device, array $status): array
    {
        $names = NetworkInterface::where('device_id', $device->id)->whereIn('if_index', array_keys($status))->pluck('name', 'if_index');
        $out = [];
        foreach ($status as $ifIndex => $s) {
            $chassis = self::chassisOf((string) $names->get($ifIndex));
            if ($chassis !== null) {
                $out[$chassis][(int) $ifIndex] = ['name' => $names[$ifIndex], 'up' => (int) $s === 1, 'link' => true];
            }
        }

        return $out;
    }

    /** The chassis a port is on, from its name: 2/B7 is on chassis 2. */
    public static function chassisOf(string $port): ?int
    {
        return preg_match('/^(\d+)\//', $port, $m) === 1 ? (int) $m[1] : null;
    }

    private function credential(Device $device): ?SnmpCredential
    {
        $device->loadMissing('credential');
        $cred = SnmpCredential::fromCredential($device->credential);

        return $cred->isUsable() ? $cred : null;
    }

    /**
     * @param  list<string>  $oids
     * @return list<string|null> in the order asked
     */
    private function values(Device $device, SnmpCredential $cred, array $oids): array
    {
        $found = [];
        foreach ($this->snmp->get((string) $device->mgmt_ip, $cred, $oids) as $oid => $value) {
            $found[ltrim((string) $oid, '.')] = $value;
        }

        return array_map(fn (string $oid) => $found[ltrim($oid, '.')] ?? null, $oids);
    }

    /**
     * @param  array<int|string, string>  $entry  a table's entry walked as a whole, "column.row" => value
     * @return array<int, array<int, string>> column => row => value
     */
    private static function table(array $entry): array
    {
        $out = [];
        foreach ($entry as $index => $value) {
            [$col, $row] = array_pad(explode('.', (string) $index, 2), 2, '0');
            if (ctype_digit($row)) {
                $out[(int) $col][(int) $row] = $value;
            }
        }

        return $out;
    }
}
