// Shared domain types mirroring the API resources (App\Http\Resources\*).

/** What the SPA must do about passkeys right after a password login. */
export type PasskeyStage = 'verified' | 'challenge' | 'enrol' | 'none';

/**
 * A feature a restricted operator can be let into beyond the maps (App\Support\RestrictedPermissions),
 * granted to them or to a restricted group they're in.
 */
export type RestrictedPermission = 'outages';

/** The signed-in operator. */
export interface AuthUser {
    id: number;
    name: string;
    email: string;
    is_admin: boolean;
    restricted?: boolean; // GitHub #28: confined to granted maps
    permissions?: RestrictedPermission[]; // features they may use: all unless restricted, then only those granted
    can_view_outages?: boolean; // false for a restricted operator without the outages grant
    passkey_required?: boolean; // passkeys mandatory fleet-wide
    has_passkey?: boolean;
    passkey_exempt?: boolean;
    passkey_stage?: PasskeyStage; // drives the post-login enrol / 2FA gate
    passkey_recovery_codes_left?: number; // one-time codes saved for a lost passkey
    sso?: boolean; // linked to a single sign-on identity
    has_password?: boolean; // false = created by SSO: signs in with SSO only, no password to change
}

/**
 * A row in the operator roster. The API shapes this by the *viewer\'s* tier -
 * an admin sees `email`/`created_at`, a normal operator gets only `id`/`name`/`is_admin`.
 */
export interface Operator {
    id: number;
    name: string;
    is_admin: boolean;
    restricted?: boolean;
    map_ids?: number[];
    group_ids?: number[]; // named groups (GitHub #28), admin view only
    permissions?: RestrictedPermission[]; // features granted while restricted, admin view only
    passkey_exempt?: boolean; // excluded from a mandatory-passkey rule (wallboard/kiosk)
    email?: string;
    created_at?: string;
    // Single sign-on + account state (admin view only).
    sso?: boolean; // linked to an SSO identity - the admin role is re-synced from the provider at each sign-in
    has_password?: boolean; // false = SSO-only account
    sso_last_login_at?: string | null;
    disabled?: boolean;
    disabled_reason?: 'admin' | 'sso' | null;
}

/**
 * A named operator group (GitHub #28). `restricted` means members only see `map_ids` (and their
 * sub-maps); otherwise it's read-only on everything. Admin-only.
 */
export interface OperatorGroup {
    id: number;
    name: string;
    description: string | null;
    restricted: boolean;
    permissions: RestrictedPermission[]; // features its members get while the group is restricted
    map_ids: number[];
    user_ids: number[];
}

export type PollMethod = 'snmp' | 'routeros' | 'none';
export type DeviceStatus = 'up' | 'down' | 'unknown';
export type DeviceType = 'router' | 'switch' | 'ap' | 'server' | 'internet' | 'unknown';

