import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { DeviceStatus, DeviceType } from '../../../types';
import { deviceKeys } from '../../devices/api/getDevices';
import { linkKeys } from '../../topology/api/getLinks';

// The Topologies page: recorded parents and links checked against MAC tables and LLDP reports.
// The checks run on what discovery already collected. Admins can accept what was found and undo that, or
// settle by hand what the network can't.

/** Settled by hand: right though the network can't show it, meant to differ from it, or put aside. */
export type Settled = 'confirmed' | 'intended' | 'dismissed';
export type CheckResult = 'top' | 'verified' | 'wrong' | 'incomplete' | 'unverified' | Settled;
/** What's wrong or missing: the parent (`no_parent`: there's a link, but no parent), the link, a port, a virtual machine's host, or all of it. `member`: the link is on a trunk's member port. `leg`: it has a link to only one switch of an MLAG pair. */
export type Problem = 'parent' | 'no_parent' | 'link' | 'port' | 'member' | 'leg' | 'host' | 'unrecorded';

export interface DeviceRef {
    id: number;
    name: string;
    device_type: DeviceType;
    mgmt_ip: string | null;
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

/** How sure the network is about where a device is. `others`: that many more MACs are on the port. */
export type Strength = 'lldp' | 'mlag' | 'only_mac' | 'shared' | 'once' | 'unsure';

/** One end of a change: the device it's linked to or behind, and for a link the ports. */
export interface ChangeEnd {
    device: DeviceRef;
    port?: string | null;
    own_port?: string | null;
}

export interface Change {
    key: string;
    kind: 'link_set' | 'link_add' | 'link_remove' | 'parent';
    link_id: number | null;
    before: ChangeEnd | null;
    after: ChangeEnd | null;
}

/** What an admin settled by hand. `stands`: false when there has been news since, so it's back among the problems. */
export interface Mark {
    kind: Settled;
    note: string | null;
    /** Where it was said to be, when it was confirmed with a place. */
    place: { device: DeviceRef; port: string | null; own_port: string | null } | null;
    /** Where the network showed it then. */
    found: string | null;
    user: Who;
    at: string;
    stands: boolean;
}

export interface CheckedDevice {
    id: number;
    name: string;
    device_type: DeviceType;
    status: DeviceStatus;
    paused: boolean;
    mgmt_ip: string | null;
    /** Its own, the ones seen on the port it was found on first. */
    macs: string[];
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
    found: { device: DeviceRef; port: string | null; own_port: string | null; port_info: PortInfo | null; own_port_info: PortInfo | null; legs: Leg[]; sure: boolean; reads: number; by: Strength; strong: boolean; others: number } | null;
    /** Other MACs on the port it was found on, without those behind the device itself. */
    port_macs: number;
    virtual: boolean;
    /** What accepting would change. */
    changes: Change[];
    /** A virtual machine that isn't recorded on a host: where it was found, and what it may run on. */
    needs_host: { place: string; hosts: DeviceRef[] } | null;
    /** Stands for what `changes` was worked out from. Sent back when accepting; null with nothing to accept. */
    token: string | null;
    mark: Mark | null;
    /** Stands for what was looked at. Sent back when settling it by hand. */
    state: string;
    /** The maps it's on; only for a device with an extra link. */
    maps: { id: number; name: string }[];
    facts: Facts;
    evidence: { title: string; detail: string | null; at: string | null }[];
    tree_parent_id: number | null;
}

/** Something else on a port: one of our devices with its MACs there, or a MAC and the addresses seen with it. */
export interface PortMac {
    device: DeviceRef | null;
    macs: string[];
    ips: string[];
    /** Chosen by the device itself, not assigned by a maker. */
    made_up: boolean;
}

export type Counts = Record<Exclude<CheckResult, Settled> | 'settled', number>;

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

/** Whose the other MACs on a device's port are. Only asked for where they're shown. */
export function usePortMacs(d: CheckedDevice | null, enabled = true) {
    return useQuery({
        queryKey: ['topologies', 'port-macs', d?.id, d?.port_macs, d?.found?.device.id, d?.found?.port],
        enabled: enabled && d !== null && d.port_macs > 0,
        staleTime: 60_000,
        queryFn: async (): Promise<{ count: number; behind: number; rows: PortMac[] } | null> => (await apiClient.get<{ data: { count: number; behind: number; rows: PortMac[] } | null }>(`/topologies/devices/${d!.id}/port-macs`)).data.data,
    });
}

/** A device to accept: `keys` for some of its changes only, `host` for what a virtual machine runs on. */
export interface AcceptItem {
    device: number;
    token: string;
    keys?: string[];
    host?: number;
}

export interface Skipped {
    device: DeviceRef;
    reason: string;
}

export interface Preview {
    devices: (DeviceRef & { changes: Change[] })[];
    skipped: Skipped[];
    /** Whose down alerts the new parents hold back. `other_way`: the other switch of an MLAG pair, which still reaches it. */
    alerts: { parent: DeviceRef; devices: { id: number; name: string; behind: number; other_way: string | null }[] }[];
}

export type Who = { id: number; name: string } | null;

export interface ChangeBatch {
    batch: string;
    user: Who;
    at: string;
    /** Of the devices here, whether or not they match the search. */
    device_count: number;
    devices: {
        id: number;
        device: DeviceRef;
        changes: Change[];
        undone: { at: string; user: Who } | null;
        /** Why it can't be undone. */
        blocked: string | null;
    }[];
}

/** What accepting would do. Nothing is saved. */
export function useChangePreview(items: AcceptItem[]) {
    return useQuery({
        queryKey: ['topology-preview', items],
        enabled: items.length > 0,
        placeholderData: keepPreviousData,
        staleTime: 0,
        gcTime: 0,
        retry: false,
        queryFn: async (): Promise<Preview> => (await apiClient.post<{ data: Preview }>('/topologies/changes/preview', { items })).data.data,
    });
}

export interface Changes {
    data: ChangeBatch[];
    meta: { more: boolean; batches: number; matched: { devices: number; batches: number } | null };
}

/** `search` looks through every batch; without it the newest are listed. The last answer stays while the next one loads. */
export function useTopologyChanges(scope: Scope, search: string) {
    return useQuery({
        queryKey: ['topologies', 'changes', scope.kind, scope.id, search],
        placeholderData: keepPreviousData,
        queryFn: async (): Promise<Changes & { search: string }> => ({ ...(await apiClient.get<Changes>('/topologies/changes', { params: { [scope.kind]: scope.id, search: search || undefined } })).data, search }),
    });
}

/** Links and parents show on maps, device pages and lists too. */
function useRefresh() {
    const qc = useQueryClient();
    return () => Promise.all([['topologies'], deviceKeys.all, linkKeys.all].map((queryKey) => qc.invalidateQueries({ queryKey })));
}

export function useAcceptChanges() {
    const refresh = useRefresh();
    return useMutation({
        mutationFn: async (items: AcceptItem[]) => (await apiClient.post<{ data: { changed: number[]; skipped: Skipped[] } }>('/topologies/changes', { items })).data.data,
        onSettled: () => void refresh(),
    });
}

export function useUndoChanges() {
    const refresh = useRefresh();
    return useMutation({
        mutationFn: async (changes: number[]) => (await apiClient.post<{ data: { undone: number[]; skipped: Skipped[] } }>('/topologies/changes/undo', { changes })).data.data,
        onSettled: () => void refresh(),
    });
}

/** A device to settle by hand. `place`: where it is, when that isn't what's recorded. */
export interface SettleItem {
    device: number;
    state: string;
    place?: { on: number; port: number | null; own_port: number | null; link: boolean };
}

/** What settling would change in the records: a parent from the link, or the place it's said to be in. Nothing is saved. */
export function useSettlePreview(kind: Settled, items: SettleItem[]) {
    return useQuery({
        queryKey: ['topology-preview', 'settle', kind, items],
        enabled: items.length > 0,
        placeholderData: keepPreviousData,
        staleTime: 0,
        gcTime: 0,
        retry: false,
        queryFn: async (): Promise<Preview> => (await apiClient.post<{ data: Preview }>('/topologies/marks/preview', { kind, items })).data.data,
    });
}

export function useSettle() {
    const refresh = useRefresh();
    return useMutation({
        mutationFn: async (body: { kind: Settled; items: SettleItem[]; note: string }) =>
            (await apiClient.post<{ data: { settled: number[]; changed: number[]; disputed: number[]; skipped: Skipped[] } }>('/topologies/marks', body)).data.data,
        onSettled: () => void refresh(),
    });
}

export function useReopen() {
    const refresh = useRefresh();
    return useMutation({
        mutationFn: async (devices: number[]) => (await apiClient.post<{ data: { reopened: number[] } }>('/topologies/marks/reopen', { devices })).data.data.reopened,
        onSettled: () => void refresh(),
    });
}
