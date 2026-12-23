package poll

import (
	"encoding/hex"
	"strconv"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/AthenaNetworks/mymate/agent/internal/proto"
	"github.com/gosnmp/gosnmp"
)

// LLDP-MIB and the CDP cache, for link suggestions (#85). The server keeps the same list in
// App\Services\Neighbors\NeighborTables and does all the parsing; this file only reads them.
// Each table's first column is its key: when it's empty the rest of that table is skipped, which
// keeps a discovery pass cheap on the many devices with no LLDP or CDP. Only these columns are
// walked, never the whole LLDP-MIB (its lldpXdot1 extension is huge on Comware).
type neighborTable struct {
	name    string // the key a failure is reported under: lldp, cdp, fdb or arp
	slow    bool   // walked with the longer MAC table timeout
	columns []string
}

var neighborTables = []neighborTable{
	{name: "lldp", columns: []string{
		"1.0.8802.1.1.2.1.4.1.1.5", // lldpRemChassisId
		"1.0.8802.1.1.2.1.4.1.1.9", // lldpRemSysName
		"1.0.8802.1.1.2.1.4.1.1.7", // lldpRemPortId
		"1.0.8802.1.1.2.1.4.1.1.6", // lldpRemPortIdSubtype
		"1.0.8802.1.1.2.1.4.1.1.8", // lldpRemPortDesc
		"1.0.8802.1.1.2.1.4.2.1.3", // lldpRemManAddrIfSubtype (the address is in the index)
		"1.0.8802.1.1.2.1.3.7.1.3", // lldpLocPortId
		"1.0.8802.1.1.2.1.3.7.1.4", // lldpLocPortDesc
	}},
	{name: "cdp", columns: []string{
		"1.3.6.1.4.1.9.9.23.1.2.1.1.6", // cdpCacheDeviceId
		"1.3.6.1.4.1.9.9.23.1.2.1.1.7", // cdpCacheDevicePort
		"1.3.6.1.4.1.9.9.23.1.2.1.1.3", // cdpCacheAddressType
		"1.3.6.1.4.1.9.9.23.1.2.1.1.4", // cdpCacheAddress
	}},
	// The MAC tables (#106), for placing hosts without LLDP on their switch port. An older
	// server drops OIDs it doesn't know, so sending these is harmless there.
	{name: "fdb", slow: true, columns: []string{
		oidQBridgeFdbPort,            // dot1qTpFdbPort
		"1.3.6.1.2.1.17.7.1.2.2.1.3", // dot1qTpFdbStatus
		oidBridgePortIfIndex,         // dot1dBasePortIfIndex
	}},
	{name: "fdb", slow: true, columns: []string{
		oidBridgeFdbPort,         // dot1dTpFdbPort, when there's no Q-BRIDGE table or a broken one
		"1.3.6.1.2.1.17.4.3.1.3", // dot1dTpFdbStatus
		oidBridgePortIfIndex,
	}},
	{name: "arp", slow: true, columns: []string{
		"1.3.6.1.2.1.4.22.1.2", // ipNetToMediaPhysAddress
		"1.3.6.1.2.1.4.22.1.4", // ipNetToMediaType, so the server can drop invalid entries (#121)
	}},
}

const (
	oidQBridgeFdbPort    = "1.3.6.1.2.1.17.7.1.2.2.1.2"
	oidBridgeFdbPort     = "1.3.6.1.2.1.17.4.3.1.2"
	oidBridgePortIfIndex = "1.3.6.1.2.1.17.1.4.1.2"
)

// UniFi switches (except the older Pro models) say they're net-snmp on Linux. A walk of their
// Q-BRIDGE table starts at the wrong VLAN, so whole VLANs are missing from it with no error, while
// the plain bridge table is complete. The server has the same rule in NeighborTables::macTables().
const (
	oidSysObjectID = "1.3.6.1.2.1.1.2.0"
	netSnmpLinux   = "1.3.6.1.4.1.8072.3.2.10"
)

// plainBridgeFirst: whether to try this device's plain bridge table before the Q-BRIDGE one.
func plainBridgeFirst(get func([]string) (*gosnmp.SnmpPacket, error)) bool {
	res, err := get([]string{oidSysObjectID})
	if err != nil || res == nil || len(res.Variables) == 0 {
		return false
	}
	id, _ := res.Variables[0].Value.(string)
	return strings.TrimPrefix(id, ".") == netSnmpLinux
}

// The MAC table walks get a longer timeout than polling (#121): a MikroTik CCR2004 or RB5009
// takes about 9s to start answering its bridge table, and the 2s one gave up every time. Same
// defaults as the server's mymate.neighbors settings.
const (
	macWalkTimeout = 15 * time.Second
	macWalkRetries = 1
)

// neighborBudget: no new walk starts once a device's read has taken this long, so one slow
// device holds up its discovery pass by at most this plus one failed slow walk.
var neighborBudget = 45 * time.Second

// clock is swapped in tests.
var clock = time.Now

// maxTableRows caps one walked column. A core switch's forwarding table can run to tens of
// thousands of MACs; past this the group is left out rather than sent half-read.
const maxTableRows = 32768