export interface Device {
    id: number;
    name: string;
    alias?: string | null; // friendly name for the map card, in place of the hostname (GitHub #53)
    mgmt_ip: string | null; // null = a static map object (no IP, never polled)
    ping_source: string | null; // local address the up/down ping is sent FROM; null = global default
    poll_method: PollMethod;
    monitored: boolean; // false = polling paused (no throughput/metrics collected)
    status: DeviceStatus;
    last_change: string | null;
    map_x: number;
    map_y: number;
    latitude: number | null; // geo overlay position (the device's own coords)
    longitude: number | null;
    geo_source: 'manual' | 'address' | 'snmp' | null;
    // What the device's own SNMP / RouterOS location advertises (null = no coords in it), kept
    // even under a manual pin so it can be handed back to it (GitHub #22).
    snmp_latitude: number | null;
    snmp_longitude: number | null;
    // Site placement: assigning a site places the device at it without copying coordinates.
    site_id: number | null;
    site_name: string | null;
    site_source: 'manual' | 'import' | 'nearest' | null;
    // Effective coords for the geo map (GitHub #21): own, else the site's, else inherited from
    // the uplink parent.
    geo_latitude: number | null;
    geo_longitude: number | null;
    geo_inherited: boolean;
    credential_id: number | null;
    ssh_credential_id: number | null; // dedicated SSH cred for backups (separate from poll cred)
    routeros_credential_id: number | null; // optional RouterOS-API cred beside SNMP (OSPF, trunk members, looking glass, syslog setup)
    agent_id: number | null;
    // NOC-console metadata.
    device_type: DeviceType;
    icon: string | null; // operator glyph override (deviceIcons key); null = auto
    icon_color: string | null; // hex; tints the glyph
    parent_device_id: number | null;
    parent_name: string | null;
    /** Maps this device is placed on (0 = hidden from every map). Only on list/show payloads. */
    maps_count?: number;
    vendor: string | null;
    model: string | null;
    serial: string | null;
    units_kind?: 'ha' | 'chassis' | null; // several boxes behind this one address
    cpu: string | null;
    ram_bytes: number | null;
    arch: string | null;
    uptime_seconds: number | null;
    uptime_at: string | null;
    // Firmware upgrade tracking.
    os_version: string | null;
    latest_version: string | null;
    upgrade_status: UpgradeStatus | null;
    upgrade_message: string | null;
    upgrade_at: string | null;
    // Automatic syslog setup (FR-43). Older servers leave these out.
    syslog_setup_status?: 'pending' | 'configured' | 'failed' | null;
    syslog_setup_message?: string | null;
    syslog_setup_at?: string | null;
    up_to_date: boolean;
    // Interface-discovery visibility.
    discovery_error: string | null;
    poll_error?: string | null; // why the last SNMP / API poll failed (#106)
    neighbor_error?: string | null; // which neighbour / MAC tables the last discovery couldn't read (#121)
    discovered_at: string | null;
    // Resource metrics (latest poll) - the map tile can show any of these. Null = not
    // read (unsupported OID / never polled), never treated as zero.
    cpu_pct: number | null;
    mem_used_pct: number | null;
    temp_c: number | null;
    metrics_at: string | null;
    /** Per-processor load from the last poll. Only on the single device read (GET /devices/{id}). */
    cpu_loads?: CpuLoad[];
    signal_dbm: number | null;
    snr_db: number | null;
    ccq_pct: number | null;
    wireless_clients: number | null;
    ospf_neighbors: number | null;
    rtt_ms: number | null;
    loss_pct: number | null;
    ping_at: string | null;
    // Latency quality thresholds for the internet/upstream card (ms). Null = UI default.
    latency_good_ms: number | null;
    latency_bad_ms: number | null;
    // Config-backup mirror - last Rusted run, cached on the device.
    backup_enabled: boolean;
    backup_driver: string | null;
    backup_status: BackupStatus | null;
    backup_message: string | null;
    backup_at: string | null;
    backup_commit: string | null;
    // Paired with the CMR controller; null = not a CMR device. Refreshed by the minute sync.
    cmr: DeviceCmr | null;
}

export interface DeviceCmr {
    device_id: string;
    mac: string | null;
    board: string | null;
    os: string | null;
    connected: boolean;
    remote_addr: string | null; // source IP of its last connection - a NAT address if it's behind one
    first_seen: string | null;
    last_seen: string | null;
}

/** Outcome of the last config-backup run. `null` on a device = never backed up. */
export type BackupStatus = 'pending' | 'ok' | 'unchanged' | 'failed';

/** Backup still running -> show a spinner (mirrors UPGRADE_IN_PROGRESS). */
export const BACKUP_IN_PROGRESS: ReadonlySet<BackupStatus> = new Set(['pending']);

/**
 * Rusted backup drivers offered in the inspector (mirrors App\Support\RustedDrivers::ALL).
 * The label is what an operator sees; the value is the Rusted driver name.
 */
export const RUSTED_DRIVERS: { value: string; label: string }[] = [
    { value: 'mikrotik_routeros', label: 'MikroTik RouterOS' },
    { value: 'cisco_ios', label: 'Cisco IOS' },
    { value: 'cisco_nxos', label: 'Cisco Nexus (NX-OS)' },
    { value: 'cisco_asa', label: 'Cisco ASA' },
    { value: 'juniper_junos', label: 'Juniper Junos' },
    { value: 'arista_eos', label: 'Arista EOS' },
    { value: 'fortinet', label: 'Fortinet' },
    { value: 'vyos', label: 'VyOS' },
    { value: 'generic', label: 'Generic' },
];

/** One stored config version (a git commit of the device's config file). */
export interface BackupVersion {
    commit: string;
    date: string;
    subject: string;
}

/** Automatic-backup schedule (App\Support\BackupSchedule). */
export type BackupFrequency = 'hourly' | 'every_6h' | 'every_12h' | 'daily' | 'weekly';
export interface BackupScheduleConfig {
    enabled: boolean;
    frequency: BackupFrequency;
    hour: number;
    weekday: number;
    last_run_at: string | null;
}

/** One row of a device\'s backup history (proxied from Rusted). */
export interface BackupHistoryEntry {
    started_at: string | null;
    finished_at: string | null;
    status: string;
    message: string | null;
    bytes: number | null;
    commit: string | null;
}

export type UpgradeStatus =
    | 'queued'
    | 'checking'
    | 'downloading'
    | 'rebooting'
    | 'done'
    | 'up_to_date'
    | 'failed';

