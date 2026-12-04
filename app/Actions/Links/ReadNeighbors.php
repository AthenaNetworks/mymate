<?php

namespace App\Actions\Links;

use App\Enums\PollMethod;
use App\Models\Device;
use App\Services\Neighbors\NeighborTables;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsTarget;
use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpCredential;
use Throwable;

/**
 * Read a centrally polled device's neighbour tables (GitHub #85): LLDP-MIB and the CDP cache over
 * SNMP, or /ip/neighbor over the RouterOS API. Plus its MAC tables (#106): the bridge forwarding
 * table and the ARP cache. Best-effort like the other discovery reads: a
 * device without LLDP, or one that times out, gives empty tables, never an exception. Agent-polled
 * devices are read by their agent instead (DiscoverInterfacesJob hands them over).
 */
class ReadNeighbors
{
    /** LLDP, then the CDP cache. Each table's key column comes first. */
    private const NEIGHBOR_TABLES = [
        [NeighborTables::LLDP_REM_CHASSIS_ID, NeighborTables::LLDP_REM_SYS_NAME, NeighborTables::LLDP_REM_PORT_ID,
            NeighborTables::LLDP_REM_PORT_ID_SUBTYPE, NeighborTables::LLDP_REM_PORT_DESC, NeighborTables::LLDP_REM_MAN_ADDR,
            NeighborTables::LLDP_LOC_PORT_ID, NeighborTables::LLDP_LOC_PORT_DESC],
        [NeighborTables::CDP_DEVICE_ID, NeighborTables::CDP_DEVICE_PORT, NeighborTables::CDP_ADDRESS_TYPE, NeighborTables::CDP_ADDRESS],
    ];

    public function __construct(
        private SnmpClient $snmp,
        private RouterOsClient $routerOs,
    ) {}

    public function __invoke(Device $device): NeighborTables
    {
        $device->loadMissing('credential');
        if ($device->mgmt_ip === null || $device->credential === null) {
            return new NeighborTables;
        }

        try {
            return match ($device->poll_method) {
                PollMethod::Snmp => $this->fromSnmp($device),
                PollMethod::RouterOs => $this->fromRouterOs($device),
                PollMethod::None => new NeighborTables,
            };
        } catch (Throwable) {
            return new NeighborTables;
        }
    }

    private function fromSnmp(Device $device): NeighborTables
    {
        $cred = SnmpCredential::fromCredential($device->credential);
        $walks = [];
        // Each table's key column first: no LLDP or CDP neighbours means the rest of that table
        // isn't worth asking for, which keeps this cheap on the many devices without either. The
        // MAC tables follow (#106); the plain bridge table only when there's no Q-BRIDGE one. A
        // walk that throws is a transport failure (the device went quiet), so stop there.
        try {
            foreach ([...self::NEIGHBOR_TABLES, ...NeighborTables::MAC_TABLES] as $columns) {
                if ($columns[0] === NeighborTables::BRIDGE_FDB_PORT && isset($walks[NeighborTables::QBRIDGE_FDB_PORT])) {
                    continue;
                }
                foreach ($columns as $i => $oid) {
                    if (isset($walks[$oid])) {
                        continue; // dot1dBasePortIfIndex is in both bridge groups
                    }
                    $rows = $this->snmp->walk($device->mgmt_ip, $cred, $oid);
                    if ($rows === [] && $i === 0) {
                        break;
                    }
                    if ($rows !== []) {
                        $walks[$oid] = array_map('strval', $rows);
                    }
                }
            }
        } catch (Throwable) {
            return new NeighborTables($walks);
        }
        $scalars = [];
        try {
            // ext-snmp answers a get with numeric OIDs led by a dot (".1.0.8802..."), so the keys
            // are brought back to the form NeighborTables looks them up by. Without this the
            // device's own chassis id was never found, and chassis matching never worked (#106).
            foreach ($this->snmp->get($device->mgmt_ip, $cred, NeighborTables::SCALARS) as $oid => $value) {
                $scalars[ltrim((string) $oid, '.')] = (string) $value;
            }
        } catch (Throwable) {
            $scalars = [];
        }

        return new NeighborTables($walks, $scalars);
    }

    private function fromRouterOs(Device $device): NeighborTables
    {
        $c = $device->credential;
        if ($c->type !== PollMethod::RouterOs->value || ! $c->username) {
            return new NeighborTables;
        }
        $port = $c->api_port ?: 8728;
        $conn = $this->routerOs->open(new RouterOsTarget(
            host: $device->mgmt_ip,
            port: $port,
            username: (string) $c->username,
            password: (string) $c->password,
            timeout: max(1, (int) config('mymate.routeros.timeout', 3)),
            ssl: $port === 8729,
        ));
        try {
            $rows = $conn->query('/ip/neighbor/print');
            // The bridge hosts and ARP table place hosts without LLDP (#106). Best-effort: a
            // router without a bridge, or a user without the right policy, just gives nothing.
            $extra = [];
            foreach (['fdb' => '/interface/bridge/host/print', 'arp' => '/ip/arp/print'] as $key => $cmd) {
                try {
                    $extra[$key] = array_values(array_filter($conn->query($cmd), 'is_array'));
                } catch (Throwable) {
                    $extra[$key] = [];
                }
            }
        } finally {
            $conn->close();
        }

        return new NeighborTables(
            routeros: array_values(array_filter($rows, 'is_array')),
            routerosFdb: $extra['fdb'],
            routerosArp: $extra['arp'],
        );
    }
}
