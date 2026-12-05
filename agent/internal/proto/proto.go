package proto

import "encoding/json"

// The WebSocket wire protocol (JSON). The agent dials out and authenticates with a Bearer
// token on the handshake; thereafter both sides exchange these envelopes. The central app's
// agent hub (server side) implements the matching end.

// Outbound: agent -> server.

// Hello is the first message the agent sends after connecting.
type Hello struct {
	Type     string `json:"type"` // "hello"
	Version  string `json:"version"`
	Platform string `json:"platform"`
	Name     string `json:"name"`
	// Capabilities lists optional features this agent supports, so the server only offers what
	// it can do (agent/COMPATIBILITY.md). Older agents send none. Known: "upgrade".
	Capabilities []string `json:"capabilities,omitempty"`
}

// CapUpgrade: the agent can be upgraded remotely (it has a writable state directory).
const CapUpgrade = "upgrade"

// CapNeighbors: a Discover pass also reads the LLDP / CDP / RouterOS neighbour tables and sends
// them as DeviceDiscovery.Neighbors (#85). Informational: nothing is sent to ask for it.
const CapNeighbors = "neighbors"

// Upgrade (server -> agent, type "upgrade") asks the agent to upgrade itself to Version. Only
// sent to agents that report CapUpgrade. Path is a hub path (/agent/binary/...) on the agent's own
// server; SHA256 and Size are of the binary itself.
type Upgrade struct {
	Version string `json:"version"`
	Path    string `json:"path"`
	SHA256  string `json:"sha256"`
	Size    int64  `json:"size"`
}

// UpgradeStatus (agent -> server, type "upgrade_status") reports how an upgrade is going:
// downloading, restarting, done, failed, or rolled_back (with Message saying why).
type UpgradeStatus struct {
	Type    string `json:"type"` // "upgrade_status"
	Stage   string `json:"stage"`
	Version string `json:"version"`
	Message string `json:"message,omitempty"`
}

// Result reports the outcome of a batch of jobs back to the server. Payload shape is
// finalised alongside the pollers; RawMessage keeps this envelope stable.
type Result struct {
	Type    string          `json:"type"` // "result"
	Payload json.RawMessage `json:"payload"`
}

// Inbound: server -> agent. Type selects how Payload is interpreted:
//
//	"poll" - a batch of devices to ping/SNMP/RouterOS-poll now
//	"scan" - a subnet to discover
//	"bye"  - the server is closing the session (e.g. token revoked)
type Inbound struct {
	Type    string          `json:"type"`
	Payload json.RawMessage `json:"payload"`
}

// Bye is the optional payload of a "bye": why the hub is closing the session. "replaced" means
// another connection with the same token took over. Unknown reasons are just a close.
type Bye struct {
	Reason string `json:"reason,omitempty"`
}

// --- Poll job (server -> agent, type "poll") ------------------------------

// PollJob is the "poll" payload: ping everything, SNMP-poll devices with a community,
// RouterOS-poll devices with an API login.
type PollJob struct {
	Ping     []PingTarget     `json:"ping"`
	SNMP     []SNMPTarget     `json:"snmp"`
	RouterOS []RouterOSTarget `json:"routeros"`
	Probes   []ProbeTarget    `json:"probes,omitempty"`
}

// ProbeTarget is one HTTP/TCP service probe (#19) for the agent to run from its own network (#33).
// The agent runs the check and reports the verdict; the server owns status/dampening/alerting.
type ProbeTarget struct {
	ProbeID      int    `json:"probe_id"`
	DeviceID     int    `json:"device_id"`
	Kind         string `json:"kind"` // "http" | "tcp"
	TimeoutMs    int    `json:"timeout_ms"`
	URL          string `json:"url,omitempty"`
	Method       string `json:"method,omitempty"`
	ExpectStatus string `json:"expect_status,omitempty"`
	ExpectBody   string `json:"expect_body,omitempty"`
	VerifyTLS    bool   `json:"verify_tls,omitempty"`
	Host         string `json:"host,omitempty"` // TCP; defaults to the device mgmt IP server-side
	Port         int    `json:"port,omitempty"`
}

type PingTarget struct {
	DeviceID int    `json:"device_id"`
	IP       string `json:"ip"`
	// Source is a local address to ping FROM (per-device ping source, #11). Empty = let the OS
	// pick by route, same as before. Older servers never send it.
	Source string `json:"source,omitempty"`
}