/** Upgrade still running -> show a spinner. */
export const UPGRADE_IN_PROGRESS: ReadonlySet<UpgradeStatus> = new Set([
    'queued',
    'checking',
    'downloading',
    'rebooting',
]);

export interface NetworkInterface {
    id: number;
    device_id: number;
    if_index: number;
    name: string;
    description: string | null;
    oper_status: 'up' | 'down' | null; // link state from the last poll; null = not reported yet
    speed_mbps: number | null; // physical port capacity, read-only from SNMP
    ospf_cost: number | null; // OSPF outbound metric (RouterOS API), null if not OSPF
    util_in: number | null; // per-port utilisation % (vs speed_mbps) - inspector only
    util_out: number | null;
    bps_in: number | null; // latest raw throughput (bits/sec) - the live signal link util derives from
    bps_out: number | null;
    // SFP / fibre optical power in dBm. Null = no module, copper port, or not readable.
    optical_rx_dbm: number | null;
    optical_tx_dbm: number | null;
    optical_at: string | null;
    // Port rates per second from the last counter read, null until two reads have landed.
    pkts_in?: number | null;
    pkts_out?: number | null;
    errors_in?: number | null;
    errors_out?: number | null;
    discards_in?: number | null;
    discards_out?: number | null;
    // Trunks (LACP groups, bonds): whether this is one, whether its member list can be trusted to
    // include members that are down, and the trunk this port is in.
    is_aggregate?: boolean;
    members_complete?: boolean | null;
    aggregate_interface_id?: number | null;
    trunk_seen_up_at?: string | null; // when a trunk was first seen up, null = never
    expected_members?: number | null; // how many members should be up, null = all of them
}

export interface Link {
    id: number;
    a_device_id: number;
    // Interface ends are null for a ping-only device (no interfaces) - the link then
    // draws device-to-device and takes its throughput from whichever end has one.
    a_interface_id: number | null;
    b_device_id: number;
    b_interface_id: number | null;
    // The node side each end attaches to (React Flow handle id); null = auto/floating.
    a_handle: string | null;
    b_handle: string | null;
    media_type: LinkMediaType | null;
    a_interface: NetworkInterface | null;
    b_interface: NetworkInterface | null;
    // Per-link bandwidth override + resolved effective speed per direction.
    // bw_* null = derive from the slowest end; eff_* is the value util% is computed against.
    bw_ab_mbps: number | null;
    bw_ba_mbps: number | null;
    eff_ab_mbps: number | null;
    eff_ba_mbps: number | null;
}

// Settings - editable engine tunables (mirrors Settings::effective()).
export interface EngineSetting {
    key: string;
    value: number;
    label: string;
    min: number;
    max: number;
    /** 0 is also allowed (outside min..max) and means off. */
    zero_off?: boolean;
    /** A line shown under the field. */
    hint?: string | null;
    /** The Settings tab that shows it. */
    section?: 'engine' | 'geomap';
}

// A credential for the Settings screen - secrets are never returned (CredentialResource).
export interface Credential {
    id: number;
    name: string;
    type: 'snmp' | 'routeros' | 'ssh';
    api_port: number;
    has_secret: boolean;
    has_private_key: boolean;
    device_count: number;
    // SNMP version + non-secret v3 USM params (passphrases are never returned).
    snmp_version: '1' | '2c' | '3' | null;
    snmp_sec_name: string | null;
    snmp_sec_level: 'noAuthNoPriv' | 'authNoPriv' | 'authPriv' | null;
    snmp_auth_protocol: string | null;
    snmp_priv_protocol: string | null;
}

// Update check - this install's version vs the latest GitHub release.
export interface UpdateStatus {
    current: string;
    latest: string | null;
    update_available: boolean;
    url: string | null;
    checked_at: string;
}

// Remote agents / probes.
export interface Agent {
    id: number;
    name: string;
    status: 'enrolled' | 'online' | 'offline';
    last_seen_at: string | null;
    version: string | null;
    platform: string | null;
    latency_ms: number | null; // current link latency (hub keepalive RTT); null when not live
    outdated: boolean; // agent version is behind the server (agent tracks the server version)
    // Remote upgrade: possible from here? if not, why; the version it would go to; the last attempt.
    can_upgrade?: boolean;
    upgrade_blocker?: string | null;
    upgrade_target?: string | null;
    upgrade?: AgentUpgrade | null;
    device_count: number;
    subnet_count: number;
}

export interface AgentUpgrade {
    status: 'queued' | 'sent' | 'downloading' | 'restarting' | 'done' | 'failed' | 'rolled_back';
    version: string | null;
    message: string | null;
    at: string | null;
}

