import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { DeviceStatus, DeviceType } from '../../../types';

// The Topologies page: recorded parents and links checked against MAC tables and LLDP reports.
// Read-only; the checks run on what discovery already collected.

export type CheckResult = 'top' | 'verified' | 'wrong' | 'incomplete' | 'unverified';
/** What's wrong or missing: the parent, the link, a port, a virtual machine's host, or all of it. `member`: the link is on a trunk's member port. `leg`: it has a link to only one switch of an MLAG pair. */
export type Problem = 'parent' | 'link' | 'port' | 'member' | 'leg' | 'host' | 'unrecorded';

export interface DeviceRef {
    id: number;
    name: string;
    device_type: DeviceType;
}

/** What a port is doing, from the last poll. In and out are as the port's own device counts them. */
export interface PortInfo {
    description: string | null;
    status: string | null;
    speed_mbps: number | null;
    bps_in: number | null;
    bps_out: number | null;
    /** Its member ports, when it's a trunk. `complete`: false when ones that are down may be missing. */
    trunk: { up: number; total: number; complete: boolean; members: { port: string; status: string | null }[] } | null;
}

/** The latest readings and hardware details, null where unknown. */
export interface Facts {
    vendor: string | null;
    model: string | null;
    os_version: string | null;
    rtt_ms: number | null;
    loss_pct: number | null;
    cpu_pct: number | null;
    mem_used_pct: number | null;
    temp_c: number | null;
    uptime_seconds: number | null;
    uptime_at: string | null;
    last_change: string | null;
    paused_at: string | null;
}

/** One half of an MLAG trunk: the switch, and its trunk there. `in_use`: it has been up, so it should have a link. */
export interface Leg {
    device: DeviceRef;
    port: string;
    status: string | null;
    in_use: boolean;
    info: PortInfo | null;
}

export interface CheckedDevice {
    id: number;
    name: string;
    device_type: DeviceType;
    status: DeviceStatus;
    paused: boolean;
    mgmt_ip: string | null;
    result: CheckResult;
    problems: Problem[];
    /** Why it can't be verified, in words. */
    reason: string | null;
    recorded: {
        parent: DeviceRef | null;
        /** The one that matches the network first. `extra`: another one does, and this has no port there. */
        links: { id: number; device: DeviceRef | null; far_port: string | null; own_port: string | null; extra: boolean }[];
    };
    /** Where the network shows it. `sure` is false when it only fits what's recorded. */
    found: { device: DeviceRef; port: string | null; own_port: string | null; port_info: PortInfo | null; own_port_info: PortInfo | null; legs: Leg[]; sure: boolean; reads: number } | null;
    virtual: boolean;
    /** The maps it's on; only for a device with an extra link. */
    maps: { id: number; name: string }[];
    facts: Facts;
    evidence: { title: string; detail: string | null; at: string | null }[];
    tree_parent_id: number | null;
}

export type Counts = Record<CheckResult, number>;

export interface TopologyCheck {
    name: string;
    /** The wider checks this one was narrowed from, outermost first. */
    trail: (Scope & { name: string })[];
    devices: CheckedDevice[];
    /** What keeps the check from being complete. */
    limits: { device: DeviceRef | null; title: string; detail: string }[];
    counts: Counts;
    read_from: string | null;
    read_to: string | null;
}

export interface TopologyRow {
    id: number;
    name: string;
    device_count: number;
    counts: Counts;
    /** Links with no port, beside one that matches. They don't change a device's result. */
    extra_links: number;
    read_at: string | null;
}

export type Scope = { kind: 'site' | 'map' | 'device'; id: number };

export function useTopologies(by: 'sites' | 'maps', enabled = true) {
    return useQuery({
        queryKey: ['topologies', 'list', by],
        enabled,
        placeholderData: keepPreviousData,
        queryFn: async (): Promise<TopologyRow[]> => (await apiClient.get<{ data: TopologyRow[] }>('/topologies', { params: { by } })).data.data,
    });
}

export function useTopologyCheck(scope: Scope, trail: string) {
    return useQuery({
        queryKey: ['topologies', 'check', scope.kind, scope.id, trail],
        refetchInterval: 60_000, // the devices' status and readings
        queryFn: async (): Promise<TopologyCheck> => (await apiClient.get<{ data: TopologyCheck }>('/topologies/check', { params: { [scope.kind]: scope.id, trail: trail || undefined } })).data.data,
    });
}
