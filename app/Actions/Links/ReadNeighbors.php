<?php

namespace App\Actions\Links;

use App\Enums\PollMethod;
use App\Models\Device;
use App\Services\Neighbors\MacReadSchedule;
use App\Services\Neighbors\NeighborTables;
use App\Services\RouterOs\RouterOsClient;
use App\Services\RouterOs\RouterOsTarget;
use App\Services\Snmp\SnmpClient;
use App\Services\Snmp\SnmpCredential;
use Throwable;

/**
 * Read a centrally polled device's neighbour tables (GitHub #85): LLDP-MIB and the CDP cache over
 * SNMP, or /ip/neighbor over the RouterOS API. Plus its MAC tables (#106): the bridge forwarding
 * table and the ARP cache. Never throws: a table that can't be read is left out and the reason
 * goes in the result's `errors` (#121), which RecordNeighbors keeps on the device. Agent-polled
 * devices are read by their agent instead (DiscoverInterfacesJob hands them over).
 */
class ReadNeighbors
{
    /** LLDP, then the CDP cache. Each table's key column comes first. Same shape as MAC_TABLES. */
    private const NEIGHBOR_TABLES = [
        ['lldp', [NeighborTables::LLDP_REM_CHASSIS_ID, NeighborTables::LLDP_REM_SYS_NAME, NeighborTables::LLDP_REM_PORT_ID,
            NeighborTables::LLDP_REM_PORT_ID_SUBTYPE, NeighborTables::LLDP_REM_PORT_DESC, NeighborTables::LLDP_REM_MAN_ADDR,
            NeighborTables::LLDP_LOC_PORT_ID, NeighborTables::LLDP_LOC_PORT_DESC]],
        ['cdp', [NeighborTables::CDP_DEVICE_ID, NeighborTables::CDP_DEVICE_PORT, NeighborTables::CDP_ADDRESS_TYPE, NeighborTables::CDP_ADDRESS]],
    ];

    /** sysUpTime.0: asked after a failed walk, to tell a slow table from a device that's gone. */
    private const SYS_UPTIME = '1.3.6.1.2.1.1.3.0';

    public function __construct(
        private SnmpClient $snmp,
        private RouterOsClient $routerOs,
        private MacReadSchedule $schedule,
    ) {}

    /** @param bool $scheduled a routine pass, which leaves out the MAC tables of a slow device until they're due */
    public function __invoke(Device $device, bool $scheduled = false): NeighborTables
    {
        $device->loadMissing('credential');
        if ($device->mgmt_ip === null || $device->credential === null) {
            return new NeighborTables;
        }

        try {
            return match ($device->poll_method) {
                PollMethod::Snmp => $this->fromSnmp($device, $scheduled),
                PollMethod::RouterOs => $this->fromRouterOs($device),
                PollMethod::None => new NeighborTables,
            };
        } catch (Throwable $e) {
            return new NeighborTables(errors: ['read' => $e->getMessage()]);
        }
    }

