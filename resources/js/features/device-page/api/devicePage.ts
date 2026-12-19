import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { Device } from '../../../types';
import { deviceKeys } from '../../devices/api/getDevices';

// Data hooks for the full device page (GitHub #28). The page fetches its own single device
// rather than picking it out of the fleet list, so it works on any size of install and a
// deep link doesn't wait on every device loading first.

export const devicePageKeys = {
    all: ['device-page'] as const,
    summary: (id: number) => ['device-page', id, 'summary'] as const,
    catalog: (id: number) => ['device-page', id, 'catalog'] as const,
    history: (id: number, q: HistoryParams) => ['device-page', id, 'history', q] as const,
    billing: (id: number, q: BillingParams) => ['device-page', id, 'billing', q] as const,
    events: (id: number, page: number, types: string[], range: string | null) => ['device-page', id, 'events', page, types, range] as const,
    availability: (id: number, range: string) => ['device-page', id, 'availability', range] as const,
    storage: (id: number) => ['device-page', id, 'storage'] as const,
};

export interface DeviceStorageEntry {
    id: number; // storage_id key of the storage history family
    key: string;
    descr: string;
    type: string; // ram | virtual_memory | fixed_disk | flash | ...
    size_bytes: number | null;
    used_bytes: number | null;
    used_pct: number | null;
    updated_at: string | null;
}

/**
 * The device's storage entries (disks, RAM, swap) as of the last metrics poll. The live metrics
 * frame only flags that storage was read, and useDeviceLive invalidates this when it does.
 */
export function useDeviceStorage(id: number) {
    return useQuery({
        queryKey: devicePageKeys.storage(id),
        queryFn: async (): Promise<DeviceStorageEntry[]> => {
            const { data } = await apiClient.get<{ data: DeviceStorageEntry[] }>(`/devices/${id}/storage`);
            return data.data;
        },
        staleTime: 30_000,
    });
}

/**
 * The page's device. Shares the inspector's cache entry (deviceKeys.detail) so an edit, a live
 * status patch or a map click anywhere else shows up here too, plus a slow poll for fields the
 * websocket doesn't carry.
 */
export function useDevicePageDevice(id: number) {
    return useQuery({
        queryKey: deviceKeys.detail(id),
        queryFn: async (): Promise<Device> => {
            const { data } = await apiClient.get<{ data: Device }>(`/devices/${id}`);
            return data.data;
        },
        refetchInterval: 30_000,
        retry: (count, err: unknown) => (err as { response?: { status?: number } })?.response?.status !== 404 && count < 2,
    });
}

export interface DeviceSummary {
    maps: { id: number; name: string }[];
    agent: { id: number; name: string; status: string | null } | null;
    interfaces: number;
    open_alerts: { id: number; status: string; policy_name: string | null; message: string | null; fired_at: string | null; acknowledged: boolean }[];
    /** The newest firmware upgrade attempt, worded like its Events tab row. */
    last_upgrade: DeviceEvent | null;
}

export function useDeviceSummary(id: number) {
    return useQuery({
        queryKey: devicePageKeys.summary(id),
        queryFn: async (): Promise<DeviceSummary> => {
            const { data } = await apiClient.get<{ data: DeviceSummary }>(`/devices/${id}/summary`);
            return data.data;
        },
        refetchInterval: 60_000,
    });
}

export interface CatalogMetric {
    metric: string;
    label: string;
    unit: string | null;
    group: string;
    aggs: string[];
}

export interface CatalogKey {
    key: string;
    label: string;
    unit?: string | null;
    description?: string | null;
}

export interface CatalogFamily {
    family: string;
    label: string;
    group: string;
    key_label: string | null;
    keyed: boolean;
    owner: string | null; // 'interfaces' | 'probes' when keys are the device's own rows
    metrics: CatalogMetric[];
    keys: CatalogKey[] | null;
}

export interface HistoryCatalog {
    device_id: number;
    families: CatalogFamily[];
    retention_days: { raw: number; '5m': number; '1h': number };
    max_days: number;
}

export function useHistoryCatalog(id: number) {
    return useQuery({
        queryKey: devicePageKeys.catalog(id),
        queryFn: async (): Promise<HistoryCatalog> => {
            const { data } = await apiClient.get<{ data: HistoryCatalog }>(`/devices/${id}/history/catalog`);
            return data.data;
        },
        staleTime: 5 * 60_000,
    });
}

export interface HistoryParams {
    family: string;
    metrics: string[];
    keys?: string[];
    from: number; // unix seconds
    to: number;
    points: number;
    aggregate?: boolean;
    p95?: boolean;
}

export interface SeriesStats {
    min: number | null;
    avg: number | null;
    max: number | null;
    last: number | null;
    peak: number | null;
    p95?: number | null;
}

export interface HistorySeries {
    key: string | null;
    metric: string;
    label: string;
    unit: string | null;
    avg: (number | null)[];
    max: (number | null)[] | null;
    min: (number | null)[] | null;
    stats: SeriesStats;
}

export interface HistoryResult {
    family: string;
    tier: 'raw' | '5m' | '1h';
    step: number;
    origin: string;
    count: number;
    from: string;
    to: string;
    aggregate: boolean;
    p95_resolution: '5m' | '1h' | null;
    series: HistorySeries[];
}

export async function fetchHistory(id: number, q: HistoryParams): Promise<HistoryResult> {
    const { data } = await apiClient.get<{ data: HistoryResult }>(`/devices/${id}/history`, {
        params: {
            family: q.family,
            'metrics[]': q.metrics,
            'keys[]': q.keys && q.keys.length ? q.keys : undefined,
            from: new Date(q.from * 1000).toISOString(),
            to: new Date(q.to * 1000).toISOString(),
            points: q.points,
            aggregate: q.aggregate ? 1 : undefined,
            p95: q.p95 ? 1 : undefined,
        },
    });
    return data.data;
}

