package poll

import (
	"encoding/json"
	"errors"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/AthenaNetworks/mymate/agent/internal/proto"
	"github.com/go-routeros/routeros/v3"
	rosproto "github.com/go-routeros/routeros/v3/proto"
	"github.com/gosnmp/gosnmp"
)

func strPDU(name string, v []byte) gosnmp.SnmpPDU {
	return gosnmp.SnmpPDU{Name: name, Type: gosnmp.OctetString, Value: v}
}

func TestReadNeighborsSendsLLDPRawWithBinaryAsHex(t *testing.T) {
	walk := fakeWalk(map[string][]gosnmp.SnmpPDU{
		"1.0.8802.1.1.2.1.4.1.1.5": {strPDU(".1.0.8802.1.1.2.1.4.1.1.5.0.29.1", []byte{0, 0x11, 0x22, 0x33, 0x44, 0x55})},
		"1.0.8802.1.1.2.1.4.1.1.9": {strPDU(".1.0.8802.1.1.2.1.4.1.1.9.0.29.1", []byte("core1"))},
		"1.0.8802.1.1.2.1.4.1.1.6": {intPDU(".1.0.8802.1.1.2.1.4.1.1.6.0.29.1", 5)},
	})
	get := func([]string) (*gosnmp.SnmpPacket, error) {
		return &gosnmp.SnmpPacket{Variables: []gosnmp.SnmpPDU{strPDU(".1.0.8802.1.1.2.1.3.2.0", []byte{0xaa, 0xbb, 0xcc, 0xdd, 0xee, 0xff})}}, nil
	}

	nt := readNeighbors(get, walk, walk)
	if nt == nil {
		t.Fatal("want tables")
	}
	if got := nt.Walks["1.0.8802.1.1.2.1.4.1.1.5"]["0.29.1"]; got != "hex:001122334455" {
		t.Errorf("chassis = %q", got)
	}
	if got := nt.Walks["1.0.8802.1.1.2.1.4.1.1.9"]["0.29.1"]; got != "core1" {
		t.Errorf("sysname = %q", got)
	}
	if got := nt.Walks["1.0.8802.1.1.2.1.4.1.1.6"]["0.29.1"]; got != "5" {
		t.Errorf("subtype = %q", got)
	}
	if got := nt.Scalars[oidLldpLocChassisID]; got != "hex:aabbccddeeff" {
		t.Errorf("local chassis = %q", got)
	}
	// The JSON survives (raw bytes would have been mangled into U+FFFD).
	b, _ := json.Marshal(nt)
	if !strings.Contains(string(b), `"hex:001122334455"`) {
		t.Errorf("json = %s", b)
	}
}

func TestReadNeighborsSkipsEmptyTablesAndStopsOnAWalkError(t *testing.T) {
	var asked []string
	walk := func(oid string) ([]gosnmp.SnmpPDU, error) {
		asked = append(asked, oid)
		return nil, nil
	}
	none := func([]string) (*gosnmp.SnmpPacket, error) { return nil, errors.New("timeout") }

	if nt := readNeighbors(none, walk, walk); nt != nil {
		t.Errorf("no neighbours and no chassis should be nil, got %+v", nt)
	}
	// Only each table's key column was asked for: LLDP, CDP, Q-BRIDGE, BRIDGE, ARP.
	if len(asked) != 5 {
		t.Errorf("asked %v", asked)
	}

	asked = nil
	failing := func(oid string) ([]gosnmp.SnmpPDU, error) {
		asked = append(asked, oid)
		return nil, errors.New("timeout")
	}
	readNeighbors(none, failing, failing)
	if len(asked) != 1 {
		t.Errorf("a failed walk should stop the pass, asked %v", asked)
	}
}

