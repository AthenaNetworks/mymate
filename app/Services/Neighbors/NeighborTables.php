<?php

namespace App\Services\Neighbors;

/**
 * The raw neighbour tables, in one shape whether this server read them or a remote agent did:
 *
 *  - `walks`:    column OID => [row index suffix => value], for the OIDs in WALKS
 *  - `scalars`:  OID => value, for the OIDs in SCALARS
 *  - `routeros`: the rows of RouterOS's /ip/neighbor/print, as the API returns them
 *
 * Only standard MIBs (LLDP-MIB) and Cisco's CDP cache are walked, so the agent just reads these
 * OIDs and all the parsing lives here (parse()). An agent sends binary octet strings as
 * "hex:<hex>"; this server's own SNMP client returns them raw. Octets::bytes() takes either.
 *
 * The same walks also carry the bridge forwarding table and the ARP cache (#106), read by fdb()
 * and arp(); for a RouterOS-API device those come as `routeros_fdb` (/interface/bridge/host)
 * and `routeros_arp` (/ip/arp) rows.
 *
 * `errors` says which tables couldn't be read this pass and why (#121), keyed by table: lldp,
 * cdp, fdb, arp, or `read` when nothing could be. A table that failed keeps what was stored for
 * it last time rather than being emptied (RecordMacTables).
 */
final class NeighborTables
{
    public const LLDP_LOC_CHASSIS_ID = '1.0.8802.1.1.2.1.3.2.0';

    public const LLDP_LOC_PORT_ID = '1.0.8802.1.1.2.1.3.7.1.3';

    public const LLDP_LOC_PORT_DESC = '1.0.8802.1.1.2.1.3.7.1.4';

    public const LLDP_REM_CHASSIS_ID = '1.0.8802.1.1.2.1.4.1.1.5';

    public const LLDP_REM_PORT_ID_SUBTYPE = '1.0.8802.1.1.2.1.4.1.1.6';

    public const LLDP_REM_PORT_ID = '1.0.8802.1.1.2.1.4.1.1.7';

    public const LLDP_REM_PORT_DESC = '1.0.8802.1.1.2.1.4.1.1.8';

    public const LLDP_REM_SYS_NAME = '1.0.8802.1.1.2.1.4.1.1.9';

    /** lldpRemManAddrIfSubtype: the value is unimportant, the address is in the row index. */
    public const LLDP_REM_MAN_ADDR = '1.0.8802.1.1.2.1.4.2.1.3';

    public const CDP_ADDRESS_TYPE = '1.3.6.1.4.1.9.9.23.1.2.1.1.3';

    public const CDP_ADDRESS = '1.3.6.1.4.1.9.9.23.1.2.1.1.4';

    public const CDP_DEVICE_ID = '1.3.6.1.4.1.9.9.23.1.2.1.1.6';

    public const CDP_DEVICE_PORT = '1.3.6.1.4.1.9.9.23.1.2.1.1.7';

    /** dot1dBasePortIfIndex: bridge port number => ifIndex. */
    public const BRIDGE_PORT_IFINDEX = '1.3.6.1.2.1.17.1.4.1.2';

    /** dot1qTpFdbPort: index fdbId.mac(6 decimals) => bridge port. */
    public const QBRIDGE_FDB_PORT = '1.3.6.1.2.1.17.7.1.2.2.1.2';

    /** dot1qTpFdbStatus: same index => 3 learned, 4 self, 5 mgmt. */
    public const QBRIDGE_FDB_STATUS = '1.3.6.1.2.1.17.7.1.2.2.1.3';

    /** dot1dTpFdbPort: index mac(6 decimals) => bridge port. For switches without Q-BRIDGE, or a broken one. */
    public const BRIDGE_FDB_PORT = '1.3.6.1.2.1.17.4.3.1.2';

    public const BRIDGE_FDB_STATUS = '1.3.6.1.2.1.17.4.3.1.3';

    /** ipNetToMediaPhysAddress: index ifIndex.a.b.c.d => MAC. */
    public const ARP_PHYS_ADDRESS = '1.3.6.1.2.1.4.22.1.2';