type SNMPTarget struct {
	DeviceID   int           `json:"device_id"`
	IP         string        `json:"ip"`
	Community  string        `json:"community"`
	SNMP       SNMPAuth      `json:"snmp,omitempty"` // v3 USM params when Version=="3"
	Interfaces []IfaceTarget `json:"interfaces"`
	// Metrics OIDs to read for cpu/mem/temp; nil when the device has no metrics profile.
	Metrics *MetricsTarget `json:"metrics,omitempty"`
	// Optical is the vendor's SFP optical-power table to walk this cycle (#11); nil when the
	// vendor has none or it isn't due. Older servers never send it.
	Optical *OpticalTarget `json:"optical,omitempty"`
	// PortStats: read the per-port error / discard / packet counters this cycle, and which OIDs
	// make up each. Sent on the server's port_stats_interval; nil the rest of the time (and
	// from older servers).
	PortStats *PortStatsTarget `json:"port_stats,omitempty"`
	// Discover: also walk the ifTable (to find interfaces) and the standard facts OIDs
	// (sysDescr/sysLocation/ENTITY-MIB/uptime/memory) this cycle. Set on the discovery cadence,
	// so the agent-polled device is (re)discovered from the agent, not the central server (#33).
	Discover bool `json:"discover,omitempty"`
	// Sensors: custom SNMP sensors to read this cycle (#51), on the server's metrics cadence.
	// The agent only fetches the raw values; the server reduces/scales them exactly like its
	// own sensor poll. Older servers never send it.
	Sensors []SensorTarget `json:"sensors,omitempty"`
}

// SensorTarget is one custom sensor OID: "get" a scalar, or "walk" a table.
type SensorTarget struct {
	SensorID int    `json:"sensor_id"`
	OID      string `json:"oid"`
	Mode     string `json:"mode"` // "get" | "walk"
}

// SensorResult is the raw value(s) the agent read for one sensor on one device. Only sent when
// the read worked; a failed read is simply missing, like a failed central read.
type SensorResult struct {
	DeviceID int      `json:"device_id"`
	SensorID int      `json:"sensor_id"`
	Values   []string `json:"values"`
}

// SNMPTest (server -> agent, type "snmp_test") is the sensor form's "Test OID" run from the
// agent's network (#51). The agent answers with an SNMPTestResult carrying the same RequestID.
type SNMPTest struct {
	RequestID string   `json:"request_id"`
	IP        string   `json:"ip"`
	Community string   `json:"community"`
	SNMP      SNMPAuth `json:"snmp,omitempty"`
	OID       string   `json:"oid"`
	Mode      string   `json:"mode"`
}

// SNMPTestResult (agent -> server, type "snmp_test_result").
type SNMPTestResult struct {
	Type      string   `json:"type"` // "snmp_test_result"
	RequestID string   `json:"request_id"`
	Values    []string `json:"values"`
	Error     string   `json:"error,omitempty"`
}

// SNMPAuth carries the version + v3 USM parameters. Empty/"2c" version means a plain community
// GET (Community on the enclosing target). Mirrors the server's SnmpCredential value object.
type SNMPAuth struct {
	Version        string `json:"version,omitempty"`   // "1" | "2c" | "3"
	SecName        string `json:"sec_name,omitempty"`  // v3 USM user
	SecLevel       string `json:"sec_level,omitempty"` // noAuthNoPriv | authNoPriv | authPriv
	AuthProtocol   string `json:"auth_protocol,omitempty"`
	AuthPassphrase string `json:"auth_passphrase,omitempty"`
	PrivProtocol   string `json:"priv_protocol,omitempty"`
	PrivPassphrase string `json:"priv_passphrase,omitempty"`
}

// PortStatsTarget lists, per rate name (pkts_in, errors_out, ...), the table column OIDs whose
// values add up to that counter; the first column has to answer or the counter is skipped
// (packets = unicast + multicast + broadcast, unicast first). Counter32 names can wrap.
//
// Fallback is the 32-bit ifTable version of a counter (packets = unicast + non-unicast), read for
// a port whose Columns don't answer, and instead of them on SNMPv1. Always Counter32. Older
// servers never send it.
type PortStatsTarget struct {
	Columns   map[string][]string `json:"columns"`
	Counter32 []string            `json:"counter32,omitempty"`
	Fallback  map[string][]string `json:"fallback,omitempty"`
}