// Multiple maps. Named NetworkMap to avoid clashing with JS Map.
export interface NetworkMap {
    id: number;
    name: string;
    parent_map_id: number | null;
    is_default: boolean;
    position: number;
    device_count: number;
    leaflet_enabled: boolean;
    ping_interval: number | null; // per-map up/down ping cadence (s); null = global
}

export interface MapPosition {
    device_id: number;
    x: number;
    y: number;
}

export interface InterMapLink {
    id: number;
    local_device_id: number;
    remote_device_id: number;
    remote_device_name: string | null;
    remote_map_id: number | null;
    remote_map_name: string | null;
    bps: number | null; // busiest throughput across the link (bits/sec)
    util: number | null; // busiest util% (null when no speed known)
    portal_x: number | null; // saved portal position on this map (null = auto-placed)
    portal_y: number | null;
}

// Physical medium a link can be tagged with, for map styling (GitHub #9).
export type LinkMediaType = 'fiber' | 'ethernet' | 'wireless' | 'other';

// A child map placed as a node on an overview/parent map.
export interface ChildMapNode {
    id: number;
    name: string;
    node_x: number | null;
    node_y: number | null;
    device_count: number;
}

// A manual, device-less link between two child-map nodes on a canvas.
export interface MapLink {
    id: number;
    map_id: number;
    a_map_id: number;
    b_map_id: number;
    a_handle: string | null;
    b_handle: string | null;
    media_type: LinkMediaType | null;
    label: string | null;
}

// A free-text note / label placed on a map.
export type MapNoteSize = 'sm' | 'md' | 'lg';
export interface MapNote {
    id: number;
    map_id: number;
    text: string;
    x: number;
    y: number;
    color: string | null; // text colour; null = theme default
    background: string | null; // panel colour; null = theme default
    size: MapNoteSize | null; // null = md
    latitude?: number | null; // where it sits on the geo map (GitHub #52); null = not there
    longitude?: number | null;
}

// An image in the library (GitHub #53): a device icon ("img:<id>") or a picture placed on maps.
export interface ImageAsset {
    id: number;
    name: string;
    mime: string;
    version: string;
    width: number; // natural size, px
    height: number;
}

// A library image placed on a map. Height follows the image's aspect ratio.
export interface MapImage {
    id: number;
    map_id: number;
    x: number;
    y: number;
    width: number;
    asset: ImageAsset | null;
}

// Aggregated count of real device links crossing between two child maps on an overview.
export interface ChildDeviceLink {
    a_map_id: number;
    b_map_id: number;
    count: number;
}

export interface MapDetail {
    id: number;
    name: string;
    parent_map_id: number | null;
    leaflet_enabled: boolean;
    positions: MapPosition[];
    inter_map_links: InterMapLink[];
    child_maps: ChildMapNode[];
    child_device_links: ChildDeviceLink[];
    map_links: MapLink[];
    map_notes: MapNote[];
    map_images?: MapImage[]; // GitHub #53
    // Only on the public wallboard payload (GitHub #37). The logged-in canvas reads the background
    // from its own endpoint instead, so editing it never touches this object.
    background?: MapBackground | null;
}

/** A map's custom background image and where it sits on the canvas, in flow coordinates (GitHub #37). */
export interface MapBackground {
    version: string; // changes on every upload; part of the image URL
    mime: string;
    width: number; // natural size, px
    height: number;
    x: number;
    y: number;
    scale: number;
    opacity: number; // 0..1
    tile: boolean; // repeat across the whole canvas instead of placing it once (GitHub #53)
}

// Alerting.
export type AlertConditionType =
    | 'device_down'
    | 'high_util'
    | 'low_throughput'
    | 'interface_down'
    | 'upgrade_failed'
    | 'new_discovery'
    | 'backup_failed'
    | 'high_metric'
    | 'probe_down'
    | 'probe_slow'
    | 'agent_down'
    | 'optical_power'
    | 'poll_failed'
    | 'syslog_match'
    | 'connection_health'
    | 'site_health'
    | 'trunk_ports'
    | 'device_units';

// Service probes (GitHub #19): HTTP/TCP checks attached to a device.
export type ProbeKind = 'http' | 'tcp';

export interface Probe {
    id: number;
    device_id: number;
    name: string;
    kind: ProbeKind;
    enabled: boolean;
    interval_s: number;
    timeout_ms: number;
    fail_threshold: number;
    config: {
        url?: string;
        method?: 'GET' | 'HEAD' | 'POST';
        expect_status?: string;
        expect_body?: string;
        verify_tls?: boolean;
        host?: string;
        port?: number;
    };
    status: DeviceStatus;
    latency_ms: number | null;
    message: string | null;
    cert_expires_at: string | null;
    checked_at: string | null;
}

