<?php

namespace App\Services\Trunks;

use App\Models\Device;
use App\Services\Neighbors\NeighborTables;
use App\Services\Neighbors\Octets;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsClientException;
use App\Services\RouterOs\RouterOsConnection;
use App\Services\RouterOs\RouterOsTarget;
use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpClientException;
use App\Services\Snmp\SnmpCredential;
use App\Support\EngineLog;

/**
 * Reads which ports belong to which trunk (LACP group, bond, LAG). Sources, best first:
 *
 *  1. RouterOS API, `/interface/bonding/print`, when the device has a RouterOS login (as its poll
 *     credential or beside it). Lists every slave, down ones included, and it's the only source of MLAG.
 *  2. ifStackTable, on trunks found by ifType. HP/Aruba and FortiGate keep down members in it.
 *  3. IEEE8023-LAG-MIB, port => the trunk it's attached to. A port that's down may be detached.
 *  4. The device's own LLDP port descriptions, which RouterOS writes as a path
 *     ("bridge/bond1/sfp-sfpplus1"). It fills none of the tables above over SNMP, and a port
 *     that's down drops out of this one.
 *
 * 3 and 4 can miss a member that's down, so those trunks are marked incomplete.
 */
class TrunkReader
{
    private const TYPE_LAG = 161;          // ieee8023adLag

    private const TYPE_MULTIPLEXOR = 54;   // propMultiplexor: static trunks on some switches

    private const TYPES_PORT = [6, 117];   // ethernetCsmacd, gigabitEthernet

    public function __construct(private SnmpClient $snmp, private RouterOsClient $routerOs) {}