// MetricsTarget describes how to read cpu/mem/temp for one device, driven by the server's
// per-vendor OID profile so vendor differences stay in one place (the server config). The agent
// executes these generically - it holds no vendor knowledge of its own.
type MetricsTarget struct {
	CPUWalk     string   `json:"cpu_walk,omitempty"`      // walk, average numeric values (hrProcessorLoad)
	CPUOids     []string `json:"cpu_oids,omitempty"`      // else GET each, take the first numeric
	Mem         string   `json:"mem,omitempty"`           // "hrstorage" | "cisco" | ""
	MemUsedWalk string   `json:"mem_used_walk,omitempty"` // cisco pools
	MemFreeWalk string   `json:"mem_free_walk,omitempty"`
	HrDescr     string   `json:"hr_descr,omitempty"` // hrStorage table columns
	HrSize      string   `json:"hr_size,omitempty"`
	HrUsed      string   `json:"hr_used,omitempty"`
	TempWalk    string   `json:"temp_walk,omitempty"`
	TempOids    []string `json:"temp_oids,omitempty"`
	TempDivisor int      `json:"temp_divisor,omitempty"`
	// HrEntry is the whole hrStorageEntry, walked once for the storage list (and memory, when
	// Mem is "hrstorage"). UptimeOids are GET together, first one that answers wins.
	HrEntry    string   `json:"hr_entry,omitempty"`
	UptimeOids []string `json:"uptime_oids,omitempty"`
	// Wireless RF from the vendor profile, same keys as the central SnmpDeviceMetricsDriver:
	// *Oids are scalars to GET, *Walk table columns to walk, every numeric value averaged (an AP
	// averages over its stations). ClientsWalk counts rows, ClientsValueWalk sums a reported count.
	SignalOids       []string `json:"signal_oids,omitempty"`
	SignalWalk       []string `json:"signal_walk,omitempty"`
	SnrOids          []string `json:"snr_oids,omitempty"`
	SnrWalk          []string `json:"snr_walk,omitempty"`
	CcqOids          []string `json:"ccq_oids,omitempty"`
	CcqWalk          []string `json:"ccq_walk,omitempty"`
	ClientsWalk      []string `json:"clients_walk,omitempty"`
	ClientsValueWalk []string `json:"clients_value_walk,omitempty"`
}

// OpticalTarget describes an SNMP optical table from the server's vendor profile: Rx/Tx power
// columns keyed by the row index (normally the ifIndex), an optional port-name column, and the
// divisor that scales the raw integer to dBm (MikroTik reports thousandths). Like MetricsTarget,
// the agent just executes it - the vendor knowledge stays server-side.
type OpticalTarget struct {
	RxWalk   string `json:"rx_walk,omitempty"`
	TxWalk   string `json:"tx_walk,omitempty"`
	NameWalk string `json:"name_walk,omitempty"`
	Divisor  int    `json:"divisor,omitempty"`
}

type RouterOSTarget struct {
	DeviceID   int           `json:"device_id"`
	IP         string        `json:"ip"`
	Username   string        `json:"username"`
	Password   string        `json:"password"`
	APIPort    int           `json:"api_port"`
	Interfaces []IfaceTarget `json:"interfaces"`
	// Optical: read SFP Rx/Tx power via /interface/ethernet/monitor this cycle (#11).
	Optical bool `json:"optical,omitempty"`
	// Discover: also read /interface/print (interfaces) and the /system + /snmp facts this cycle,
	// so a RouterOS-polled agent device is discovered from the agent, not centrally (#33).
	Discover bool `json:"discover,omitempty"`
	// OSVersion is the RouterOS version the server has on record. Only used to key the cache of
	// which wireless menus the board has, so an upgrade probes again. Older servers don't send it,
	// then the cache is just keyed by device.
	OSVersion string `json:"os_version,omitempty"`
}

// IfaceTarget carries what each poller needs: if_index for SNMP, name for RouterOS.
type IfaceTarget struct {
	InterfaceID int    `json:"interface_id"`
	IfIndex     int    `json:"if_index,omitempty"`
	Name        string `json:"name,omitempty"`
}

// --- Scan job (server -> agent, type "scan") ------------------------------

// ScanJob asks the agent to discover devices on its local subnets, trying the credential
// pool against each responder (the agent probes; only IDs come back, no secrets).
type ScanJob struct {
	Subnets     []ScanSubnet    `json:"subnets"`
	Credentials ScanCredentials `json:"credentials"`
}