export interface ProbeTestResult {
    up: boolean;
    latency_ms: number | null;
    message: string | null;
    cert_expires_at: string | null;
}

// Custom graphs (GitHub #28): a saved chart of any number of series.
export type GraphMetric = 'rate' | 'util';
export type GraphDirection = 'in' | 'out';
export type GraphSource = 'interface' | 'sensor' | 'ping' | 'probe';
export type GraphSeriesFormat = 'rate' | 'util' | 'ms' | 'value';

// One plotted series. `source` selects which of the id fields apply.
export interface GraphSeriesDef {
    source: GraphSource;
    interface_id?: number;
    direction?: GraphDirection;
    sensor_id?: number;
    device_id?: number;
    probe_id?: number;
    label?: string; // editor display label (the chart computes its own when no `name` override)
    name?: string | null; // custom series name shown on the chart; null = the computed label
    color?: string | null; // optional line/fill colour; null = the palette default
}

// How a graph is drawn. Any graph without a `style` inherits the house default (settings/graph-style).
// color_mode: 'group' shares one palette colour across an interface's in + out (out drawn dashed),
// 'series' gives every series its own colour so none hide under another.
export type GraphColorMode = 'group' | 'series';
export interface GraphStyle {
    fill: boolean;
    stacked: boolean;
    color_mode: GraphColorMode;
}

// The house default style, plus the series colour palette (assigned in order, wraps when a graph
// has more series than colours). The palette lives only at the house level; per-graph a series
// pins its own colour via GraphSeriesDef.color.
export interface GraphStyleDefaults extends GraphStyle {
    palette: string[];
}

export interface GraphConfig {
    metric: GraphMetric;
    series: GraphSeriesDef[];
    show_total: boolean;
    style?: GraphStyle | null;
}

export interface Graph {
    id: number;
    name: string;
    config: GraphConfig;
}

// A resolved series ready to draw: the backend has already worked out its label + how to format it.
export interface GraphDataSeries {
    label: string;
    format: GraphSeriesFormat;
    unit: string | null;
    dashed: boolean;
    group: string; // series sharing a group (e.g. an interface's in/out) share a colour
    color?: string | null; // per-series override; null = the palette colour for its group
    values: (number | null)[];
}

export interface GraphData {
    /** The window actually served, unix seconds (older servers don't send it). */
    from?: number;
    to?: number;
    buckets: string[];
    metric: GraphMetric;
    series: GraphDataSeries[];
    total: (number | null)[] | null;
}

export type DeviceMetricKey = 'cpu' | 'mem' | 'temp' | 'latency' | 'loss';

/** One side (include or exclude) of a combination scope. Empty lists don't restrict. */
export interface ScopeRule {
    device_types?: DeviceType[];
    map_ids?: number[];
    submaps?: boolean; // also the maps under the listed ones (off by default)
    device_ids?: number[];
}

/**
 * Targeting - which devices an alert policy, maintenance window or custom sensor covers. Either the
 * original single choice (`type` + its field), or combinations: `include` (types OR'd, maps OR'd,
 * types AND maps, listed devices added) minus `exclude` (anything matching any of it). Saved scopes
 * may be either; the editor always writes combinations, with `type: 'combination'` (lib/scope.ts).
 * App\Support\DeviceScope.
 */
export interface AlertScope {
    type?: 'all' | 'device_type' | 'map' | 'devices' | 'combination';
    device_type?: DeviceType;
    map_id?: number;
    device_ids?: number[];
    include?: ScopeRule;
    exclude?: ScopeRule;
}

/** What a trunk_ports policy would report right now (POST /alert-policies/trunk-preview). */
export interface TrunkAlertPreview {
    watched: number; // trunks in use that it covers
    faults: {
        interface_id: number;
        name: string;
        description: string | null;
        device_id: number;
        device_name: string;
        up: number;
        total: number;
        expected: number;
        level: 'warning' | 'critical';
    }[];
}

/** What a scope covers right now (POST /scopes/preview). */
export interface ScopePreview {
    all: boolean;
    count: number;
    total: number;
    sample: { id: number; name: string }[];
}

/** A custom SNMP sensor definition (user-defined OID polled on the in-scope devices). */
export type SensorMode = 'get' | 'walk';
export type SensorAgg = 'sum' | 'avg' | 'max' | 'min' | 'count';

export interface Sensor {
    id: number;
    name: string;
    oid: string;
    mode: SensorMode;
    agg: SensorAgg | null;
    unit: string | null;
    divisor: number;
    scope: AlertScope;
    enabled: boolean;
    on_face: boolean; // show the current reading as a label on the device's map card
}