// Both directions of agent/COMPATIBILITY.md: an older server never sees the field when there's
// nothing to send, and a payload from an older agent (no neighbors) still decodes.
func TestNeighborsIsOptionalOnTheWire(t *testing.T) {
	b, _ := json.Marshal(proto.DeviceDiscovery{DeviceID: 1})
	if strings.Contains(string(b), "neighbors") {
		t.Errorf("empty neighbors should be omitted: %s", b)
	}
	var d proto.DeviceDiscovery
	if err := json.Unmarshal([]byte(`{"device_id":1,"interfaces":[]}`), &d); err != nil || d.Neighbors != nil {
		t.Errorf("decode without neighbors: %v %+v", err, d)
	}
}

func TestReadNeighborsSendsTheMacTables(t *testing.T) {
	var asked []string
	tables := map[string][]gosnmp.SnmpPDU{
		oidQBridgeFdbPort:            {intPDU(".1.3.6.1.2.1.17.7.1.2.2.1.2.1.0.17.34.51.68.85", 5)},
		"1.3.6.1.2.1.17.7.1.2.2.1.3": {intPDU(".1.3.6.1.2.1.17.7.1.2.2.1.3.1.0.17.34.51.68.85", 3)},
		oidBridgePortIfIndex:         {intPDU(".1.3.6.1.2.1.17.1.4.1.2.5", 1005)},
		oidBridgeFdbPort:             {intPDU(".1.3.6.1.2.1.17.4.3.1.2.0.17.34.51.68.85", 5)},
		"1.3.6.1.2.1.4.22.1.2":       {strPDU(".1.3.6.1.2.1.4.22.1.2.3.10.0.0.9", []byte{0, 0x11, 0x22, 0x33, 0x44, 0x55})},
	}
	walk := func(oid string) ([]gosnmp.SnmpPDU, error) {
		asked = append(asked, oid)
		return tables[oid], nil
	}
	none := func([]string) (*gosnmp.SnmpPacket, error) { return nil, errors.New("timeout") }

	nt := readNeighbors(none, walk, walk)
	if nt == nil {
		t.Fatal("want tables")
	}
	if got := nt.Walks[oidQBridgeFdbPort]["1.0.17.34.51.68.85"]; got != "5" {
		t.Errorf("fdb port = %q", got)
	}
	if got := nt.Walks[oidBridgePortIfIndex]["5"]; got != "1005" {
		t.Errorf("bridge port map = %q", got)
	}
	if got := nt.Walks["1.3.6.1.2.1.4.22.1.2"]["3.10.0.0.9"]; got != "hex:001122334455" {
		t.Errorf("arp = %q", got)
	}
	// Q-BRIDGE answered, so the plain bridge table isn't read, and the port map is read once.
	n := 0
	for _, o := range asked {
		if o == oidBridgeFdbPort {
			t.Errorf("walked the plain bridge table as well")
		}
		if o == oidBridgePortIfIndex {
			n++
		}
	}
	if n != 1 {
		t.Errorf("port map walked %d times", n)
	}
}

func TestReadNeighborsLeavesOutAnOversizedTable(t *testing.T) {
	big := make([]gosnmp.SnmpPDU, maxTableRows+1)
	for i := range big {
		big[i] = intPDU(".1.3.6.1.2.1.17.7.1.2.2.1.2.1.0.0.0.0.0."+strconv.Itoa(i), 1)
	}
	walk := fakeWalk(map[string][]gosnmp.SnmpPDU{
		oidQBridgeFdbPort:      big,
		"1.3.6.1.2.1.4.22.1.2": {strPDU(".1.3.6.1.2.1.4.22.1.2.3.10.0.0.9", []byte{0, 0x11, 0x22, 0x33, 0x44, 0x55})},
	})
	none := func([]string) (*gosnmp.SnmpPacket, error) { return nil, errors.New("timeout") }

	nt := readNeighbors(none, walk, walk)
	if nt == nil || nt.Walks[oidQBridgeFdbPort] != nil {
		t.Fatalf("oversized fdb should be left out, got %+v", nt)
	}
	if nt.Walks["1.3.6.1.2.1.4.22.1.2"] == nil {
		t.Errorf("the ARP table should still be read")
	}
}