/** One graph's data. Only fetched while `enabled` (the graph is on screen). */
export function useHistory(id: number, q: HistoryParams, enabled: boolean, live: boolean) {
    return useQuery({
        queryKey: devicePageKeys.history(id, q),
        queryFn: () => fetchHistory(id, q),
        enabled,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
        refetchInterval: live && enabled ? 60_000 : false,
    });
}

export type BillingPeriod = 'this_month' | 'last_month' | 'custom';

export interface BillingParams {
    period: BillingPeriod;
    from?: number;
    to?: number;
    keys: string[];
    aggregate?: boolean;
}

export interface BillingFigures {
    p95_in: number | null;
    p95_out: number | null;
    p95_max: number | null;
    bytes_in: number | null;
    bytes_out: number | null;
    samples: number;
}

export interface BillingResult {
    period: BillingPeriod;
    label: string;
    from: string;
    to: string;
    resolution: '5m' | '1h';
    precise: boolean;
    step: number;
    expected_samples: number;
    ports: (BillingFigures & { key: string; label: string; description: string | null; speed_mbps: number | null })[];
    aggregate: BillingFigures | null;
}

export function useBilling(id: number, q: BillingParams, enabled = true) {
    return useQuery({
        queryKey: devicePageKeys.billing(id, q),
        queryFn: async (): Promise<BillingResult> => {
            const { data } = await apiClient.get<{ data: BillingResult }>(`/devices/${id}/billing`, {
                params: {
                    period: q.period,
                    from: q.from ? new Date(q.from * 1000).toISOString() : undefined,
                    to: q.to ? new Date(q.to * 1000).toISOString() : undefined,
                    'keys[]': q.keys.length ? q.keys : undefined,
                    aggregate: q.aggregate === undefined ? undefined : q.aggregate ? 1 : 0,
                },
            });
            return data.data;
        },
        enabled,
        placeholderData: keepPreviousData,
    });
}

export type DeviceEventType = 'outage' | 'alert' | 'backup' | 'upgrade' | 'reboot';

export interface DeviceEvent {
    id: string;
    type: DeviceEventType;
    kind: string;
    at: string;
    title: string;
    detail: string | null;
    commit?: string | null;
    // upgrade rows only
    from_version?: string | null;
    to_version?: string | null;
    duration_s?: number | null;
    batch_id?: string | null;
    triggered_by?: string | null;
}

export interface DeviceEventsPage {
    data: DeviceEvent[];
    meta: { page: number; per_page: number; total: number; has_more: boolean };
}

/** The Events tab's ranges, ending now (the server's DeviceEventRange). */
export const EVENT_RANGES = ['6h', '12h', '24h', '7d', '30d', '90d'] as const;
export type EventRange = (typeof EVENT_RANGES)[number];

/** A range in words: "last {RANGE_WORDS[range]}". */
export const RANGE_WORDS: Record<EventRange, string> = { '6h': '6 hours', '12h': '12 hours', '24h': '24 hours', '7d': '7 days', '30d': '30 days', '90d': '90 days' };

/** Whether a range is short enough to label its axis in hours rather than days. */
export const inHours = (range: EventRange): boolean => range === '6h' || range === '12h' || range === '24h';

/** `range` null = all time. */
export function useDeviceEvents(id: number, page: number, types: DeviceEventType[], range: EventRange | null = null) {
    return useQuery({
        queryKey: devicePageKeys.events(id, page, types, range),
        queryFn: async (): Promise<DeviceEventsPage> => {
            const { data } = await apiClient.get<DeviceEventsPage>(`/devices/${id}/events`, {
                params: { page, per_page: 50, 'types[]': types.length ? types : undefined, range: range ?? undefined },
            });
            return data;
        },
        placeholderData: keepPreviousData,
        refetchInterval: 60_000,
    });
}

export interface AvailabilityOutage {
    id: number;
    start: string; // clipped to the range, for drawing
    end: string;
    started_at: string; // the real times
    ended_at: string | null;
    open: boolean; // false for one cut at the pause
    until_paused?: boolean; // still running when the device was paused: it stops there
    duration_s: number;
    cause: string | null;
}

export interface AvailabilityMarker {
    id: string;
    type: Exclude<DeviceEventType, 'outage'>;
    kind: string;
    at: string;
    title: string;
    detail: string | null;
}

export interface AvailabilityAlert {
    id: number;
    start: string; // clipped to the range, for drawing
    end: string;
    fired_at: string; // the real times
    resolved_at: string | null;
    open: boolean; // still firing
    title: string; // the policy's name
    message: string | null;
}

export interface DeviceAvailability {
    range: EventRange;
    from: string;
    to: string;
    measured_from: string; // later than `from` when the device was added inside the range
    measured_to?: string; // earlier than `to` when the device was paused (the strip hatches the rest)
    paused?: boolean;
    paused_at?: string | null;
    uptime_pct: number | null;
    down_s: number;
    outage_count: number;
    outages: AvailabilityOutage[];
    alerts: AvailabilityAlert[]; // oldest first; drawn as bars in the Lanes view
    markers: AvailabilityMarker[]; // oldest first
}

export function useDeviceAvailability(id: number, range: EventRange) {
    return useQuery({
        queryKey: devicePageKeys.availability(id, range),
        queryFn: async (): Promise<DeviceAvailability> => {
            const { data } = await apiClient.get<{ data: DeviceAvailability }>(`/devices/${id}/availability`, { params: { range } });
            return data.data;
        },
        placeholderData: keepPreviousData,
        refetchInterval: 60_000,
    });
}