    /** ipNetToMediaType: same index => 1 other, 2 invalid, 3 dynamic, 4 static. */
    public const ARP_TYPE = '1.3.6.1.2.1.4.22.1.4';

    public const WALKS = [
        self::LLDP_LOC_PORT_ID, self::LLDP_LOC_PORT_DESC,
        self::LLDP_REM_CHASSIS_ID, self::LLDP_REM_PORT_ID_SUBTYPE, self::LLDP_REM_PORT_ID,
        self::LLDP_REM_PORT_DESC, self::LLDP_REM_SYS_NAME, self::LLDP_REM_MAN_ADDR,
        self::CDP_ADDRESS_TYPE, self::CDP_ADDRESS, self::CDP_DEVICE_ID, self::CDP_DEVICE_PORT,
        self::BRIDGE_PORT_IFINDEX, self::QBRIDGE_FDB_PORT, self::QBRIDGE_FDB_STATUS,
        self::BRIDGE_FDB_PORT, self::BRIDGE_FDB_STATUS, self::ARP_PHYS_ADDRESS, self::ARP_TYPE,
    ];

    /**
     * The MAC tables, read after the neighbour tables, for placing hosts without LLDP on their
     * switch port (#106). Same rule as the neighbour tables: each group's first column is its key,
     * and an empty key column skips the rest of the group. Each group is [table, columns].
     */
    public const MAC_TABLES = [
        ['fdb', [self::QBRIDGE_FDB_PORT, self::QBRIDGE_FDB_STATUS, self::BRIDGE_PORT_IFINDEX]],
        ['fdb', [self::BRIDGE_FDB_PORT, self::BRIDGE_FDB_STATUS, self::BRIDGE_PORT_IFINDEX]],
        ['arp', [self::ARP_PHYS_ADDRESS, self::ARP_TYPE]],
    ];

    /** sysObjectID.0: what kind of SNMP agent this is. */
    public const SYS_OBJECT_ID = '1.3.6.1.2.1.1.2.0';

    /** net-snmp's own id for Linux. UniFi switches answer with it, except the older Pro models. */
    private const NET_SNMP_LINUX = '1.3.6.1.4.1.8072.3.2.10';

    /**
     * MAC_TABLES in the order to try them on this kind of device: the first bridge table that has
     * anything is the one used. UniFi switches start a walk of the Q-BRIDGE table at the wrong
     * VLAN, so whole VLANs are missing from it with no error, while their plain bridge table is
     * complete. It goes first there, at the cost of not knowing the VLAN.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    public static function macTables(?string $sysObjectId): array
    {
        [$qbridge, $bridge, $arp] = self::MAC_TABLES;

        return ltrim((string) $sysObjectId, '.') === self::NET_SNMP_LINUX ? [$bridge, $qbridge, $arp] : self::MAC_TABLES;
    }

    /** ipNetToMediaType dynamic(3) and static(4): the entries that are really there. */
    private const ARP_KEPT = ['3', '4'];

    /** An agent's reason is cut to this, so one odd device can't fill the column. */
    private const ERROR_MAX = 300;

    /** dot1qTpFdbStatus / dot1dTpFdbStatus learned(3): the only entries that say where a host is. */
    private const FDB_LEARNED = '3';

    public const SCALARS = [self::LLDP_LOC_CHASSIS_ID];

    /** lldpRemPortIdSubtype macAddress(3): the port id is a MAC, no use as a port name. */
    private const PORT_ID_MAC = 3;

    /**
     * @param  array<string, array<string, string>>  $walks
     * @param  array<string, string>  $scalars
     * @param  list<array<string, string>>  $routeros
     * @param  list<array<string, string>>  $routerosFdb
     * @param  list<array<string, string>>  $routerosArp
     * @param  array<string, string>  $errors
     * @param  list<string>  $skipped  tables left for a later pass on purpose (MacReadSchedule)
     */
    public function __construct(
        public readonly array $walks = [],
        public readonly array $scalars = [],
        public readonly array $routeros = [],
        public readonly array $routerosFdb = [],
        public readonly array $routerosArp = [],
        public readonly array $errors = [],
        public readonly array $skipped = [],
    ) {}