func TestMacTablesAreOptionalOnTheWire(t *testing.T) {
	b, _ := json.Marshal(proto.NeighborTables{RouterOS: []map[string]string{{"identity": "x"}}})
	if strings.Contains(string(b), "routeros_fdb") || strings.Contains(string(b), "routeros_arp") {
		t.Errorf("empty mac tables should be omitted: %s", b)
	}
	b, _ = json.Marshal(proto.NeighborTables{RouterOSFdb: []map[string]string{{"mac-address": "00:11:22:33:44:55"}}})
	if !strings.Contains(string(b), `"routeros_fdb"`) {
		t.Errorf("json = %s", b)
	}
}

func TestRouterOsTablesReadsBridgeHostsAndArp(t *testing.T) {
	replies := map[string][]map[string]string{
		"/interface/bridge/host/print": {{"mac-address": "00:11:22:33:44:55", "on-interface": "ether5"}},
		"/ip/arp/print":                {{"address": "10.0.0.9", "mac-address": "00:11:22:33:44:55"}},
	}
	run := func(sentence ...string) (*routeros.Reply, error) {
		if sentence[0] == "/ip/neighbor/print" {
			return nil, errors.New("not permitted")
		}
		r := &routeros.Reply{}
		for _, m := range replies[sentence[0]] {
			r.Re = append(r.Re, &rosproto.Sentence{Map: m})
		}
		return r, nil
	}

	nt := routerOsTables(run)
	if nt == nil || nt.RouterOS != nil {
		t.Fatalf("got %+v", nt)
	}
	if len(nt.RouterOSFdb) != 1 || nt.RouterOSFdb[0]["on-interface"] != "ether5" {
		t.Errorf("fdb = %+v", nt.RouterOSFdb)
	}
	if len(nt.RouterOSArp) != 1 || nt.RouterOSArp[0]["address"] != "10.0.0.9" {
		t.Errorf("arp = %+v", nt.RouterOSArp)
	}

	empty := func(...string) (*routeros.Reply, error) { return &routeros.Reply{}, nil }
	if routerOsTables(empty) != nil {
		t.Errorf("nothing at all should be nil")
	}
}

// #121: a slow bridge table that times out costs only the bridge table. The ARP cache is still
// read, with the longer timeout, and the reason goes to the server.
func TestReadNeighborsCarriesOnPastAFailedMacTable(t *testing.T) {
	tables := map[string][]gosnmp.SnmpPDU{
		oidQBridgeFdbPort:      {intPDU(".1.3.6.1.2.1.17.7.1.2.2.1.2.1.0.17.34.51.68.85", 5)},
		"1.3.6.1.2.1.4.22.1.2": {strPDU(".1.3.6.1.2.1.4.22.1.2.3.10.0.0.9", []byte{0, 0x11, 0x22, 0x33, 0x44, 0x55})},
		"1.3.6.1.2.1.4.22.1.4": {intPDU(".1.3.6.1.2.1.4.22.1.4.3.10.0.0.9", 3)},
	}
	var fast, slow []string
	walk := func(oid string) ([]gosnmp.SnmpPDU, error) {
		fast = append(fast, oid)
		return tables[oid], nil
	}
	slowWalk := func(oid string) ([]gosnmp.SnmpPDU, error) {
		slow = append(slow, oid)
		if oid == "1.3.6.1.2.1.17.7.1.2.2.1.3" { // dot1qTpFdbStatus times out
			return nil, errors.New("request timeout")
		}
		return tables[oid], nil
	}
	up := func([]string) (*gosnmp.SnmpPacket, error) { return &gosnmp.SnmpPacket{}, nil }

	nt := readNeighbors(up, walk, slowWalk)
	if nt == nil {
		t.Fatal("want tables")
	}
	if nt.Walks[oidQBridgeFdbPort] != nil {
		t.Errorf("a half-read fdb should be left out: %+v", nt.Walks)
	}
	if nt.Errors["fdb"] != "request timeout" {
		t.Errorf("errors = %+v", nt.Errors)
	}
	if nt.Walks["1.3.6.1.2.1.4.22.1.4"]["3.10.0.0.9"] != "3" || nt.Walks["1.3.6.1.2.1.4.22.1.2"] == nil {
		t.Errorf("the ARP cache and its type should still be read: %+v", nt.Walks)
	}
	for _, o := range fast {
		if o == oidQBridgeFdbPort || o == "1.3.6.1.2.1.4.22.1.2" {
			t.Errorf("MAC table %s walked with the short timeout", o)
		}
	}
	for _, o := range slow {
		if o == oidBridgeFdbPort {
			t.Errorf("the plain bridge table was walked after Q-BRIDGE failed")
		}
	}
}