    /**
     * @param  array<int, string>  $names  ifIndex => port name, from the discovery just done
     * @return TrunkTable|null null when nothing could be read, so what's stored should stay
     */
    public function read(Device $device, array $names): ?TrunkTable
    {
        $target = RouterOsTarget::forConfig($device);
        if ($target !== null) {
            try {
                return $this->fromRouterOs($target, $names);
            } catch (\Throwable $e) {
                EngineLog::debug('trunks: RouterOS read failed', ['device_id' => $device->id, 'error' => $e->getMessage()]);
            }
        }

        $device->loadMissing('credential');
        $cred = SnmpCredential::fromCredential($device->credential);
        if (! $cred->isUsable()) {
            return null;
        }

        try {
            return $this->fromSnmp((string) $device->mgmt_ip, $cred, $names);
        } catch (SnmpClientException $e) {
            EngineLog::debug('trunks: SNMP read failed', ['device_id' => $device->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /** @param array<int, string> $names */
    private function fromRouterOs(RouterOsTarget $target, array $names): TrunkTable
    {
        $conn = $this->routerOs->open($target);
        try {
            $rows = $conn->query('/interface/bonding/print');
            $peers = $this->mlagPeerPorts($conn, $names);
        } finally {
            $conn->close();
        }

        $byName = array_flip($names);
        $members = $complete = $mlag = [];
        foreach ($rows as $row) {
            $trunk = $byName[$row['name'] ?? ''] ?? null;
            if ($trunk === null) {
                continue;
            }
            $slaves = array_map('trim', explode(',', (string) ($row['slaves'] ?? '')));
            $members[$trunk] = array_values(array_filter(
                array_map(static fn (string $name): ?int => $byName[$name] ?? null, $slaves),
                static fn (?int $port): bool => $port !== null,
            ));
            $complete[$trunk] = true;
            if (ctype_digit((string) ($row['mlag-id'] ?? ''))) {
                $mlag[$trunk] = (int) $row['mlag-id'];
            }
        }

        return new TrunkTable($members, $complete, mlagIds: $mlag, mlagPeerPorts: $peers);
    }

    /**
     * The ports that lead to the other switch of an MLAG pair: a setting of the bridge.
     *
     * @param  array<int, string>  $names
     * @return list<int>|null null when the bridges can't be read, which mustn't cost the trunks
     */
    private function mlagPeerPorts(RouterOsConnection $conn, array $names): ?array
    {
        try {
            $rows = $conn->query('/interface/bridge/print');
        } catch (RouterOsClientException) {
            return null;
        }
        $byName = array_flip($names);
        $ports = [];
        foreach ($rows as $row) {
            if (isset($row['message']) && ! isset($row['name'])) {
                return null; // refused: RouterOS answers with a message, not an error
            }
            $port = $byName[$row['mlag-peer-port'] ?? ''] ?? null;
            if ($port !== null) {
                $ports[] = $port;
            }
        }

        return $ports;
    }

    /** @param array<int, string> $names */
    private function fromSnmp(string $host, SnmpCredential $cred, array $names): ?TrunkTable
    {
        $oids = config('mymate.snmp.oids');

        $types = array_map('intval', array_intersect_key($this->snmp->walk($host, $cred, $oids['if_type']), $names));
        if ($types === []) {
            return null;
        }
        $lags = array_keys($types, self::TYPE_LAG, true);
        $maybe = array_keys($types, self::TYPE_MULTIPLEXOR, true);
        if ($lags === [] && $maybe === []) {
            return new TrunkTable;
        }

        $members = array_fill_keys($lags, []);
        $complete = array_fill_keys($lags, false);

        // Row index is higher.lower: the trunk sits on top of its ports.
        foreach (array_keys($this->snmp->walk($host, $cred, $oids['if_stack_status'])) as $index) {
            [$upper, $lower] = array_map('intval', array_pad(explode('.', (string) $index), 2, '0'));
            $known = isset($members[$upper]) || in_array($upper, $maybe, true);
            if ($known && in_array($types[$lower] ?? 0, self::TYPES_PORT, true)) {
                $members[$upper][] = $lower;
                $complete[$upper] = true;
            }
        }

        if ($this->hasEmpty($members)) {
            foreach ($this->snmp->walk($host, $cred, $oids['lag_port_attached']) as $port => $trunk) {
                $trunk = (int) $trunk;
                if (isset($members[$trunk]) && ! $complete[$trunk] && isset($names[$port]) && (int) $port !== $trunk) {
                    $members[$trunk][] = (int) $port;
                }
            }
        }

        $loose = [];
        if ($this->hasEmpty($members)) {
            $byName = array_flip($names);
            foreach ($this->snmp->walk($host, $cred, NeighborTables::LLDP_LOC_PORT_DESC) as $desc) {
                $desc = trim(Octets::utf8((string) $desc));
                [$trunk, $port] = $this->fromPath($desc, $members, $names, $byName);
                if ($trunk !== null && ! $complete[$trunk]) {
                    $members[$trunk][] = $port;
                } elseif ($trunk === null && $port !== null) {
                    $loose[] = $port;
                }
            }
        }

        return new TrunkTable(
            array_map(static fn (array $ports): array => array_values(array_unique($ports)), $members),
            $complete,
            $loose,
        );
    }

    /** @param array<int, list<int>> $members */
    private function hasEmpty(array $members): bool
    {
        return in_array([], $members, true);
    }

    /**
     * "bridge/bond1/sfp-sfpplus1" => [bond1, sfp-sfpplus1]; "bridge/ether5" => [null, ether5], a port
     * in no trunk. Only a path says that: a bare "ether5" is what a device writes when it doesn't
     * tell. Port names may hold a slash themselves, so names are matched whole, not split.
     *
     * @param  array<int, list<int>>  $members
     * @param  array<int, string>  $names
     * @param  array<string, int>  $byName
     * @return array{0: ?int, 1: ?int}
     */
    private function fromPath(string $desc, array $members, array $names, array $byName): array
    {
        if (isset($byName[$desc])) {
            return [null, null];
        }
        foreach (array_keys($members) as $trunk) {
            $at = strpos('/'.$desc, '/'.$names[$trunk].'/');
            if ($at !== false) {
                $port = $byName[substr($desc, $at + strlen($names[$trunk]) + 1)] ?? null;

                return $port === null ? [null, null] : [$trunk, $port];
            }
        }
        for ($at = strpos($desc, '/'); $at !== false; $at = strpos($desc, '/', $at + 1)) {
            $parent = $byName[substr($desc, 0, $at)] ?? null;
            $port = $byName[substr($desc, $at + 1)] ?? null;
            if ($parent !== null && $port !== null) {
                return [null, $port];
            }
        }

        return [null, null];
    }
}
