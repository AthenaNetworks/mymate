<?php

return [

    // Where engine logs (pollers/discovery/loop) go. Point at 'stack'/'stderr'/etc.
    // to reroute without touching code. See App\Support\EngineLog + config/logging.php.
    'log_channel' => env('MYMATE_LOG_CHANNEL', 'mymate'),

    // Graphs in alert emails.
    'alert_graphs' => [
        // Path to the resvg binary that turns them into PNG. Null = auto-detect (/usr/local/bin,
        // /usr/bin). Without it, emails link to the graphs instead.
        'resvg' => env('MYMATE_RESVG_PATH'),
        // The most graphs drawn per minute. In a large outage the emails after that link to them.
        'per_minute' => (int) env('MYMATE_ALERT_GRAPHS_PER_MINUTE', 60),
    ],

    // Up/down loop (fping). interval in seconds; timeout in ms.
    'ping' => [
        // Path to the fping >=5.5 binary. Null = auto-detect (common sbin/bin locations, then
        // PATH). Set explicitly if fping lives somewhere unusual. Resolving by absolute path
        // matters because php-fpm (web requests) often runs with a PATH that omits
        // /usr/local/sbin, where the from-source fping is installed.
        'fping' => env('MYMATE_FPING_PATH'),
        // Source address to ping FROM (fping -S). Empty = the OS default route. Set this to a
        // WAN/VRF-bound local address to test reachability along a specific path (GitHub #11).
        'source' => env('MYMATE_PING_SOURCE', ''),
        'interval' => (int) env('MYMATE_PING_INTERVAL', 5),
        'timeout_ms' => (int) env('MYMATE_PING_TIMEOUT_MS', 500),
        'retries' => (int) env('MYMATE_PING_RETRIES', 1),
        // fping -i: ms between successive targets. fping's own default (~10ms) paces sends so
        // hard that a fleet of a thousand-odd devices (a Dude import, say) trips the process
        // timeout and never gets a status (GH #61). 1 sweeps tens of thousands of hosts in
        // seconds and is measurably more accurate (fewer late replies missed). Set it to null
        // to go back to fping's default.
        'interval_ms' => env('MYMATE_PING_INTERVAL_MS', 1) !== null ? (int) env('MYMATE_PING_INTERVAL_MS', 1) : null,
        // Hard wall-clock cap (s) on a single fping process. A sweep that can't finish in time
        // is killed: the hosts that replied are marked up, the rest keep their status, and a
        // warning is logged. Raise the shards, or this, in step with fleet size.
        'process_timeout' => (int) env('MYMATE_PING_PROCESS_TIMEOUT', 30),
        // Shard the up/down sweep into N parallel ping jobs by crc32(device_id) % shards, so no
        // single fping has to cover the whole fleet. 1 = one sweep (small installs). Raise it
        // with the fleet AND raise the ping worker count (MYMATE_PING_PROCESSES) to match.
        'shards' => (int) env('MYMATE_PING_SHARDS', 1),
        // Probes per host per sweep. >1 gives a real per-sweep loss % and jitter (min/max
        // RTT spread) for the latency graphs; 1 is lightest (loss is then 0/100 per sweep,
        // still averaged into a real % on read). fping sends them in parallel.
        'count' => (int) env('MYMATE_PING_COUNT', 3),
        // Gap between the per-host probes (ms) when count > 1 - keeps a multi-probe sweep snappy.
        'period_ms' => (int) env('MYMATE_PING_PERIOD_MS', 300),
        // How often (s) to persist a latency/loss history sample + refresh the live rtt/loss
        // columns. The up/down status flip still happens every sweep; only the trend write is
        // throttled to keep the fast sweep cheap.
        'history_interval' => (int) env('MYMATE_PING_HISTORY_INTERVAL', 60),
        // Consecutive missed sweeps before a device flips to `down`. 1 = flip on the first miss
        // (original behaviour). Higher tolerates transient packet loss - important at scale,
        // where a device that drops one reply shouldn't alarm. Recovery is always immediate
        // (one reply -> up). At the default 5s interval, 3 = ~15s of solid misses before down.
        'fail_threshold' => max(1, (int) env('MYMATE_PING_FAIL_THRESHOLD', 3)),
    ],

    // Live MTR traces (the device inspector's Trace button).
    'trace' => [
        // Path to the mtr binary. Null = auto-detect (common bin/sbin locations, then PATH).
        // Set explicitly if mtr lives somewhere unusual.
        'mtr' => env('MYMATE_MTR_PATH'),
    ],

    // The Tools page (ping, trace, subnet sweep, port scan, subnet calc, bgp.tools lookup).
    // Every tool streams its output into Redis for the browser to poll, same as a live trace.
    'tools' => [
        // Largest subnet a single sweep will enumerate, as a prefix length. /22 = 1024 hosts.
        // Anything bigger is rejected up front - a sweep has to finish inside the job timeout,
        // and nobody wants one operator kicking off a /8 ping storm from the poller box.
        'max_sweep_hosts' => (int) env('MYMATE_TOOLS_MAX_SWEEP_HOSTS', 1024),
        // Per-connection timeout (ms) for the TCP connect scan (port map + optional sweep ports).
        // A refused port answers instantly; this only bounds how long a filtered/dropped port
        // is waited on before it's called closed.
        'connect_timeout_ms' => (int) env('MYMATE_TOOLS_CONNECT_TIMEOUT_MS', 700),
        // How many TCP connects a scan has in flight at once. Higher finishes a wide port list
        // faster but opens that many sockets from this box; keep it civil on a shared server.
        'connect_concurrency' => (int) env('MYMATE_TOOLS_CONNECT_CONCURRENCY', 64),
        // Hard cap on how many ports one port-scan request may probe, so a caller can't ask for
        // all 65535 and pin the box. The "common ports" default list is well under this.
        'max_ports' => (int) env('MYMATE_TOOLS_MAX_PORTS', 1024),
        // NetBIOS node-status lookups during a sweep (UDP 137). Off = skip them (some networks
        // firewall 137 and the per-host wait just adds latency for nothing).
        'netbios' => (bool) env('MYMATE_TOOLS_NETBIOS', true),
        'netbios_timeout_ms' => (int) env('MYMATE_TOOLS_NETBIOS_TIMEOUT_MS', 700),
        // bgp.tools whois lookup (their port-43 interface). Host/port rarely need changing.
        'bgp' => [
            'host' => env('MYMATE_TOOLS_BGP_HOST', 'bgp.tools'),
            'port' => (int) env('MYMATE_TOOLS_BGP_PORT', 43),
            'timeout' => (int) env('MYMATE_TOOLS_BGP_TIMEOUT', 6),
            // How long (minutes) to cache a lookup. bgp.tools ask that their data not be hammered;
            // the same IP/ASN rarely changes AS within an hour.
            'cache_minutes' => (int) env('MYMATE_TOOLS_BGP_CACHE_MINUTES', 60),
        ],
        // DNS lookup (FR-44): seconds to wait for each answer from the resolver.
        'dns' => [
            'timeout' => (float) env('MYMATE_TOOLS_DNS_TIMEOUT', 3),
        ],
        // WHOIS / RDAP lookup (FR-44): seconds to wait for IANA, a registry or a WHOIS server.
        'whois' => [
            'timeout' => (int) env('MYMATE_TOOLS_WHOIS_TIMEOUT', 8),
        ],
        // NTP check (FR-44): seconds to wait for each of the 3 samples.
        'ntp' => [
            'timeout' => (float) env('MYMATE_TOOLS_NTP_TIMEOUT', 2),
        ],
    ],

    // Interface throughput loop. intervals in seconds.
    'poll' => [
        'interval' => (int) env('MYMATE_POLL_INTERVAL', 12),
        // How often the loop re-runs interface discovery (names/capacity change rarely).
        'discover_interval' => (int) env('MYMATE_DISCOVER_INTERVAL', 600),
        // How often SNMP devices get their port packet / error / discard counters read (s).
        // It's ten more OIDs per port so it runs slower than the octets. The RouterOS API
        // hands the same counters over with every tick at no extra cost, so this doesn't
        // apply there. Remote agents follow the same cadence.
        'port_stats_interval' => (int) env('MYMATE_PORT_STATS_INTERVAL', 60),
        // Some devices (Cisco IOS-XE) only refresh their SNMP octet counters every 20-30s. A read
        // where both counters haven't moved since the last one, less than this many seconds ago,
        // is taken as "not refreshed yet" and skipped instead of read as 0 (GitHub #55).
        'counter_stale_window' => (int) env('MYMATE_COUNTER_STALE_WINDOW', 60),

        // Scale-out: throughput work is sharded into N batch jobs by
        // crc32(device_id) % shards, each guarded by a per-shard overlap lock.
        // Tune UP for large fleets - more shards = smaller batches = more parallel
        // poll workers, AND smaller per-shard broadcasts (see `broadcast` below -
        // each shard's linked-interface total is what actually gets chunked into
        // WS messages). Rule of thumb: shards ~ devices x p95_poll_seconds / interval.
        // If `poll: batch complete` log lines show `broadcast_bytes` regularly
        // approaching `broadcast.max_bytes_per_event`, or a `poll: device broadcast
        // frame exceeds byte budget` warning appears, that's the signal to add more
        // shards (spreads links across more, smaller batches) - not just to grow
        // the byte/interface caps below.
        'shards' => (int) env('MYMATE_POLL_SHARDS', 16),

        'broadcast' => [
            'enabled' => (bool) env('MYMATE_BROADCAST_UTIL', true),
            // Two independent caps on one coalesced util event - whichever is hit
            // first ends the current chunk. Interfaces are already narrowed to
            // link-bound ones only ( / P7's "narrows broadcasts to
            // link-bound interfaces"), but neither cap here is redundant:
            'max_interfaces_per_event' => (int) env('MYMATE_BROADCAST_MAX_IFACES', 500),
            // ...is a cheap sanity bound, but doesn't actually protect against
            // Reverb's `max_message_size`/`max_request_size` (config/reverb.php,
            // both default 10,000 bytes) - measured ~166 bytes/interface in
            // production, so 500 interfaces (~83,000 bytes) is 8x over the real
            // limit. This byte cap is the real protection, sized well under half
            // of Reverb's 10,000-byte default: Pusher's protocol re-embeds our
            // payload as an *escaped JSON string* inside its own envelope, so the
            // raw json_encode() size of our array understates the actual wire size
            // Reverb measures - the generous margin absorbs that escaping overhead
            // plus the envelope itself without needing to model Pusher's internal
            // wire format precisely (which would be fragile against SDK changes).
            'max_bytes_per_event' => (int) env('MYMATE_BROADCAST_MAX_BYTES', 6000),
        ],
    ],

    // Devices that are several boxes behind one address (UnitReader): which makes can be, by
    // sysObjectID, and where each one lists its units.
    'units' => [
        'object_ids' => [
            '1.3.6.1.4.1.12356.101' => 'ha',          // FortiGate
            '1.3.6.1.4.1.11.2.3.7' => 'chassis',      // HP / Aruba switches: one is under .11, a VSF stack under .8
        ],
        'fortigate' => [
            'mode' => '.1.3.6.1.4.1.12356.101.13.1.1.0',   // fgHaSystemMode: 1 standalone, 2 active-active, 3 active-passive
            'units' => '.1.3.6.1.4.1.12356.101.13.2.1.1',  // fgHaStatsEntry
            'serial' => '.1.3.6.1.4.1.12356.100.1.1.1.0',  // fnSysSerial, of whichever unit answers
        ],
        'vsf' => [ // HP-VSF-VC-MIB
            'topology' => '.1.3.6.1.4.1.11.2.14.11.5.1.116.1.1.4.0',
            'members' => '.1.3.6.1.4.1.11.2.14.11.5.1.116.1.3.1',
            'port_status' => '.1.3.6.1.4.1.11.2.14.11.5.1.116.1.5.1.1', // by ifIndex, 1 = up
        ],
    ],

    // SNMP throughput driver. Short timeout so a filtered port fails fast.
    'snmp' => [
        'timeout_us' => (int) env('MYMATE_SNMP_TIMEOUT_US', 1_000_000), // 1s
        'retries' => (int) env('MYMATE_SNMP_RETRIES', 1),
        // Most OIDs in one GET PDU for the per-port counter reads, keeps a reply comfortably
        // under a 1500 byte packet.
        'get_chunk' => (int) env('MYMATE_SNMP_GET_CHUNK', 40),
        // Numeric OIDs (no MIBs needed). ifXTable = 64-bit HC counters + ifHighSpeed (Mbps).
        'oids' => [
            'if_descr' => '.1.3.6.1.2.1.2.2.1.2',
            'if_name' => '.1.3.6.1.2.1.31.1.1.1.1',
            // Trunk members, read at discovery (App\Services\Trunks\TrunkReader).
            'if_type' => '.1.3.6.1.2.1.2.2.1.3',
            'if_stack_status' => '.1.3.6.1.2.1.31.1.2.1.3', // index higher.lower ifIndex
            'lag_port_attached' => '.1.2.840.10006.300.43.1.2.1.1.13', // dot3adAggPortAttachedAggID
            'if_alias' => '.1.3.6.1.2.1.31.1.1.1.18', // operator-set port description (ifAlias)
            'if_high_speed' => '.1.3.6.1.2.1.31.1.1.1.15',
            'if_hc_in_octets' => '.1.3.6.1.2.1.31.1.1.1.6',
            'if_hc_out_octets' => '.1.3.6.1.2.1.31.1.1.1.10',
            // 32-bit ifTable octets, only read when the HC ones aren't there (SNMPv1 can't carry
            // Counter64 at all, which is every airOS box). They wrap, see RateCalculator.
            'if_in_octets' => '.1.3.6.1.2.1.2.2.1.10',
            'if_out_octets' => '.1.3.6.1.2.1.2.2.1.16',
            'if_oper_status' => '.1.3.6.1.2.1.2.2.1.8', // ifOperStatus (1=up) - per-port up/down
            // Port counters for errors/discards/packets, read by GET per known ifIndex on the
            // slower port_stats_interval. Errors and discards only exist as Counter32.
            'if_in_discards' => '.1.3.6.1.2.1.2.2.1.13',
            'if_in_errors' => '.1.3.6.1.2.1.2.2.1.14',
            'if_out_discards' => '.1.3.6.1.2.1.2.2.1.19',
            'if_out_errors' => '.1.3.6.1.2.1.2.2.1.20',
            'if_hc_in_ucast_pkts' => '.1.3.6.1.2.1.31.1.1.1.7',
            'if_hc_in_mcast_pkts' => '.1.3.6.1.2.1.31.1.1.1.8',
            'if_hc_in_bcast_pkts' => '.1.3.6.1.2.1.31.1.1.1.9',
            'if_hc_out_ucast_pkts' => '.1.3.6.1.2.1.31.1.1.1.11',
            'if_hc_out_mcast_pkts' => '.1.3.6.1.2.1.31.1.1.1.12',
            'if_hc_out_bcast_pkts' => '.1.3.6.1.2.1.31.1.1.1.13',
            // Packet fallback when the HC packet columns don't answer (v1, or a box without
            // them): unicast + non-unicast from the ifTable, Counter32 so they wrap.
            'if_in_ucast_pkts' => '.1.3.6.1.2.1.2.2.1.11',
            'if_in_nucast_pkts' => '.1.3.6.1.2.1.2.2.1.12',
            'if_out_ucast_pkts' => '.1.3.6.1.2.1.2.2.1.17',
            'if_out_nucast_pkts' => '.1.3.6.1.2.1.2.2.1.18',
            // Uptime for the metrics tick: hrSystemUptime (the host) is preferred over
            // sysUpTime (the SNMP agent, which also resets when snmpd restarts).
            'hr_system_uptime' => '.1.3.6.1.2.1.25.1.1.0',

            // system group - used by discovery to identify a responder and
            // by CaptureDeviceFacts for vendor/uptime/type.
            'sys_name' => '.1.3.6.1.2.1.1.5.0',
            'sys_location' => '.1.3.6.1.2.1.1.6.0', // operator-set location (may carry [lat, lng])
            'sys_object_id' => '.1.3.6.1.2.1.1.2.0',
            'sys_descr' => '.1.3.6.1.2.1.1.1.0',
            'mtxr_lic_version' => '.1.3.6.1.4.1.14988.1.1.4.4.0', // MIKROTIK-MIB mtxrLicVersion: the RouterOS version
            'sys_uptime' => '.1.3.6.1.2.1.1.3.0',
            // Hardware inventory (CaptureDeviceFacts): ENTITY-MIB model/serial (cross-vendor)
            // + host-resources total RAM.
            'ent_model' => '.1.3.6.1.2.1.47.1.1.1.1.13',  // entPhysicalModelName (walk; chassis row)
            'ent_serial' => '.1.3.6.1.2.1.47.1.1.1.1.11', // entPhysicalSerialNum (walk; chassis row)
            'hr_memory' => '.1.3.6.1.2.1.25.2.2.0',        // hrMemorySize (KWords/KB of physical RAM)
        ],
    ],

    // Links. When neither end of a link reports an interface speed (e.g. RouterOS returns 0
    // for ifSpeed/ifHighSpeed over SNMP), fall back to this effective speed so the link still
    // colours by load instead of staying neutral. A per-link bandwidth override always wins.
    'links' => [
        'default_speed_mbps' => (int) env('MYMATE_LINK_DEFAULT_SPEED_MBPS', 1000),
    ],

    // Reading a device's neighbour and MAC tables after discovery (#85, #106), in its own job on
    // the `poll` queue (ReadNeighborsJob). The bridge forwarding table and the ARP cache get a
    // longer SNMP timeout than polling: a MikroTik CCR2004 or RB5009 takes about 9s to start
    // answering the bridge table, so polling's 1s gave up every time (#121). LLDP and CDP keep
    // polling's timeout. No new walk starts after `budget` seconds; the job's own timeout is that
    // plus one failed slow walk (timeout x (retries + 1)) plus 10s, 85s with these defaults, and
    // must stay under the redis queue's retry_after (90s, config/queue.php).
    'neighbors' => [
        'mac_timeout' => (int) env('MYMATE_NEIGHBORS_MAC_TIMEOUT', 15), // seconds
        'mac_retries' => (int) env('MYMATE_NEIGHBORS_MAC_RETRIES', 1),
        'budget' => (int) env('MYMATE_NEIGHBORS_BUDGET', 45), // seconds
        // Neighbour history: the device page's Neighbors tab keeps every LLDP / CDP / MNDP neighbour a
        // device reports, with when it was first and last seen. One no longer reported is kept this many
        // days, so a moved or unplugged cable stays visible for a while; 0 keeps them forever.
        'history_days' => max(0, (int) env('MYMATE_NEIGHBOR_HISTORY_DAYS', 30)),
    ],

    // Site-to-site backhaul liveness (GitHub #94). A link's state is derived from its bound
    // interfaces; `role` on the link says where the circuit is *supposed* to be, these numbers
    // decide when the map says it isn't there any more.
    'site_links' => [
        'liveness' => [
            // Poll intervals without a fresh sample before the link reads `unknown` (not `up`).
            // Never less than poll.counter_stale_window plus one interval.
            'stale_after' => (int) env('MYMATE_SITE_LINK_STALE_AFTER', 3),
            // Either direction at or above this % of capacity reads `degraded` (amber, not red).
            'degraded_util' => (float) env('MYMATE_SITE_LINK_DEGRADED_UTIL', 85),
            // Per-second error rate (in or out) at either end that also reads `degraded`.
            'degraded_errors_per_s' => (float) env('MYMATE_SITE_LINK_DEGRADED_ERRORS', 5),
        ],
    ],

    // Geographic map overlay (GitHub #11). Raster tiles are loaded straight from the tile
    // provider by the browser, so its host is added to the CSP img-src (SecurityHeaders).
    'map' => [
        // Leaflet raster tile URL template ({z}/{x}/{y}). Empty string disables the geo overlay.
        'tile_url' => env('MYMATE_MAP_TILE_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
        // Attribution the provider requires (shown on the map).
        'tile_attribution' => env('MYMATE_MAP_TILE_ATTRIBUTION', '(c) OpenStreetMap contributors'),
        // Space-separated hosts allowed in the CSP img-src so the browser can fetch tiles.
        'tile_csp_hosts' => env('MYMATE_MAP_TILE_CSP_HOSTS', 'https://*.tile.openstreetmap.org https://tile.openstreetmap.org'),
        // Address -> lat/lng geocoder, proxied server-side (fixed trusted host, like the
        // update check). Empty disables address lookup; drag-drop still works.
        'geocoder_url' => env('MYMATE_MAP_GEOCODER_URL', 'https://nominatim.openstreetmap.org/search'),
        // Custom background image per logical map (GitHub #37): max upload size (KB) and the
        // largest side (px) we'll accept, so a 30k-pixel scan can't stall every browser that opens it.
        // This is the largest ordinary upload, and the shipped nginx configs size their default
        // client_max_body_size (20m) for it: raise that too if you raise this past ~19 MB.
        'background_max_kb' => (int) env('MYMATE_MAP_BACKGROUND_MAX_KB', 10240),
        'background_max_px' => (int) env('MYMATE_MAP_BACKGROUND_MAX_PX', 16384),
        // The image library (device icons, pictures on maps, GitHub #53): smaller limits, these
        // are icons and logos.
        'image_max_kb' => (int) env('MYMATE_MAP_IMAGE_MAX_KB', 2048),
        'image_max_px' => (int) env('MYMATE_MAP_IMAGE_MAX_PX', 4096),
        // Inter-map portals (the cards for links that lead to a device on another map). Every map
        // page opens with this: "hidden" or "false" hides them, anything else shows them. A stopgap
        // until there's a Settings page entry for it.
        // (env() hands back a real false for "false", hence the === false checks.)
        'portals_default' => (($v = env('MYMATE_MAP_PORTALS_DEFAULT', 'shown')) === false
            || in_array(strtolower(trim((string) $v)), ['hidden', 'false'], true)) ? 'hidden' : 'shown',
        // Whether the map toolbar offers the show/hide portals toggle. Off ("false", "0", "no",
        // "off") pins every user to the default above. The choice isn't remembered: a reload
        // returns to the default.
        'portals_toggle' => ! (($v = env('MYMATE_MAP_PORTALS_TOGGLE', true)) === false
            || in_array(strtolower(trim((string) $v)), ['false', '0', 'no', 'off'], true)),
    ],

    // The Geo map page (/geo).
    'geomap' => [
        // How often the Geo page re-reads the whole device feed (seconds), as a backup to live
        // updates: it catches what isn't broadcast (new or deleted devices, other people's pins
        // and renames). 0 turns it off. Admin-editable (Settings > Geo map).
        'refresh_interval' => (int) env('MYMATE_GEOMAP_REFRESH_INTERVAL', 180),
        // How long a pin or cluster pulses when a device goes down or recovers live, in ms. Kept
        // to 300-6000 (anything outside is pulled to the nearest end); 0 turns pulses off for
        // everyone. Each browser's Pulse button can still turn them off for that browser.
        'alert_pulse_ms' => (int) env('MYMATE_GEOMAP_ALERT_PULSE_MS', 2100),
        // The closest the map zooms by itself: picking a device from search, clicking a cluster,
        // going to coordinates. Devices still grouped at this zoom are fanned out instead of
        // zooming further. Zooming by hand still goes to the map's limit (19). Kept to 10-19.
        'auto_zoom_max' => (int) env('MYMATE_GEOMAP_AUTO_ZOOM_MAX', 16),
    ],

    // Public wallboard embedding (GitHub #15). Default origins allowed to frame /wall/{token} in an
    // iframe, space or comma separated (eg "https://intranet.example.com https://*.example.org").
    // Empty = no embedding. Admins override this in Settings > Security (App\Support\WallEmbedSettings);
    // App\Support\FrameAncestors documents what's accepted. Never affects any other page.
    'wall' => [
        'frame_ancestors' => env('MYMATE_WALL_FRAME_ANCESTORS', ''),
    ],

    // Update check: compare this install's version against the latest GitHub release so
    // the console can flag when a newer version is out. The version comes from
    // MYMATE_VERSION (stamped by the packaged build) or the repo-root VERSION file.
    'update' => [
        'enabled' => (bool) env('MYMATE_UPDATE_CHECK', true),
        'repo' => env('MYMATE_UPDATE_REPO', 'AthenaNetworks/mymate'),
        'version' => env('MYMATE_VERSION'),
        // How long to cache the latest-release lookup (hours) - GitHub isn't hit per request.
        'cache_hours' => (int) env('MYMATE_UPDATE_CACHE_HOURS', 12),
    ],

    // Authentication policy. The default for whether passkeys (WebAuthn) are mandatory; the live
    // value is operator-editable (App\Support\AuthSettings, overrides this). Passkeys need a secure
    // origin (HTTPS), so this only makes sense on an HTTPS instance.
    'auth' => [
        'passkey_required' => (bool) env('MYMATE_PASSKEY_REQUIRED', false),
    ],

    // Reverse proxies allowed to say who the client is (X-Forwarded-For): addresses or CIDR
    // ranges, comma-separated. The client address drives the sign-in rate limit and the audit
    // log, so the header is ignored from any other peer (App\Http\Middleware\
    // IgnoreUntrustedForwardedFor). Loopback covers a Cloudflare Tunnel or a proxy on this box;
    // a proxy on another host or in another container has to be listed, or every operator
    // behind it shares its address. `*` trusts every peer (only safe when nothing but your
    // proxy can reach this instance).
    'trusted_proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('MYMATE_TRUSTED_PROXIES', '127.0.0.1,::1')),
    ))),

    // Default look of the custom graphs (App\Support\GraphSettings overrides this in-app; each
    // graph can override again in its own config.style). The palette is assigned to series in
    // order and wraps when a graph has more series than colours; a series can still pin its own
    // colour (config.series.*.color).
    'graphs' => [
        'style' => [
            'fill' => (bool) env('MYMATE_GRAPH_FILL', false),
            'stacked' => (bool) env('MYMATE_GRAPH_STACKED', false),
            // 'group' = an interface's in + out share a colour (out dashed); 'series' = every
            // series gets its own colour so none hide under another.
            'color_mode' => env('MYMATE_GRAPH_COLOR_MODE', 'group'),
            // Validated categorical default (matches GRAPH_PALETTE in the frontend chart).
            'palette' => ['#3987e5', '#d95926', '#199e70', '#c98500', '#d55181', '#008300', '#9085e9', '#e66767'],
        ],
    ],

    // Device resource metrics - CPU / memory / temperature. Polled on their own
    // (slower) cadence than throughput; latest values cached on the device row and
    // trend samples appended to device_metric_samples. Off by env if you don't want it.
    'device_metrics' => [
        'enabled' => (bool) env('MYMATE_DEVICE_METRICS', true),
        // Seconds between metric polls. Slower than throughput - cpu/mem/temp move
        // gradually and the SNMP walks (hrProcessorLoad, hrStorage) aren't free.
        'interval' => (int) env('MYMATE_DEVICE_METRICS_INTERVAL', 30),
        'broadcast' => (bool) env('MYMATE_BROADCAST_METRICS', true),

        // Per-vendor SNMP OID profiles. Picked by a case-insensitive substring match on
        // the device's detected `vendor` (CaptureDeviceFacts), falling back to `default`
        // (host-resources MIB) for anything unmatched. Each profile declares how to read
        // each metric; unsupported metrics are just left null.
        //
        //   cpu_walk    walk this column and average the numeric values -> cpu %
        //   cpu_oids    GET these scalars, first numeric wins -> cpu %
        //   mem         'hrstorage' (host-MIB storage, RAM row) | 'cisco' (pool used/free)
        //   mem_*_walk  used/free columns for the 'cisco' strategy
        //   temp_oids   GET these scalars, take the max -> temp (÷ temp_divisor)
        //   temp_walk   walk this column, take the max -> temp (÷ temp_divisor)
        //   optical_rx_walk / optical_tx_walk   SFP optical power columns keyed by ifIndex
        //               (divided by optical_divisor -> dBm); optional optical_name_walk gives each row's
        //               port name, which is matched first (safer if the index isn't the ifIndex)
        'profiles' => [
            'mikrotik' => [
                'cpu_walk' => '.1.3.6.1.2.1.25.3.3.1.2',   // hrProcessorLoad
                'mem' => 'hrstorage',
                // mtxrHlProcessorTemperature, then board temperature (whichever answers).
                // RouterOS reports these health temperatures in tenths of a degree C
                // (e.g. 440 -> 44.0C), so scale by 10.
                'temp_oids' => ['.1.3.6.1.4.1.14988.1.1.3.11.0', '.1.3.6.1.4.1.14988.1.1.3.10.0'],
                'temp_divisor' => 10,
                // Wireless (MIKROTIK-MIB): count the registration table (one row per associated
                // station) for client count; station signal strength for a CPE. SNR/CCQ over
                // SNMP aren't standardised on RouterOS - the RouterOS API path fills those in.
                //
                // The RouterOS 7 wifi stack (wifi-qcom, 7.13+) isn't in the legacy mtxrWl tables,
                // it has its own mtxrWifiRegistrationTable (mtxrWifi.4, in the 7.19 MIB). We walk its
                // signal column for both the row count and the average client signal. It has no
                // SNR or CCQ columns at all. wifiwave2 (7.12 and older) and wifi CAPsMAN remote
                // caps aren't reliably in there (the old CAPsMAN mtxrWlCMRtab reads 0 on wifi
                // CAPsMAN), so for those the RouterOS API poll method is the way to get RF.
                'clients_walk' => [
                    '.1.3.6.1.4.1.14988.1.1.1.2.1.3', // mtxrWlRtabStrength (legacy, per client)
                    '.1.3.6.1.4.1.14988.1.1.21.4.1.6', // mtxrWifiRegistrationSignal (wifi, per client)
                ],
                'signal_oids' => ['.1.3.6.1.4.1.14988.1.1.1.1.1.4'], // mtxrWlStatStrength (station mode)
                'signal_walk' => ['.1.3.6.1.4.1.14988.1.1.21.4.1.6'], // mtxrWifiRegistrationSignal, dBm
                // SFP optical power (GitHub #11) from mtxrOpticalTable, one row per port with a
                // module, indexed by ifIndex. Power is in thousandths of a dBm (-5123 -> -5.123).
                'optical_rx_walk' => '.1.3.6.1.4.1.14988.1.1.19.1.1.10', // mtxrOpticalRxPower
                'optical_tx_walk' => '.1.3.6.1.4.1.14988.1.1.19.1.1.9',  // mtxrOpticalTxPower
                'optical_name_walk' => '.1.3.6.1.4.1.14988.1.1.19.1.1.2', // mtxrOpticalName
                'optical_divisor' => 1000,
            ],
            // Ubiquiti airMAX (UBNT-AirMAX-MIB, enterprise 41112.1.4). RF is read from both the
            // per-station table (an AP -> averaged across its clients) and the radio's own
            // wlstat row (a CPE/station -> the link to its AP); whichever has data wins. airMAX
            // exposes CCQ but not SNR. cpu/mem via the host MIB (airOS is Linux-based).
            'ubiquiti' => [
                'cpu_walk' => '.1.3.6.1.2.1.25.3.3.1.2',   // hrProcessorLoad
                'mem' => 'hrstorage',
                'temp_oids' => [],
                'temp_divisor' => 1,
                'signal_walk' => [
                    '.1.3.6.1.4.1.41112.1.4.7.1.3', // ubntStaSignal (AP: per-client dBm)
                    '.1.3.6.1.4.1.41112.1.4.5.1.5', // ubntWlStatSignal (CPE: link dBm)
                ],
                'ccq_walk' => [
                    '.1.3.6.1.4.1.41112.1.4.7.1.6', // ubntStaCcq (AP: per-client %)
                    '.1.3.6.1.4.1.41112.1.4.5.1.7', // ubntWlStatCcq (CPE: %)
                ],
                'clients_value_walk' => ['.1.3.6.1.4.1.41112.1.4.5.1.15'], // ubntWlStatStaCount
            ],
            // Cambium ePMP (CAMBIUM-PMP80211-MIB, enterprise 17713.21). Station (SM) RF is a
            // scalar; the AP exposes per-SM RSSI/SNR tables and a connected-station count.
            // Both are wired so the one profile covers an SM and an AP. cpu/mem via the host MIB.
            'cambium' => [
                'cpu_walk' => '.1.3.6.1.2.1.25.3.3.1.2',   // hrProcessorLoad
                'mem' => 'hrstorage',
                'temp_oids' => [],
                'temp_divisor' => 1,
                'signal_oids' => ['.1.3.6.1.4.1.17713.21.1.2.3.0'],   // SM RSSI (dBm)
                'signal_walk' => ['.1.3.6.1.4.1.17713.21.1.2.30.1.4'], // AP: connectedSTAULRSSI per SM
                'snr_oids' => ['.1.3.6.1.4.1.17713.21.1.2.18.0'],     // SM SNR (dB)
                'snr_walk' => ['.1.3.6.1.4.1.17713.21.1.2.30.1.6'],    // AP: connectedSTAULSNR per SM
                'clients_value_walk' => ['.1.3.6.1.4.1.17713.21.1.2.10'], // cambiumAPNumberOfConnectedSTA
            ],
            'cisco' => [
                'cpu_oids' => ['.1.3.6.1.4.1.9.9.109.1.1.1.1.7.1'], // cpmCPUTotal5minRev
                'mem' => 'cisco',
                'mem_used_walk' => '.1.3.6.1.4.1.9.9.48.1.1.1.5',   // ciscoMemoryPoolUsed
                'mem_free_walk' => '.1.3.6.1.4.1.9.9.48.1.1.1.6',   // ciscoMemoryPoolFree
                'temp_walk' => '.1.3.6.1.4.1.9.9.13.1.3.1.3',       // ciscoEnvMonTemperatureValue
                'temp_divisor' => 1,
            ],
            // Host-resources MIB - net-snmp/Linux/Windows servers and anything that
            // implements it. No portable temperature OID, so temp stays null here.
            'default' => [
                'cpu_walk' => '.1.3.6.1.2.1.25.3.3.1.2',   // hrProcessorLoad
                'mem' => 'hrstorage',
                'temp_oids' => [],
                'temp_divisor' => 1,
            ],
        ],

        // host-MIB storage columns for the 'hrstorage' memory strategy - walk descr to
        // find the physical-RAM row, then used/size. Swap/virtual/cached rows are skipped.
        'hrstorage' => [
            // hrStorageEntry: the whole row walked in one go (type, descr, units, size, used),
            // which feeds both the memory % and the per-entry storage list. The column OIDs
            // below are the fallback for an agent that won't walk the entry.
            'entry' => '.1.3.6.1.2.1.25.2.3.1',
            'type' => '.1.3.6.1.2.1.25.2.3.1.2',   // hrStorageType
            'units' => '.1.3.6.1.2.1.25.2.3.1.4',  // hrStorageAllocationUnits (bytes)
            'descr' => '.1.3.6.1.2.1.25.2.3.1.3',  // hrStorageDescr
            'size' => '.1.3.6.1.2.1.25.2.3.1.5',   // hrStorageSize (in alloc units)
            'used' => '.1.3.6.1.2.1.25.2.3.1.6',   // hrStorageUsed
        ],
    ],

    // Auto-discovery. A separate `scan` worker sweeps authorized subnets,
    // probes responders against the credential pool, and queues matches for review.
    // Safety (NFR-10): bounded blast radius + lockout-aware credential trials.
    'discovery' => [
        // How often the loop checks for subnets due to scan (s). Per-subnet cadence
        // is the subnet's own scan_interval_s - this is just the polling granularity.
        'check_interval' => (int) env('MYMATE_DISCOVERY_CHECK_INTERVAL', 30),
        // Default scan_interval_s for a new subnet (overridable per subnet).
        'default_scan_interval_s' => (int) env('MYMATE_DISCOVERY_SCAN_INTERVAL', 3600),
        // Cap usable hosts expanded per subnet so an over-broad CIDR can't blow up a
        // sweep (the action logs when this bites - no silent truncation).
        'max_hosts_per_subnet' => (int) env('MYMATE_DISCOVERY_MAX_HOSTS', 4096),
        // Lockout-aware spacing between *RouterOS login* attempts on one host (ms).
        'attempt_delay_ms' => (int) env('MYMATE_DISCOVERY_ATTEMPT_DELAY_MS', 200),
        // Wall-clock budget (s) for credential-probing responders in one sweep. Probing tries
        // SNMP + RouterOS + SSH per host, which is slow; when the budget is spent the sweep stops
        // probing new hosts (already-found candidates are skipped next run) so the scan job never
        // blows past its queue timeout. 0 = no budget (probe every responder).
        'scan_probe_budget_s' => (int) env('MYMATE_DISCOVERY_PROBE_BUDGET_S', 45),
        // SSH connect/auth timeout per credential attempt (s) - short so a filtered/closed 22 fails fast.
        'ssh_probe_timeout_s' => (int) env('MYMATE_DISCOVERY_SSH_TIMEOUT_S', 4),
    ],

    // RouterOS binary-API driver. Short connect timeout so a filtered
    // API port (e.g. BDR1:8728) fails fast instead of wedging a worker.
    'routeros' => [
        'timeout' => (int) env('MYMATE_ROUTEROS_TIMEOUT', 3), // seconds
    ],

    // Remote agents (probes on a customer's management network). The hub pings each connected
    // agent every 30s (AgentHubCommand::KEEPALIVE_SECONDS); this is how long we tolerate silence
    // before the agent_down alert treats one as offline - three missed keepalives by default.
    // Kept above the keepalive so a single dropped ping doesn't flap the alert. Floor 60s.
    'agents' => [
        'offline_after' => (int) env('MYMATE_AGENT_OFFLINE_AFTER', 90),
        // The most the hub accepts from an agent in ONE message, in MiB. An agent that sends more
        // is disconnected (WebSocket close 1009, logged against the agent) and reconnects.
        // Without a limit a single agent could have the hub buffer until the machine ran out of
        // memory. An agent sends a whole poll result as one message - on a discovery pass that
        // is every one of its devices' interface, neighbour, MAC and ARP tables - so this has to
        // stay well above a real site's: a switch that sees 2000 hosts adds under 1 MiB, and the
        // most a single device can add is about 15 MiB (a RouterOS bridge at the agent's own cap
        // of 32768 hosts plus 32768 ARP entries). Handling a message briefly takes about eleven
        // times its size in memory, so the default costs the hub up to ~370 MiB, which still fits
        // the Docker image's 512M PHP limit; raise it for a very large site behind one agent only
        // with the memory to match.
        'max_message_mb' => (int) env('MYMATE_AGENT_MAX_MESSAGE_MB', 32),
        // Remote agent upgrades fetch the agent build matching this server from here ({version}
        // = e.g. v1.10.0). Point it at a mirror, or drop the binaries into
        // storage/app/agent-releases/<version>/<os>_<arch>/ by hand on an offline install.
        'release_url' => env('MYMATE_AGENT_RELEASE_URL', 'https://github.com/AthenaNetworks/mymate/releases/download/{version}'),
    ],

    // Firmware upgrades. Ordered upgrades wait for each device to
    // come back online before upgrading its parent, so the path upstream is never cut.
    'upgrade' => [
        // Max time to wait for a rebooted device to return `up` before giving up (s).
        'reboot_wait_s' => (int) env('MYMATE_UPGRADE_REBOOT_WAIT', 300),
        // How often to re-check the device's status while waiting (s).
        'poll_interval_s' => (int) env('MYMATE_UPGRADE_POLL_INTERVAL', 10),
        // Once it's back, how many times to try reading its version (poll_interval_s apart) to
        // confirm the upgrade took. Ping comes back before the API does.
        'version_check_attempts' => (int) env('MYMATE_UPGRADE_VERSION_CHECK_ATTEMPTS', 6),

        // RouterOS package mirror/cache: choose a version + let the router pull the .npk from
        // us or straight from MikroTik.
        'download_base' => rtrim((string) env('MYMATE_ROUTEROS_DOWNLOAD_BASE', 'https://download.mikrotik.com/routeros'), '/'),
        // Channel NEWEST files, resolved to the latest version per channel for the picker.
        'channels' => ['stable', 'long-term', 'testing'],
        // Cached packages are kept this long, then swept (routes/console.php); manual delete too.
        'package_retention_days' => (int) env('MYMATE_ROUTEROS_PACKAGE_RETENTION_DAYS', 90),
    ],

    // Recent history: per-tick samples -> partitioned interface_samples,
    // retention by dropping old daily partitions. Additive to the live util path.
    'history' => [
        'enabled' => (bool) env('MYMATE_HISTORY_ENABLED', true),
        // Recent window kept (days); older daily partitions are dropped.
        'retention_days' => (int) env('MYMATE_HISTORY_RETENTION_DAYS', 14),
        // How many days of partitions to pre-create ahead of "today".
        'partitions_ahead' => (int) env('MYMATE_HISTORY_PARTITIONS_AHEAD', 3),
        // Loop cadence for partition maintenance (s) - light DDL, not the hot path.
        'maintain_interval' => (int) env('MYMATE_HISTORY_MAINTAIN_INTERVAL', 3600),
        // History API: target point count (server downsamples to ~this many buckets).
        'max_points' => (int) env('MYMATE_HISTORY_MAX_POINTS', 240),
        // History API: default lookback window (s) when from/to aren't given.
        'default_window' => (int) env('MYMATE_HISTORY_DEFAULT_WINDOW', 3600),
        // Long-term rollups (GitHub #28): 5 minute and hourly aggregates kept far longer than
        // raw, filled by `mymate:history:rollup` (scheduled every 5 minutes). Retention per
        // tier is editable in Settings; these are the defaults. 400 days of hourly covers a
        // year of graphs with room to spare.
        'rollup_5m_days' => (int) env('MYMATE_HISTORY_ROLLUP_5M_DAYS', 30),
        'rollup_1h_days' => (int) env('MYMATE_HISTORY_ROLLUP_1H_DAYS', 400),
        'rollup' => [
            // A bucket only counts as closed this many seconds after it ends, so a slow poll
            // whose rows land a bit after their ts still makes it in. Readers stitch raw on
            // for the tail, so a bigger grace costs nothing visible.
            'grace' => (int) env('MYMATE_HISTORY_ROLLUP_GRACE', 300),
            // Raw seconds rolled into 5m per statement, and 5m/raw seconds into 1h. Keeps each
            // INSERT ... SELECT short on big fleets; lower slice_5m if one hour of raw is huge.
            'slice_5m' => (int) env('MYMATE_HISTORY_ROLLUP_SLICE_5M', 3600),
            'slice_1h' => (int) env('MYMATE_HISTORY_ROLLUP_SLICE_1H', 86400),
            // Seconds one scheduled run may spend before handing over to the next. A backfill
            // after an upgrade or downtime simply continues on the following runs.
            'budget' => (int) env('MYMATE_HISTORY_ROLLUP_BUDGET', 240),
        ],
    ],

    // Baselines: each device's and each WAN port's usual figures, rebuilt nightly by
    // `mymate:baselines:build`. The connection health alerts compare live windows with them.
    'baselines' => [
        // Server time to rebuild at (HH:MM). Off-peak for the fleet; the run itself is ~20 s.
        'at' => env('MYMATE_BASELINES_AT', '09:15'),
        // Days of raw ping samples a device baseline covers. Needs to fit in history.retention_days.
        'days' => (int) env('MYMATE_BASELINES_DAYS', 7),
        // Answered ping sweeps a device needs in that window to get a baseline (1440 = a day of
        // one-minute samples), so a device added yesterday isn't judged against an afternoon.
        'min_samples' => (int) env('MYMATE_BASELINES_MIN_SAMPLES', 1440),
        // Days of hourly traffic rollup a WAN port's daily peak covers, and the fewest days with
        // traffic data it needs.
        'peak_days' => (int) env('MYMATE_BASELINES_PEAK_DAYS', 30),
        'min_peak_days' => (int) env('MYMATE_BASELINES_MIN_PEAK_DAYS', 3),
        // A port is a WAN port when its description matches this (Postgres regex, case-insensitive):
        // "wan", "WAN - isp1 - Spectrum", "wan2 - metronet", "WAN3 (DHCP)" all match; "wanted" doesn't.
        'wan_pattern' => env('MYMATE_BASELINES_WAN_PATTERN', '^\s*wan[0-9]*([^[:alnum:]]|$)'),
    ],

    // Site health alerts (site_health): which devices count as one site. A device's Site comes
    // first, then topology (everything behind one router), then this address block guess for
    // devices topology doesn't place: auto (10.N.x.x for 10/8, a.b.c.x otherwise), a prefix
    // length (16, 24 ...), or off.
    'site_health' => [
        'block' => env('MYMATE_SITE_BLOCK', 'auto'),
    ],

    // Syslog receiver (FR-41, see SYSLOG.md). The `mymate:syslog` daemon reads these at start.
    // 5514 so it never needs root; Docker publishes 514 to it, the .deb unit binds 514 itself.
    'syslog' => [
        'host' => env('MYMATE_SYSLOG_HOST', '0.0.0.0'),
        'port' => (int) env('MYMATE_SYSLOG_PORT', 5514),
        'tcp' => (bool) env('MYMATE_SYSLOG_TCP', true),
        // Keep messages from senders that aren't a device (shown as unmatched, assignable).
        'store_unmatched' => (bool) env('MYMATE_SYSLOG_STORE_UNMATCHED', true),
        // Messages per second accepted; past it they're dropped and counted, so a flood can't
        // swamp Postgres.
        'max_rate' => (int) env('MYMATE_SYSLOG_MAX_RATE', 2000),
        // Days kept. Operator-editable in Settings (syslog.retention_days); this is the default.
        'retention_days' => (int) env('MYMATE_SYSLOG_RETENTION_DAYS', 30),
    ],

    // Command runs are template-only unless an administrator explicitly enables the
    // compatibility escape hatch in configuration. Arbitrary commands are disabled by default.
    'command' => [
        'allow_free_text' => (bool) env('MYMATE_COMMAND_ALLOW_FREE_TEXT', false),
        'output_retention_days' => (int) env('MYMATE_COMMAND_OUTPUT_RETENTION_DAYS', 30),
        'stale_after_seconds' => (int) env('MYMATE_COMMAND_STALE_AFTER_SECONDS', 300),
    ],

    // Device config backups. My Mate is the control plane for the
    // external **Rusted** backup engine (a Go sidecar that captures configs over SSH,
    // versions them in git, and exposes an HTTP API). These are the *defaults* - the
    // live URL/token/SSH fallback are operator-editable in Settings (App\Support\
    // BackupSettings, one encrypted `settings` row). See deploy/rusted/README.md.
    'backup' => [
        // Where the Rusted API listens. Localhost by design - Rusted binds to loopback
        // and only My Mate (same host) talks to it, so the bearer token never leaves the
        // box. NOT an SSRF surface (admin-only trusted infra), so OutboundHostGuard does
        // not apply here - that guard would wrongly reject this loopback default.
        'url' => env('RUSTED_API_URL', 'http://127.0.0.1:8410'),
        'token' => env('RUSTED_API_TOKEN', ''),
        // Per-call HTTP timeout (s). Generous - an SSH backup of a big config is slow.
        'timeout' => (int) env('RUSTED_API_TIMEOUT', 120),
        // Stable prefix for the Rusted device name My Mate registers per device
        // ("{prefix}{device_id}"), and the group it files them under.
        'device_prefix' => env('RUSTED_DEVICE_PREFIX', 'mymate-'),
        'group' => env('RUSTED_GROUP', 'mymate'),
        // Default SSH port for backups (RouterOS/most gear = 22). Rusted connects here.
        'ssh_port' => (int) env('RUSTED_SSH_PORT', 22),
    ],

    // MikroTik CMR controller. My Mate is the control plane for the `cmr-ctrl` sidecar
    // (github.com/AthenaNetworks/go-mikrotik-cmr): devices dial in to it on tcp/54321, it pairs
    // them, and My Mate syncs what it knows over its loopback admin API. These are the defaults;
    // the live URL/token are operator-editable in Settings (App\Support\CmrSettings).
    // See deploy/cmr/README.md.
    'cmr' => [
        // Loopback admin API, same trust model as the Rusted URL above (not an SSRF surface).
        'url' => env('CMR_API_URL', 'http://127.0.0.1:8411'),
        'token' => env('CMR_API_TOKEN', ''),
        'timeout' => (int) env('CMR_API_TIMEOUT', 10),
        // The port devices connect to. Shown in Settings; the daemon owns the real listener.
        'port' => (int) env('CMR_PORT', 54321),
    ],

    // MikroTik "The Dude" import (FR-Dude). The importer shells out to the
    // reverse-engineering script, then upserts the CSVs.
    'import' => [
        // Python 3 interpreter + the extractor script (repo-relative resolved at runtime).
        'python' => env('MYMATE_IMPORT_PYTHON', 'python3'),
        'extract_script' => env('MYMATE_IMPORT_SCRIPT', 'scripts/dude-extract.py'),
        // Default ceiling on the extraction subprocess (s) when a run doesn't set its
        // own. Big DBs + chart history are slow; the import screen lets each run raise
        // this per-import (see StoreImportRequest / import_runs.extract_timeout).
        'extract_timeout' => (int) env('MYMATE_IMPORT_EXTRACT_TIMEOUT', 1800),
        // Whole-job ceiling (s): extraction + import combined, enforced by the queue
        // worker. Generous (6h) so a huge history import is never killed mid-flight -
        // the import queue runs one job at a time, so a long run blocks nothing else.
        'job_timeout' => (int) env('MYMATE_IMPORT_JOB_TIMEOUT', 21600),
        // Max upload size (KB) for an uploaded dude.db. Default 4 GB - comfortably fits
        // even the largest Dude databases (which are almost all chart history).
        'max_upload_kb' => (int) env('MYMATE_IMPORT_MAX_UPLOAD_KB', 4194304),
        // chart_values rows are bulk-inserted in batches of this many.
        'history_batch' => (int) env('MYMATE_IMPORT_HISTORY_BATCH', 5000),
        // Map-coordinate compensation. Dude lays out tiny icons (~55-130px apart);
        // My Mate device cards are ~200x84px, so raw coords overlap badly. Each map's
        // placements are scaled off their nearest-neighbour distance toward
        // `min_spacing`, then a light overlap-resolution pass clears residual collisions
        // against the node footprint (+gap). Tunables:
        'layout' => [
            'min_spacing' => (int) env('MYMATE_IMPORT_MIN_SPACING', 240), // target typical centre-to-centre (px)
            // Scale off this percentile of per-node nearest-neighbour distances (0.5 =
            // median). Using the median (not the min) keeps the map faithful - a single
            // tight pair no longer blows the whole layout up; the declump clears the rest.
            'scale_percentile' => (float) env('MYMATE_IMPORT_SCALE_PCTL', 0.5),
            'max_scale' => (float) env('MYMATE_IMPORT_MAX_SCALE', 4.0),   // cap so a tight cluster can't explode a map
            'node_w' => (int) env('MYMATE_IMPORT_NODE_W', 240),           // node footprint + gap (x)
            'node_h' => (int) env('MYMATE_IMPORT_NODE_H', 120),           // node footprint + gap (y)
            'pad' => (int) env('MYMATE_IMPORT_PAD', 80),                  // top-left origin padding (px)
            'declump_iterations' => (int) env('MYMATE_IMPORT_DECLUMP_ITERS', 80),
        ],
        // History age-banding: each chart resolution covers a recency band so the
        // recent series is fine-grained and old data is coarse (one ts per band).
        // raw < 7d, 10min 7-90d, 2hour 90-365d, 1day older. Days, ascending bound.
        'history_bands' => [
            'chart_values_raw' => (int) env('MYMATE_IMPORT_BAND_RAW', 7),
            'chart_values_10min' => (int) env('MYMATE_IMPORT_BAND_10MIN', 90),
            'chart_values_2hour' => (int) env('MYMATE_IMPORT_BAND_2HOUR', 365),
            'chart_values_1day' => 0, // 0 = no upper bound (everything older)
        ],
    ],

    // Demo mode (customer-facing sales demo). When enabled the app runs the REAL UI +
    // WebSocket pipeline but fed 100% synthetic data by `mymate:demo --run`, and the SPA
    // auto-logs-in a read-only viewer + shows the marketing overlay. Never enable on a
    // real monitoring instance.
    'demo' => [
        'enabled' => (bool) env('MYMATE_DEMO', false),
        // Public read-only viewer the SPA auto-logs-in with (seeded by `mymate:demo --seed`).
        'email' => env('MYMATE_DEMO_EMAIL', 'demo@mymate.local'),
        'password' => env('MYMATE_DEMO_PASSWORD', 'explore-the-demo'),
        // Simulator cadence (seconds) + per-tick chance a device flaps up/down.
        'tick' => (int) env('MYMATE_DEMO_TICK', 3),
        'flip_chance' => (float) env('MYMATE_DEMO_FLIP_CHANCE', 0.015),
        // Where the public "contact sales" form delivers (empty = log only, no email).
        'contact_to' => env('MYMATE_CONTACT_TO', 'sales@athenanetworks.com.au'),
    ],

];