type ScanSubnet struct {
	SubnetID int    `json:"subnet_id"`
	CIDR     string `json:"cidr"`
}

type ScanCredentials struct {
	SNMP     []SNMPCred     `json:"snmp"`
	RouterOS []RouterOSCred `json:"routeros"`
}

type SNMPCred struct {
	CredentialID int      `json:"credential_id"`
	Community    string   `json:"community"`
	SNMP         SNMPAuth `json:"snmp,omitempty"` // v3 USM params when Version=="3"
}

type RouterOSCred struct {
	CredentialID int    `json:"credential_id"`
	Username     string `json:"username"`
	Password     string `json:"password"`
	APIPort      int    `json:"api_port"`
}

// ScanStart (agent -> server, type "scan_start"): a subnet sweep has begun. Lets the server
// light up the "scanning" state + progress bar live, instead of only learning at the end.
type ScanStart struct {
	Type     string `json:"type"` // "scan_start"
	SubnetID int    `json:"subnet_id"`
	Total    int    `json:"total"` // usable hosts to sweep
}

// ScanProgress (agent -> server, type "scan_progress"): live counters during a subnet sweep.
type ScanProgress struct {
	Type     string `json:"type"` // "scan_progress"
	SubnetID int    `json:"subnet_id"`
	Swept    int    `json:"swept"` // hosts pinged so far
	Total    int    `json:"total"`
	Found    int    `json:"found"` // responders identified so far
}

// ScanResult (agent -> server, type "discovery"): what the scan found per subnet.
type ScanResult struct {
	Subnets []SubnetCandidates `json:"subnets"`
}

type SubnetCandidates struct {
	SubnetID   int         `json:"subnet_id"`
	Candidates []Candidate `json:"candidates"`
}

type Candidate struct {
	IP           string `json:"ip"`
	Sysname      string `json:"sysname,omitempty"`
	Method       string `json:"method,omitempty"`        // "snmp" | "routeros" | "" (responded, unidentified)
	CredentialID int    `json:"credential_id,omitempty"` // the pool credential that matched
}

// --- Result (agent -> server, type "result"/"discovery") ------------------
// Shape matches the server's IngestAgentResults / IngestAgentScan.

type ResultPayload struct {
	Pings      []PingResult      `json:"pings"`
	Throughput []FlowResult      `json:"throughput"`
	Metrics    []MetricsResult   `json:"metrics,omitempty"`
	Discovery  []DeviceDiscovery `json:"discovery,omitempty"`
	Probes     []ProbeCheck      `json:"probes,omitempty"`
	Optical    []DeviceOptical   `json:"optical,omitempty"`
	Sensors    []SensorResult    `json:"sensors,omitempty"`
}

// DeviceOptical is one device's SFP optical power read (#11). It's only sent when the read
// worked, so an entry with no ports tells the server the modules are gone (it clears them).
// Ports are identified raw - if_index and/or name - and the server matches them to interfaces.
type DeviceOptical struct {
	DeviceID int           `json:"device_id"`
	Ports    []OpticalPort `json:"ports"`
}

// OpticalPort is one port's light level in dBm. Pointers so a module that only reports one
// direction sends null for the other rather than 0 dBm (which is a real, very hot, level).
type OpticalPort struct {
	IfIndex int      `json:"if_index,omitempty"`
	Name    string   `json:"name,omitempty"`
	RxDbm   *float64 `json:"rx_dbm"`
	TxDbm   *float64 `json:"tx_dbm"`
}

// ProbeCheck is the outcome of one service probe the agent ran. LatencyMs/CertExpires are pointers
// so "not measured" stays distinct from zero. The server folds this into the probe row (#33).
type ProbeCheck struct {
	ProbeID     int      `json:"probe_id"`
	Up          bool     `json:"up"`
	LatencyMs   *float64 `json:"latency_ms"`
	Message     string   `json:"message,omitempty"`
	CertExpires *int64   `json:"cert_expires,omitempty"` // unix seconds, HTTPS only
}