    private function fromSnmp(Device $device, bool $scheduled): NeighborTables
    {
        $cred = SnmpCredential::fromCredential($device->credential);
        $ip = (string) $device->mgmt_ip;
        $macTimeoutUs = max(1, (int) config('mymate.neighbors.mac_timeout', 15)) * 1_000_000;
        $macRetries = max(0, (int) config('mymate.neighbors.mac_retries', 1));
        $deadline = now()->addSeconds(max(1, (int) config('mymate.neighbors.budget', 45)));

        $walks = [];
        $errors = [];
        $gone = false;
        // Each table's key column first: no LLDP or CDP neighbours means the rest of that table
        // isn't worth asking for, which keeps this cheap on the many devices without either. The
        // MAC tables follow (#106) with their longer timeout; the second bridge table only when
        // the first has nothing. A walk that throws loses only its own table (#121); the rest
        // are still read unless the device has stopped answering altogether, so a dead device
        // costs one timeout, not one per table.
        $macTables = ! $scheduled || $this->schedule->due($device->id);
        $macSeconds = 0.0;
        $groups = function () use ($ip, $cred, $macTables, &$gone): \Generator {
            foreach (self::NEIGHBOR_TABLES as $g) {
                yield [...$g, false];
            }
            if (! $macTables) {
                return;
            }
            foreach (NeighborTables::macTables($gone ? null : $this->sysObjectId($ip, $cred)) as $g) {
                yield [...$g, true];
            }
        };
        foreach ($groups() as [$table, $columns, $slow]) {
            if ($table === 'fdb' && (isset($errors['fdb'])
                || isset($walks[NeighborTables::QBRIDGE_FDB_PORT]) || isset($walks[NeighborTables::BRIDGE_FDB_PORT]))) {
                continue;
            }
            if ($gone) {
                $errors[$table] ??= 'not read, the device stopped answering';

                continue;
            }
            if (now()->greaterThanOrEqualTo($deadline)) {
                $errors[$table] ??= 'not read, out of time for this pass';

                continue;
            }
            $read = [];
            $started = now();
            try {
                foreach ($columns as $i => $oid) {
                    if (isset($walks[$oid])) {
                        continue; // dot1dBasePortIfIndex is in both bridge groups
                    }
                    $rows = $slow
                        ? $this->snmp->walk($ip, $cred, $oid, $macTimeoutUs, $macRetries)
                        : $this->snmp->walk($ip, $cred, $oid);
                    if ($rows === [] && $i === 0) {
                        break;
                    }
                    if ($rows !== []) {
                        $read[$oid] = array_map('strval', $rows);
                    }
                }
                $walks += $read;
            } catch (Throwable $e) {
                // A half-read table is dropped whole: an FDB without its status column would
                // count the switch's own MACs as learned ones.
                $errors[$table] = $e->getMessage();
                $gone = ! $this->answers($ip, $cred);
            }
            if ($slow) {
                $macSeconds += $started->diffInMilliseconds(now(), true) / 1000;
            }
        }
        if ($macTables) {
            isset($errors['fdb']) || isset($errors['arp'])
                ? $this->schedule->clear($device->id)
                : $this->schedule->completed($device->id, $macSeconds);
        }

        $scalars = [];
        if (! $gone) {
            try {
                // ext-snmp answers a get with numeric OIDs led by a dot (".1.0.8802..."), so the
                // keys are brought back to the form NeighborTables looks them up by. Without this
                // the device's own chassis id was never found, and chassis matching never worked
                // (#106).
                foreach ($this->snmp->get($ip, $cred, NeighborTables::SCALARS) as $oid => $value) {
                    $scalars[ltrim((string) $oid, '.')] = (string) $value;
                }
            } catch (Throwable) {
                $scalars = [];
            }
        }

        return new NeighborTables($walks, $scalars, errors: $errors, skipped: $macTables ? [] : ['fdb', 'arp']);
    }

    /** The kind of SNMP agent this is, null when it doesn't say: the usual table order is used then. */
    private function sysObjectId(string $ip, SnmpCredential $cred): ?string
    {
        try {
            // The only OID asked for, so the value is the answer whatever form its key is in.
            return array_values($this->snmp->get($ip, $cred, [NeighborTables::SYS_OBJECT_ID]))[0] ?? null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Whether the device still answers a quick get, after a walk failed. */
    private function answers(string $ip, SnmpCredential $cred): bool
    {
        try {
            $this->snmp->get($ip, $cred, [self::SYS_UPTIME]);

            return true;
        } catch (Throwable) {
            return false;
        }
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
            $errors = [];
            foreach (['fdb' => '/interface/bridge/host/print', 'arp' => '/ip/arp/print'] as $key => $cmd) {
                try {
                    $extra[$key] = array_values(array_filter($conn->query($cmd), 'is_array'));
                } catch (Throwable $e) {
                    $extra[$key] = [];
                    $errors[$key] = $e->getMessage();
                }
            }
        } finally {
            $conn->close();
        }

        return new NeighborTables(
            routeros: array_values(array_filter($rows, 'is_array')),
            routerosFdb: $extra['fdb'],
            routerosArp: $extra['arp'],
            errors: $errors,
        );
    }
}