/** One "show on device face" reading, drawn as a label on a device's map card (GitHub #40). */
export interface FaceSensorReading {
    name: string;
    value: number;
    unit: string | null;
}

/** The current value of one custom sensor on one device. */
export interface DeviceSensorReading {
    sensor_id: number;
    name: string;
    unit: string | null;
    value: number | null;
    read_at: string;
}

/** A scheduled maintenance window - suppresses alerts for its scope while active. */
export interface MaintenanceWindow {
    id: number;
    name: string;
    starts_at: string | null;
    ends_at: string | null;
    scope: AlertScope;
    enabled: boolean;
    active: boolean;
}

/**
 * Which interfaces an interface-level policy watches (interface_down, per-interface
 * low_throughput). Mirrors App\Support\InterfaceFilter. Missing = every port.
 */
export interface AlertInterfaceFilter {
    mode: 'all' | 'linked' | 'match' | 'selected';
    match?: string; // comma separated globs, eg "sfp*, vlan*"
    interface_ids?: number[];
}

export interface AlertPolicyParams {
    threshold?: number;
    duration_minutes?: number;
    suppress_dependent?: boolean;
    metric?: DeviceMetricKey;
    target?: 'links' | 'interfaces'; // low_throughput only
    interfaces?: AlertInterfaceFilter;
    // optical_power: Rx or Tx, fire below or above, the line in dBm.
    optical?: 'rx' | 'tx';
    bound?: 'below' | 'above';
    dbm?: number;
    // syslog_match (FR-42): what to look for, and the burst settings.
    pattern?: string;
    match?: 'text' | 'regex';
    severity?: number; // 0-7: this severity or worse
    program?: string;
    min_count?: number;
    quiet_minutes?: number;
    notify_recovery?: boolean;
    // Trial run: record the alerts as shadow events, deliver nothing.
    shadow?: boolean;
    // connection_health: how far above usual counts.
    latency_margin_ms?: number;
    latency_margin_pct?: number;
    latency_ratio?: number;
    loss_pct?: number;
    loss_critical_pct?: number;
    loss_ratio?: number;
    flap_drops?: number;
    upstream_grace_minutes?: number;
    // device_units: what to tell about (all of it unless false), and how long every unit must be
    // fine before a failover closes. 0 = when the first unit is active again.
    units?: Partial<Record<'down' | 'change' | 'standby' | 'link', boolean>>;
    failover_close_minutes?: number;
    // site_health: restarts that count, and how much slower than the rest of the site.
    restart_count?: number;
    restart_hours?: number;
    segment_margin_ms?: number;
    segment_margin_pct?: number;
}

export interface AlertPolicy {
    id: number;
    name: string;
    condition: AlertConditionType;
    condition_label: string;
    params: AlertPolicyParams;
    scope: AlertScope;
    /** Take devices over from a fleet-wide policy for the same condition: null = automatic. */
    overrides_fleet_wide: boolean | null;
    enabled: boolean;
    transport_ids: number[];
    /** List only: how many of its alerts are firing now. */
    firing_count?: number;
    /** List only: what the scope covers now (devices matched, a few names, listed devices by id). */
    coverage?: ScopeCoverage;
}

export interface ScopeCoverage {
    matched: number;
    total: number;
    sample: string[];
    device_names: Record<string, string>;
}

export type TransportType = 'email' | 'slack' | 'teams' | 'messenger' | 'webhook' | 'discord' | 'telegram' | 'pagerduty' | 'nocgenie';

/** Email has short, plain and rich; Teams and Discord have card and summary. */
export type MessageFormat = 'short' | 'plain' | 'rich' | 'card' | 'summary';

export interface MessageOptions {
    short_max_length?: number | null;
    empty_subject?: boolean;
    /** Discord: who a new alert pings, `here` or a role's id. */
    mention?: string | null;
}

export interface AlertTransport {
    id: number;
    name: string;
    type: TransportType;
    enabled: boolean;
    /** Email, Teams and Discord only; null sends the one-line message. */
    format: MessageFormat | null;
    /** null uses the built-in template. */
    alert_template_id: number | null;
    message_options: MessageOptions | null;
}

/** One message: a one-line subject and short line (plain text) and a Markdown body, all Liquid. */
export interface AlertTemplatePart {
    subject: string;
    body: string;
    short: string;
}

/** `general` is always there; a version keyed by an alert condition replaces it for that kind. */
export interface AlertTemplateContent {
    versions: Partial<Record<'general' | AlertConditionType, { alert: AlertTemplatePart; recovery: AlertTemplatePart }>>;
}

export interface AlertTemplate {
    id: number;
    name: string;
    description: string | null;
    content: AlertTemplateContent;
    transports_count: number;
    updated_at: string | null;
}