    /** True when this table couldn't be read this pass. */
    public function readFailed(string $table): bool
    {
        return isset($this->errors[$table]) || isset($this->errors['read']);
    }

    /** True when this pass says nothing about the table (failed or skipped), so what's stored stays. */
    public function notRead(string $table): bool
    {
        return $this->readFailed($table) || in_array($table, $this->skipped, true);
    }

    /** The errors as one line for the device ("fdb: ...; arp: ..."), null when there were none. */
    public function errorSummary(): ?string
    {
        if ($this->errors === []) {
            return null;
        }

        return implode('; ', array_map(fn (string $t, string $why) => "{$t}: {$why}", array_keys($this->errors), $this->errors));
    }

    /**
     * From an agent's payload (or anything shaped like it). Tolerant: a missing or odd key is
     * just empty (agent/COMPATIBILITY.md).
     *
     * @param  array<string, mixed>  $raw
     */
    public static function fromArray(array $raw): self
    {
        $walks = [];
        foreach ((array) ($raw['walks'] ?? []) as $oid => $rows) {
            if (in_array($oid, self::WALKS, true) && is_array($rows)) {
                $walks[$oid] = array_map('strval', array_filter($rows, 'is_scalar'));
            }
        }
        $scalars = array_map('strval', array_filter(
            array_intersect_key((array) ($raw['scalars'] ?? []), array_flip(self::SCALARS)),
            'is_scalar',
        ));
        $rows = function (string $key) use ($raw): array {
            $out = [];
            foreach ((array) ($raw[$key] ?? []) as $row) {
                if (is_array($row)) {
                    $out[] = array_map('strval', array_filter($row, 'is_scalar'));
                }
            }

            return $out;
        };

        // Agents from before #121 never send errors.
        $errors = [];
        foreach ((array) ($raw['errors'] ?? []) as $table => $why) {
            if (is_string($table) && is_scalar($why) && preg_match('/^[a-z_]{1,20}$/', $table) === 1) {
                $errors[$table] = mb_substr(trim((string) $why), 0, self::ERROR_MAX);
            }
        }

        return new self($walks, $scalars, $rows('routeros'), $rows('routeros_fdb'), $rows('routeros_arp'), $errors);
    }

    /**
     * Where this device has learned each MAC: one entry per MAC and port, the port given as an
     * ifIndex (SNMP) or an interface name (RouterOS). Only learned entries count: the device's own
     * MACs and static entries say nothing about where a host is plugged in.
     *
     * @return list<array{mac: string, if_index: ?int, if_name: ?string, vlan: ?int}>
     */
    public function fdb(): array
    {
        $w = fn (string $oid): array => $this->walks[$oid] ?? [];
        $bridgePorts = $w(self::BRIDGE_PORT_IFINDEX);
        // Bridge port to ifIndex. A switch that doesn't publish the map numbers them the same.
        $ifIndex = fn (string $port): ?int => $bridgePorts === []
            ? (ctype_digit($port) && $port !== '0' ? (int) $port : null)
            : (isset($bridgePorts[$port]) && ctype_digit($bridgePorts[$port]) ? (int) $bridgePorts[$port] : null);

        $out = [];
        // Q-BRIDGE (index fdbId.mac), or the plain bridge table (index mac): only one was read.
        [$ports, $status, $vlanPart] = $w(self::QBRIDGE_FDB_PORT) !== []
            ? [$w(self::QBRIDGE_FDB_PORT), $w(self::QBRIDGE_FDB_STATUS), true]
            : [$w(self::BRIDGE_FDB_PORT), $w(self::BRIDGE_FDB_STATUS), false];
        foreach ($ports as $index => $port) {
            $p = explode('.', (string) $index);
            if (($status[$index] ?? self::FDB_LEARNED) !== self::FDB_LEARNED) {
                continue;
            }
            $vlan = $vlanPart ? (int) array_shift($p) : null;
            // Some switches (Grandstream GWN) put the MAC's length in front of it, as if it were
            // a variable-length string: "1.6.16.255.224.109.2.133" rather than "1.16.255...".
            if (count($p) === 7 && $p[0] === '6') {
                array_shift($p);
            }
            if (count($p) !== 6) {
                continue;
            }
            $mac = self::macFromIndex($p);
            $if = $ifIndex((string) $port);
            if ($mac !== null && $if !== null) {
                $out[] = ['mac' => $mac, 'if_index' => $if, 'if_name' => null, 'vlan' => $vlan ?: null];
            }
        }

        foreach ($this->routerosFdb as $row) {
            // Skip the bridge's own MACs and anything RouterOS hasn't actually learned.
            if (($row['local'] ?? 'false') === 'true' || ($row['invalid'] ?? 'false') === 'true') {
                continue;
            }
            $mac = Octets::mac($row['mac-address'] ?? null);
            $port = trim((string) ($row['on-interface'] ?? $row['interface'] ?? ''));
            if ($mac !== null && $port !== '') {
                $vid = (string) ($row['vid'] ?? '');
                $out[] = ['mac' => $mac, 'if_index' => null, 'if_name' => $port, 'vlan' => ctype_digit($vid) ? (int) $vid : null];
            }
        }

        return $out;
    }