// DeviceDiscovery is what a Discover pass found for one device: the interfaces, plus raw facts.
// The server parses the facts (vendor/model/serial derivation stays in one place, PHP). Facts is
// set for an SNMP device, RouterOSFacts for a RouterOS-API device - never both.
type DeviceDiscovery struct {
	DeviceID      int               `json:"device_id"`
	Interfaces    []DiscoveredIface `json:"interfaces"`
	Facts         *DeviceFacts      `json:"facts,omitempty"`
	RouterOSFacts *RouterOSFacts    `json:"routeros_facts,omitempty"`
	// Neighbors: the raw neighbour tables for link suggestions (#85). Nil when the device has
	// none; older agents never send it and older servers ignore it.
	Neighbors *NeighborTables `json:"neighbors,omitempty"`
	// NeighborErrors: why the neighbour tables couldn't be read, when nothing at all was read.
	// Sent here rather than as an errors-only Neighbors, which a server from before #121 would
	// take as empty tables and delete the MAC and ARP rows it holds. Older servers ignore it.
	NeighborErrors map[string]string `json:"neighbor_errors,omitempty"`
}

// NeighborTables is a device's neighbour tables, raw: the server does all the parsing and
// matching (App\Services\Neighbors\NeighborTables), so the agent only knows which OIDs to read.
// Walks is column OID -> row index -> value and Scalars OID -> value. A binary octet string (a
// chassis MAC, a CDP address) is sent as "hex:<hex>", since raw bytes don't survive JSON.
// RouterOS is the rows of /ip/neighbor/print for a RouterOS-API device.
// RouterOSFdb and RouterOSArp are /interface/bridge/host/print and /ip/arp/print (#106), for
// placing hosts without LLDP; older servers ignore them. The SNMP equivalents ride in Walks.
type NeighborTables struct {
	Walks       map[string]map[string]string `json:"walks,omitempty"`
	Scalars     map[string]string            `json:"scalars,omitempty"`
	RouterOS    []map[string]string          `json:"routeros,omitempty"`
	RouterOSFdb []map[string]string          `json:"routeros_fdb,omitempty"`
	RouterOSArp []map[string]string          `json:"routeros_arp,omitempty"`
	// Errors: the tables that couldn't be read this pass and why (#121), keyed lldp, cdp, fdb or
	// arp. The server keeps what it stored for a failed table instead of emptying it, and shows
	// the reason on the device. Older servers ignore it.
	Errors map[string]string `json:"errors,omitempty"`
}

// RouterOSFacts is the raw RouterOS-API facts the server needs to derive model/serial/version/geo.
// Kept raw so the MikroTik-specific parsing stays server-side (CaptureDeviceFacts).
type RouterOSFacts struct {
	Version      string `json:"version,omitempty"`
	BoardName    string `json:"board_name,omitempty"`     // /system/routerboard board-name
	Model        string `json:"model,omitempty"`          // /system/routerboard model
	ResBoardName string `json:"res_board_name,omitempty"` // /system/resource board-name (fallback)
	Serial       string `json:"serial,omitempty"`
	Architecture string `json:"architecture,omitempty"`
	CPU          string `json:"cpu,omitempty"`
	CPUCount     int    `json:"cpu_count,omitempty"`
	CPUFreq      int    `json:"cpu_frequency,omitempty"`
	TotalMemory  uint64 `json:"total_memory,omitempty"`
	Uptime       string `json:"uptime,omitempty"`
	Location     string `json:"location,omitempty"`
}

// DiscoveredIface is one row of the ifTable/ifXTable. OperUp is a pointer so "not reported"
// stays distinct from down.
type DiscoveredIface struct {
	IfIndex   int    `json:"if_index"`
	Name      string `json:"name,omitempty"`  // ifName, else ifDescr
	Descr     string `json:"descr,omitempty"` // ifDescr
	SpeedMbps int    `json:"speed_mbps,omitempty"`
	OperUp    *bool  `json:"oper_up"`
}

// DeviceFacts is the raw SNMP facts the server needs to derive vendor/model/serial/geo. Kept raw
// on purpose so all the vendor-specific parsing lives server-side (CaptureDeviceFacts).
type DeviceFacts struct {
	SysDescr    string   `json:"sys_descr,omitempty"`
	SysLocation string   `json:"sys_location,omitempty"`
	UptimeTicks *uint64  `json:"uptime_ticks,omitempty"`
	MemKb       *uint64  `json:"mem_kb,omitempty"`
	EntModels   []string `json:"ent_models,omitempty"`
	EntSerials  []string `json:"ent_serials,omitempty"`
	// MIKROTIK-MIB mtxrLicVersion, read only for a RouterOS sysDescr: older builds leave the
	// version out of sysDescr (GH #60). An older server ignores it.
	MtxrVersion string `json:"mtxr_version,omitempty"`
}