func TestReadNeighborsStopsWhenTheDeviceStopsAnswering(t *testing.T) {
	var asked []string
	walk := func(oid string) ([]gosnmp.SnmpPDU, error) {
		asked = append(asked, oid)
		if oid == "1.3.6.1.4.1.9.9.23.1.2.1.1.6" { // the CDP key column
			return nil, errors.New("request timeout")
		}
		return nil, nil
	}
	down := func([]string) (*gosnmp.SnmpPacket, error) { return nil, errors.New("request timeout") }

	nt := readNeighbors(down, walk, walk)
	if len(asked) != 2 {
		t.Errorf("should stop after the device stopped answering, asked %v", asked)
	}
	if nt == nil || nt.Errors["cdp"] == "" || nt.Errors["fdb"] == "" || nt.Errors["arp"] == "" || nt.Errors["lldp"] != "" {
		t.Errorf("errors = %+v", nt)
	}
}

func TestReadNeighborsStopsStartingWalksWhenOutOfTime(t *testing.T) {
	start := time.Now()
	now := start
	clock = func() time.Time { return now }
	defer func() { clock = time.Now }()
	var asked []string
	walk := func(oid string) ([]gosnmp.SnmpPDU, error) {
		asked = append(asked, oid)
		now = now.Add(neighborBudget) // the first walk uses the whole budget
		return nil, nil
	}
	none := func([]string) (*gosnmp.SnmpPacket, error) { return nil, nil }

	nt := readNeighbors(none, walk, walk)
	if len(asked) != 1 {
		t.Errorf("asked %v", asked)
	}
	if nt == nil || nt.Errors["arp"] != "not read, out of time for this pass" {
		t.Errorf("got %+v", nt)
	}
}

// Both directions of agent/COMPATIBILITY.md for Errors: omitted when empty, absent decodes as nil.
func TestNeighborErrorsAreOptionalOnTheWire(t *testing.T) {
	b, _ := json.Marshal(proto.NeighborTables{Scalars: map[string]string{"x": "y"}})
	if strings.Contains(string(b), "errors") {
		t.Errorf("empty errors should be omitted: %s", b)
	}
	var nt proto.NeighborTables
	if err := json.Unmarshal([]byte(`{"walks":{}}`), &nt); err != nil || nt.Errors != nil {
		t.Errorf("decode without errors: %v %+v", err, nt)
	}
}

func TestRouterOsTablesReportsAFailedTable(t *testing.T) {
	run := func(sentence ...string) (*routeros.Reply, error) {
		if sentence[0] == "/interface/bridge/host/print" {
			return nil, errors.New("not enough permissions")
		}
		return &routeros.Reply{}, nil
	}
	nt := routerOsTables(run)
	if nt == nil || nt.Errors["fdb"] != "not enough permissions" || nt.Errors["arp"] != "" {
		t.Errorf("got %+v", nt)
	}
}