export interface AlertEvent {
    id: number;
    policy_id: number;
    policy_name: string | null;
    condition: string | null;
    status: 'firing' | 'resolved';
    device_id: number | null; // the device the alert is about; null for agents and the like
    message: string;
    cause: string | null; // e.g. provider, saturated, path_change, flapping, port_speed, failover
    evidence: Record<string, unknown> | null; // the numbers behind the alert, for its graphs
    root_event_id: number | null; // the upstream alert this one is grouped under
    shadow: boolean; // recorded by a policy on trial, never delivered
    delivered: boolean;
    breach_started_at: string | null;
    fired_at: string;
    resolved_at: string | null;
    acknowledged_at: string | null;
    acknowledged_by_name: string | null;
}

// Outage timeline - mirrors OutageResource.
export interface Outage {
    id: number;
    device_id: number;
    device_name: string | null;
    device_alias: string | null;
    device_ip: string | null; // the device's management IP now, not at the time of the outage
    // What the row's device icon (DeviceGlyph, as on the map) is drawn from.
    device_type: DeviceType;
    device_vendor: string | null;
    device_model: string | null;
    device_icon: string | null; // custom icon key, null = automatic
    device_icon_color: string | null;
    device_maps: { id: number; name: string }[]; // maps it's on that this operator can open
    started_at: string;
    ended_at: string | null;
    duration_s: number | null;
    ongoing: boolean;
    cause: string | null;
}

/** Outages page time ranges (App\Support\OutageWindow::RANGES). */
export type OutageRange = '1h' | '2h' | '4h' | '6h' | '12h' | '24h' | '1w' | '2w' | '1mo' | '2mo' | '3mo' | '6mo';

/** A histogram segment: a map branch, a device type, "other" or "none" (not on a map). */
export interface OutageHistogramGroup {
    key: string;
    label: string;
    map_id: number | null;
    type: DeviceType | null;
    devices: number; // distinct devices in this group over the whole range
}

export interface OutageHistogram {
    range: OutageRange;
    group_by: 'map' | 'type';
    from: string;
    to: string;
    bucket_s: number;
    groups: OutageHistogramGroup[];
    // Distinct devices that went down in each bar; counts by group key (each device in one group).
    buckets: { start: string; end: string; total: number; counts: Record<string, number> }[];
}

// Live throughput event (App\Events\InterfaceUtilUpdated) - coalesced across devices.
// Port-list extras on a live interface frame (App\Services\Polling\LiveInterfaceFrame). Each is only
// there when it changed, a missing key means keep what you have.
export interface InterfacePortExtras {
    oper_status?: 'up' | 'down';
    pkts_in?: number;
    pkts_out?: number;
    errors_in?: number;
    errors_out?: number;
    discards_in?: number;
    discards_out?: number;
    optical_rx_dbm?: number;
    optical_tx_dbm?: number;
}

export interface InterfaceUtilFrame extends InterfacePortExtras {
    interface_id: number;
    util_in: number | null;
    util_out: number | null;
    speed_mbps?: number | null; // left off `ports` entries
    bps_in: number | null;
    bps_out: number | null;
    // Older servers repeated these per interface; they're on the device frame.
    device_id?: number;
    status?: DeviceStatus;
}

// An alert started firing or a firing one resolved (GitHub #22) - drives the map-screen popup for a
// port going down and the live count on the Alerts nav item.
export interface AlertStateChangedPayload {
    id: number;
    state: 'firing' | 'resolved';
    condition: AlertConditionType | null;
    message: string;
    device_id: number | null;
    interface_id: number | null; // set for a port-level alert (interface down, optical, per-port throughput)
}

export interface InterfaceUtilUpdatedPayload {
    // `interfaces` are link ends (what the map draws). `ports` are the rest of a device someone has
    // open (device page / inspector), for the port lists only; a frame can carry just those, with
    // `interfaces` empty, when a big device is split to fit.
    devices: { device_id: number; status: DeviceStatus; interfaces: InterfaceUtilFrame[]; ports?: InterfaceUtilFrame[] }[];
    device_count: number;
    interface_count: number;
}

// Recent history - a bucketed sample point from the history endpoint.
export interface InterfaceSample {
    ts: string;
    util_in: number | null;
    util_out: number | null;
    bps_in: number | null;
    bps_out: number | null;
}

// Which resource a device's map tile shows. 'throughput' = busiest-interface util
// (the default, unchanged); the rest come from the device-metrics pipeline.
export type TileMetric = 'throughput' | 'cpu' | 'mem' | 'temp';

export interface CpuLoad {
    index: number; // the cpu history family's key (hrDeviceIndex, or the core number over RouterOS)
    load_pct: number;
}