// MetricsResult is one device's cpu/mem/temp reading. Each field is a pointer so an
// unread metric marshals as null (not 0) and the server stores it as "not reported".
//
// The device page extras: UptimeS, the load per processor, and the storage entries. Storage is
// deliberately not omitempty: nil (null) means it wasn't read, an empty slice ([]) means it was
// read and the device has none, which lets the server drop entries that went away.
//
// Wireless RF (signal/snr/ccq/clients) is never omitted either: null is "no radio / not read"
// and the server stores it like the central poller does. An agent from before RF support sends
// none of the keys, which the server takes as "leave the stored values alone".
type MetricsResult struct {
	DeviceID        int            `json:"device_id"`
	CPUPct          *float64       `json:"cpu_pct"`
	MemUsedPct      *float64       `json:"mem_used_pct"`
	TempC           *float64       `json:"temp_c"`
	UptimeS         *uint64        `json:"uptime_s,omitempty"`
	CPUs            []CPULoad      `json:"cpus,omitempty"`
	Storage         []StorageEntry `json:"storage"`
	SignalDbm       *float64       `json:"signal_dbm"`
	SnrDb           *float64       `json:"snr_db"`
	CcqPct          *float64       `json:"ccq_pct"`
	WirelessClients *int           `json:"wireless_clients"`
}

// Wireless is one device's RF reading, filled into a MetricsResult.
type Wireless struct {
	SignalDbm, SnrDb, CcqPct *float64
	Clients                  *int
}

// Empty is true when nothing was read.
func (w Wireless) Empty() bool {
	return w.SignalDbm == nil && w.SnrDb == nil && w.CcqPct == nil && w.Clients == nil
}

// SetWireless copies an RF reading onto the result.
func (m *MetricsResult) SetWireless(w Wireless) {
	m.SignalDbm, m.SnrDb, m.CcqPct, m.WirelessClients = w.SignalDbm, w.SnrDb, w.CcqPct, w.Clients
}

// CPULoad is one processor's load: the hrProcessorLoad row index over SNMP, the core number
// over the RouterOS API.
type CPULoad struct {
	Index   int     `json:"index"`
	LoadPct float64 `json:"load_pct"`
}

// StorageEntry is one raw hrStorageTable row (or a RouterOS memory / disk figure). Kept raw like
// the facts: Type is the hrStorageType OID (or already a type name, "ram"/"flash", from RouterOS),
// Size and Used are in allocation units of Units bytes. The server filters and converts.
type StorageEntry struct {
	Key   string `json:"key"`
	Descr string `json:"descr"`
	Type  string `json:"type,omitempty"`
	Units int64  `json:"units"`
	Size  int64  `json:"size"`
	Used  int64  `json:"used"`
}

type PingResult struct {
	DeviceID int      `json:"device_id"`
	Up       bool     `json:"up"`
	RttMs    *float64 `json:"rtt_ms,omitempty"`    // average round-trip over the replies (nil when down)
	LossPct  *float64 `json:"loss_pct,omitempty"`  // percent of probes that got no reply
	JitterMs *float64 `json:"jitter_ms,omitempty"` // mean absolute rtt change between replies
}

// FlowResult is one interface's throughput. OperUp and the port rates (per second, from the
// agent's own counter deltas) are optional: the rates are only there on a cycle that read the
// port counters, and an older agent sends none of them.
type FlowResult struct {
	InterfaceID int      `json:"interface_id"`
	InBps       float64  `json:"in_bps"`
	OutBps      float64  `json:"out_bps"`
	OperUp      *bool    `json:"oper_up,omitempty"`
	PktsIn      *float64 `json:"pkts_in,omitempty"`
	PktsOut     *float64 `json:"pkts_out,omitempty"`
	ErrorsIn    *float64 `json:"errors_in,omitempty"`
	ErrorsOut   *float64 `json:"errors_out,omitempty"`
	DiscardsIn  *float64 `json:"discards_in,omitempty"`
	DiscardsOut *float64 `json:"discards_out,omitempty"`
}

// SetPortRate fills the rate field for a PortStats name (pkts_in, errors_out, ...).
func (f *FlowResult) SetPortRate(name string, v *float64) {
	switch name {
	case "pkts_in":
		f.PktsIn = v
	case "pkts_out":
		f.PktsOut = v
	case "errors_in":
		f.ErrorsIn = v
	case "errors_out":
		f.ErrorsOut = v
	case "discards_in":
		f.DiscardsIn = v
	case "discards_out":
		f.DiscardsOut = v
	}
}