// The budget is checked before every column, not just every table: a table whose first column
// spends it isn't finished, and what it read is left out rather than sent half-read.
func TestReadNeighborsDropsATableCutShortByTheBudget(t *testing.T) {
	start := time.Now()
	now := start
	clock = func() time.Time { return now }
	defer func() { clock = time.Now }()
	tables := map[string][]gosnmp.SnmpPDU{
		"1.3.6.1.4.1.9.9.23.1.2.1.1.6": {strPDU(".1.3.6.1.4.1.9.9.23.1.2.1.1.6.3.1", []byte("sw2"))},
		oidQBridgeFdbPort:              {intPDU(".1.3.6.1.2.1.17.7.1.2.2.1.2.1.0.17.34.51.68.85", 5)},
	}
	var asked []string
	walk := func(oid string) ([]gosnmp.SnmpPDU, error) {
		asked = append(asked, oid)
		if oid == oidQBridgeFdbPort {
			now = now.Add(neighborBudget) // the forwarding table's first column uses the rest
		}
		return tables[oid], nil
	}
	none := func([]string) (*gosnmp.SnmpPacket, error) { return nil, nil }

	nt := readNeighbors(none, walk, walk)
	if nt == nil {
		t.Fatal("want tables")
	}
	if asked[len(asked)-1] != oidQBridgeFdbPort {
		t.Errorf("no column should be walked after the budget ran out, asked %v", asked)
	}
	if nt.Walks[oidQBridgeFdbPort] != nil {
		t.Errorf("a forwarding table cut short should be left out: %+v", nt.Walks)
	}
	if nt.Walks["1.3.6.1.4.1.9.9.23.1.2.1.1.6"] == nil {
		t.Errorf("the CDP table read in time should be kept: %+v", nt.Walks)
	}
	if nt.Errors["fdb"] != "not read, out of time for this pass" || nt.Errors["arp"] != "not read, out of time for this pass" {
		t.Errorf("errors = %+v", nt.Errors)
	}
}

// agent/COMPATIBILITY.md: a server from before #121 doesn't know Errors, so tables that are only
// errors go in NeighborErrors, which it ignores, rather than as a Neighbors it would store as empty.
func TestWithNeighborsSendsErrorsOnlyOutsideNeighbors(t *testing.T) {
	errsOnly := withNeighbors(&proto.DeviceDiscovery{DeviceID: 1}, &proto.NeighborTables{Errors: map[string]string{"fdb": "request timeout"}})
	if errsOnly.Neighbors != nil || errsOnly.NeighborErrors["fdb"] != "request timeout" {
		t.Errorf("errors only: %+v", errsOnly)
	}
	b, _ := json.Marshal(errsOnly)
	if strings.Contains(string(b), `"neighbors"`) || !strings.Contains(string(b), `"neighbor_errors":{"fdb":"request timeout"}`) {
		t.Errorf("wire: %s", b)
	}

	partial := &proto.NeighborTables{Scalars: map[string]string{"x": "y"}, Errors: map[string]string{"arp": "timeout"}}
	if d := withNeighbors(&proto.DeviceDiscovery{}, partial); d.Neighbors != partial || d.NeighborErrors != nil {
		t.Errorf("tables with something read stay in Neighbors: %+v", d)
	}
	ros := &proto.NeighborTables{RouterOSArp: []map[string]string{{"address": "10.0.0.9"}}, Errors: map[string]string{"fdb": "x"}}
	if d := withNeighbors(&proto.DeviceDiscovery{}, ros); d.Neighbors != ros {
		t.Errorf("RouterOS rows stay in Neighbors: %+v", d)
	}
	if d := withNeighbors(&proto.DeviceDiscovery{}, nil); d.Neighbors != nil || d.NeighborErrors != nil {
		t.Errorf("nothing: %+v", d)
	}
	b, _ = json.Marshal(withNeighbors(&proto.DeviceDiscovery{}, nil))
	if strings.Contains(string(b), "neighbor") {
		t.Errorf("empty should be omitted: %s", b)
	}
	var d proto.DeviceDiscovery
	if err := json.Unmarshal([]byte(`{"device_id":1,"interfaces":[]}`), &d); err != nil || d.NeighborErrors != nil {
		t.Errorf("decode without neighbor_errors: %v %+v", err, d)
	}
}