// lldpLocChassisId: the device's own chassis id, so others' neighbour entries can be matched to it.
const oidLldpLocChassisID = "1.0.8802.1.1.2.1.3.2.0"

// walkNeighbors reads the neighbour tables. Nil when the device has neither LLDP nor CDP, no
// chassis id and nothing failed.
func walkNeighbors(g *gosnmp.GoSNMP) *proto.NeighborTables {
	slow := func(oid string) ([]gosnmp.SnmpPDU, error) {
		timeout, retries := g.Timeout, g.Retries
		g.Timeout, g.Retries = macWalkTimeout, macWalkRetries
		defer func() { g.Timeout, g.Retries = timeout, retries }()
		return g.WalkAll(oid)
	}
	return readNeighbors(g.Get, g.WalkAll, slow)
}

// readNeighbors walks each table in turn. A walk that fails loses only its own table, reported in
// Errors (#121); the rest are still read unless the device has stopped answering altogether, so
// a dead device costs one timeout rather than one per table. An older server ignores Errors.
func readNeighbors(get func([]string) (*gosnmp.SnmpPacket, error), walkAll, slowWalkAll func(string) ([]gosnmp.SnmpPDU, error)) *proto.NeighborTables {
	nt := &proto.NeighborTables{Walks: map[string]map[string]string{}, Scalars: map[string]string{}}
	errs := map[string]string{}
	deadline := clock().Add(neighborBudget)
	gone := false
	tables := append([]neighborTable(nil), neighborTables...)
	for i := range tables {
		// Asked only once it's needed, so a device that's gone doesn't cost another timeout.
		if !gone && tables[i].columns[0] == oidQBridgeFdbPort && tables[i+1].columns[0] == oidBridgeFdbPort && plainBridgeFirst(get) {
			tables[i], tables[i+1] = tables[i+1], tables[i]
		}
		table := tables[i]
		// The first bridge table that has anything is the one used.
		if table.name == "fdb" && (nt.Walks[oidQBridgeFdbPort] != nil || nt.Walks[oidBridgeFdbPort] != nil || errs["fdb"] != "") {
			continue
		}
		if gone {
			if errs[table.name] == "" {
				errs[table.name] = "not read, the device stopped answering"
			}
			continue
		}
		if !clock().Before(deadline) {
			if errs[table.name] == "" {
				errs[table.name] = "not read, out of time for this pass"
			}
			continue
		}
		walk := walkAll
		if table.slow {
			walk = slowWalkAll
		}
		read := map[string]map[string]string{}
		failed := false
		for i, oid := range table.columns {
			if _, done := nt.Walks[oid]; done {
				continue // dot1dBasePortIfIndex is in both bridge groups
			}
			pdus, err := walk(oid)
			if err != nil {
				// A half-read table is dropped whole: an FDB without its status column would
				// count the switch's own MACs as learned ones.
				errs[table.name] = err.Error()
				failed = true
				break
			}
			if len(pdus) == 0 && i == 0 {
				break
			}
			if len(pdus) > maxTableRows {
				read = nil
				break
			}
			rows := map[string]string{}
			for _, pdu := range pdus {
				if v, ok := rawValue(pdu); ok {
					rows[suffix(oid, pdu.Name)] = v
				}
			}
			if len(rows) > 0 {
				read[oid] = rows
			}
		}
		if failed {
			_, err := get([]string{oidSysUpTime})
			gone = err != nil
			continue
		}
		for oid, rows := range read {
			nt.Walks[oid] = rows
		}
	}
	if !gone {
		if res, err := get([]string{oidLldpLocChassisID}); err == nil && res != nil {
			for _, v := range res.Variables {
				if s, ok := rawValue(v); ok && s != "" {
					nt.Scalars[oidLldpLocChassisID] = s
				}
			}
		}
	}
	if len(errs) > 0 {
		nt.Errors = errs
	}
	if len(nt.Walks) == 0 && len(nt.Scalars) == 0 && len(errs) == 0 {
		return nil
	}
	return nt
}

// rawValue renders a PDU for the server: text as-is, binary octets as "hex:<hex>", numbers in
// decimal. False for the no-such-object kinds.
func rawValue(pdu gosnmp.SnmpPDU) (string, bool) {
	switch pdu.Type {
	case gosnmp.Null, gosnmp.NoSuchObject, gosnmp.NoSuchInstance, gosnmp.EndOfMibView:
		return "", false
	case gosnmp.OctetString:
		b, _ := pdu.Value.([]byte)
		if printable(b) {
			return string(b), true
		}
		return "hex:" + hex.EncodeToString(b), true
	}
	if n := gosnmp.ToBigInt(pdu.Value); n != nil {
		return strconv.FormatInt(n.Int64(), 10), true
	}
	return "", false
}

// printable: valid UTF-8 with no control characters other than tab/newline/CR.
func printable(b []byte) bool {
	if !utf8.Valid(b) {
		return false
	}
	for _, c := range b {
		if c < 0x20 && c != '\t' && c != '\n' && c != '\r' || c == 0x7f {
			return false
		}
	}
	return true
}