// Live device-metrics event (App\Events\DeviceMetricsUpdated) - coalesced across devices.
export interface DeviceMetricsFrame {
    device_id: number;
    cpu_pct: number | null;
    mem_used_pct: number | null;
    temp_c: number | null;
    signal_dbm: number | null;
    snr_db: number | null;
    ccq_pct: number | null;
    wireless_clients: number | null;
    ospf_neighbors: number | null;
    // Device page extras (App\Services\Polling\LiveDeviceFrame), only there when the poll read them.
    uptime_seconds?: number;
    cpu_loads?: CpuLoad[];
    storage?: true; // storage was read this tick, refetch the list if it's on screen
}

// A device's uptime went backwards (App\Events\DeviceRebooted).
export interface DeviceRebootedPayload {
    device_id: number;
    name: string;
    booted_at: string;
    previous_uptime_s: number | null;
}

export interface DeviceMetricsUpdatedPayload {
    devices: DeviceMetricsFrame[];
    device_count: number;
}

// Live ping latency/loss (internet card), coalesced across devices - mirrors metrics.
export interface DeviceLatencyFrame {
    device_id: number;
    rtt_ms: number | null;
    loss_pct: number | null;
}

export interface DeviceLatencyUpdatedPayload {
    devices: DeviceLatencyFrame[];
    device_count: number;
}

// Recent history - a bucketed cpu/mem/temp point from the device metric-samples endpoint.
export interface DeviceMetricSample {
    ts: string;
    cpu_pct: number | null;
    mem_used_pct: number | null;
    temp_c: number | null;
    signal_dbm: number | null;
    snr_db: number | null;
    ccq_pct: number | null;
    wireless_clients: number | null;
    ospf_neighbors: number | null;
}

export interface DevicePingSample {
    ts: string;
    rtt_ms: number | null;
    loss_pct: number | null;
    jitter_ms: number | null;
}

// Auto-discovery - mirrors SubnetResource / DiscoveryCandidateResource.
export type DiscoveryStatus = 'new' | 'approved' | 'ignored';

/** One end of a suggested link (GitHub #85). The interface is null when the port couldn't be matched. */
export interface LinkSuggestionEnd {
    device_id: number;
    device_name: string;
    interface_id: number | null;
    interface_name: string | null;
}

/** A link neighbour discovery (LLDP / CDP / MNDP) thinks exists, waiting to be accepted. */
export interface LinkSuggestion {
    id: number;
    a: LinkSuggestionEnd;
    b: LinkSuggestionEnd;
    protocol: 'lldp' | 'cdp' | 'mndp' | 'fdb';
    status: 'new' | 'ignored';
    first_seen_at: string;
    last_seen_at: string;
}

export interface Subnet {
    id: number;
    cidr: string;
    label: string | null;
    enabled: boolean;
    scan_interval_s: number;
    last_scanned_at: string | null;
    scanning: boolean; // a sweep is running right now (user-triggered or scheduled)
    // Live sweep progress streamed by a remote agent; null when not scanning / central sweeps.
    scan_total: number | null;
    scan_swept: number | null;
    scan_found: number | null;
    agent_id: number | null; // scanned by a remote agent when set, else centrally
    map_id: number | null; // devices added from this range go on this map; null = the default map
    placement: SubnetPlacement; // which edge of that map they're lined up along
    placement_fill: SubnetFill; // fill gaps in that edge's column/row, or start a new one
}

/** Where on its map a device added from discovery goes (App\Support\MapPlacement). */
export type SubnetPlacement = 'right' | 'left' | 'bottom' | 'top';
/** gaps: the first free slot in the outermost column/row; new: a new column/row beyond everything. */
export type SubnetFill = 'gaps' | 'new';

export interface DiscoveryCandidate {
    id: number;
    ip: string;
    agent: { id: number; name: string | null } | null; // agent whose sweep found it; null = central
    target_map?: { id: number; name: string } | null; // where Add puts it (its subnet's map, else the default)
    target_placement?: { placement: SubnetPlacement; placement_fill: SubnetFill } | null; // the Add dialog's starting choice
    status: DiscoveryStatus;
    sysname: string | null;
    detected_method: PollMethod | null;
    matched_credential_id: number | null;
    // Every credential that authenticated against the host (poll + SSH), for tags in the queue.
    matched_credentials: { id: number; name: string; type: 'snmp' | 'routeros' | 'ssh' }[];
    // 'cmr' = paired with the CMR controller (no credential needed); mac/board/os come from it.
    source: 'scan' | 'cmr';
    mac: string | null;
    board: string | null;
    os: string | null;
    first_seen: string | null;
    last_seen: string | null;
}