    /**
     * The ARP cache: IPv4 address => MAC, from a router's point of view. Incomplete and failed
     * entries are dropped, and so are invalid(2) and other(1) ones by ipNetToMediaType (#121):
     * RouterOS keeps thousands of invalid entries in the table. Without the type column (an older
     * agent, or a device that doesn't have it) every entry is kept.
     *
     * @return array<string, string>
     */
    public function arp(): array
    {
        $out = [];
        $types = $this->walks[self::ARP_TYPE] ?? [];
        foreach ($this->walks[self::ARP_PHYS_ADDRESS] ?? [] as $index => $value) {
            if (isset($types[$index]) && ! in_array($types[$index], self::ARP_KEPT, true)) {
                continue;
            }
            $p = explode('.', (string) $index);
            $mac = Octets::mac($value);
            if (count($p) === 5 && $mac !== null) {
                $ip = implode('.', array_slice($p, 1));
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                    $out[$ip] = $mac;
                }
            }
        }
        foreach ($this->routerosArp as $row) {
            if (in_array($row['status'] ?? '', ['failed', 'incomplete'], true) || ($row['invalid'] ?? 'false') === 'true') {
                continue;
            }
            $ip = (string) ($row['address'] ?? '');
            $mac = Octets::mac($row['mac-address'] ?? null);
            if ($mac !== null && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $out[$ip] = $mac;
            }
        }

        return $out;
    }

    /** @param  list<string>  $decimals */
    private static function macFromIndex(array $decimals): ?string
    {
        foreach ($decimals as $d) {
            if (! ctype_digit($d) || (int) $d > 255) {
                return null;
            }
        }

        return Octets::mac(implode('', array_map(fn (string $d) => chr((int) $d), $decimals)));
    }

    /** This device's own LLDP chassis id, normalised (a MAC as aa:bb:..), or null. */
    public function localChassisId(): ?string
    {
        return Octets::id($this->scalars[self::LLDP_LOC_CHASSIS_ID] ?? null);
    }

    /** @return list<Neighbor> */
    public function parse(): array
    {
        return [...$this->lldp(), ...$this->cdp(), ...$this->routerOs()];
    }

    /** @return list<Neighbor> */
    private function lldp(): array
    {
        $w = fn (string $oid): array => $this->walks[$oid] ?? [];
        $locId = $w(self::LLDP_LOC_PORT_ID);
        $locDesc = $w(self::LLDP_LOC_PORT_DESC);
        $chassis = $w(self::LLDP_REM_CHASSIS_ID);
        $subtype = $w(self::LLDP_REM_PORT_ID_SUBTYPE);
        $portId = $w(self::LLDP_REM_PORT_ID);
        $portDesc = $w(self::LLDP_REM_PORT_DESC);
        $sysName = $w(self::LLDP_REM_SYS_NAME);

        // Management addresses: index timeMark.localPort.remIndex.addrSubtype.addrLen.addr...,
        // IPv4 (subtype 1, length 4) only.
        $mgmt = [];
        foreach (array_keys($w(self::LLDP_REM_MAN_ADDR)) as $suffix) {
            $p = explode('.', (string) $suffix);
            if (count($p) === 9 && $p[3] === '1' && $p[4] === '4') {
                $mgmt["{$p[0]}.{$p[1]}.{$p[2]}"] ??= "{$p[5]}.{$p[6]}.{$p[7]}.{$p[8]}";
            }
        }

        $out = [];
        // Index of every lldpRemTable column: timeMark.localPortNum.remIndex.
        $rows = array_unique([...array_keys($chassis), ...array_keys($sysName), ...array_keys($portId)]);
        foreach ($rows as $row) {
            $p = explode('.', (string) $row);
            if (count($p) !== 3) {
                continue;
            }
            $localNum = (int) $p[1];
            $remotePorts = [];
            if ((int) ($subtype[$row] ?? 0) !== self::PORT_ID_MAC) {
                $remotePorts[] = Octets::text($portId[$row] ?? null);
            }
            $remotePorts[] = Octets::text($portDesc[$row] ?? null);

            $out[] = new Neighbor(
                protocol: 'lldp',
                localPorts: self::names([Octets::text($locId[(string) $localNum] ?? null), Octets::text($locDesc[(string) $localNum] ?? null)]),
                localPortNum: $localNum,
                remoteChassis: Octets::id($chassis[$row] ?? null),
                remoteName: Octets::text($sysName[$row] ?? null),
                remotePorts: self::names($remotePorts),
                remoteIp: $mgmt[$row] ?? null,
            );
        }

        return $out;
    }

    /** @return list<Neighbor> */
    private function cdp(): array
    {
        $w = fn (string $oid): array => $this->walks[$oid] ?? [];
        $type = $w(self::CDP_ADDRESS_TYPE);
        $addr = $w(self::CDP_ADDRESS);
        $port = $w(self::CDP_DEVICE_PORT);

        $out = [];
        // Index: ifIndex.deviceIndex - the local ifIndex is given outright.
        foreach ($w(self::CDP_DEVICE_ID) as $row => $deviceId) {
            $p = explode('.', (string) $row);
            if (count($p) !== 2) {
                continue;
            }
            $ip = null;
            $bytes = Octets::bytes($addr[$row] ?? null);
            if (($type[$row] ?? '1') === '1' && $bytes !== null && strlen($bytes) === 4) {
                $ip = implode('.', array_map('ord', str_split($bytes)));
            }
            // Cisco puts the serial in brackets after the hostname: "SW1(FOC1234X0YZ)".
            $name = preg_replace('/\(.*\)$/', '', (string) Octets::text($deviceId));

            $out[] = new Neighbor(
                protocol: 'cdp',
                localIfIndex: (int) $p[0],
                remoteName: $name !== '' ? $name : null,
                remotePorts: self::names([Octets::text($port[$row] ?? null)]),
                remoteIp: $ip,
            );
        }

        return $out;
    }

    /** @return list<Neighbor> */
    private function routerOs(): array
    {
        $out = [];
        foreach ($this->routeros as $row) {
            // "ether1,bridge" when heard on a bridge port: the physical port comes first.
            $local = explode(',', (string) ($row['interface'] ?? ''))[0];
            $by = explode(',', (string) ($row['discovered-by'] ?? 'mndp'));
            $ip = (string) ($row['address'] ?? $row['address4'] ?? '');

            $out[] = new Neighbor(
                protocol: in_array('mndp', $by, true) || ! in_array($by[0], ['lldp', 'cdp'], true) ? 'mndp' : $by[0],
                localPorts: self::names([$local]),
                remoteChassis: Octets::id($row['mac-address'] ?? null),
                remoteName: ($row['identity'] ?? '') !== '' ? $row['identity'] : null,
                remotePorts: self::names([$row['interface-name'] ?? null]),
                remoteIp: filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null,
            );
        }

        return $out;
    }

    /**
     * @param  list<?string>  $names
     * @return list<string>
     */
    private static function names(array $names): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (?string $n) => $n === null ? '' : trim($n),
            $names,
        ), fn (string $n) => $n !== '')));
    }
}
