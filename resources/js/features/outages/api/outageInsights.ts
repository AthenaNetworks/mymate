import { keepPreviousData, useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { DeviceType, Outage, OutageRange } from '../../../types';
import type { MapAvailabilityDevice } from '../../maps/api/mapAvailability';
import { filterParams, type OutageQuery } from './getOutages';

// The Outages page's tiles, By device and Incidents views, the paged list and the CSV export
// (App\Http\Controllers\Api\OutageInsightController, OutageController::index/export). All take the
// page's filters (filterParams); the views always with a range.

type Ranged = OutageQuery & { range: OutageRange };

/** The tiles. */
export interface OutageSummary {
    range: OutageRange;
    outages: number;
    devices: number;
    parent_down: number; // outages that started while something up the device's parent chain was down
    down_now: number; // paused devices aren't down now
    paused_down?: number; // paused while down: their outage stops counting at the pause
    longest_down: { device_id: number; name: string; started_at: string; down_s: number } | null;
    recover_median_s: number | null; // resolved outages only
    recover_p90_s: number | null;
    downtime_s: number; // each device's downtime in the range, summed
    most: { device_id: number; name: string; outages: number; flapping: boolean } | null;
    flapping: number;
    reboots: number;
    reboots_silent: number;
}

/** A By device row: the map report's device row (strip, uptime, its outages) plus this view's figures. */
export interface OutageDeviceRow extends Omit<MapAvailabilityDevice, 'map_id' | 'branch_map_id'> {
    view_outages: number; // outages in this view (the filters applied) that overlap the range; outage_count is all of the range's
    longest_s: number;
    last_started_at: string;
    flapping: boolean;
    maps: { id: number; name: string }[];
    parent: { id: number; name: string } | null;
}

export interface OutageDevices {
    range: OutageRange;
    from: string;
    to: string;
    bucket_count: number;
    total: number;
    devices: OutageDeviceRow[];
}

export interface OutageIncidentMember {
    outage_id: number;
    device_id: number;
    name: string | null;
    alias: string | null;
    started_at: string;
    ended_at: string | null;
    duration_s: number;
}

/** A cascade (a device and what went down under it), one outage on its own, or a flapping device's outages folded. */
export interface OutageIncident {
    key: string;
    kind: 'cascade' | 'single' | 'flapping';
    device: { id: number; name: string | null; alias: string | null; device_type: DeviceType; mgmt_ip: string | null };
    maps: { id: number; name: string }[];
    outage_id: number | null;
    started_at: string;
    ended_at: string | null;
    ongoing: boolean;
    duration_s: number;
    outages: number;
    devices: number;
    members: OutageIncidentMember[]; // the others, oldest first (a cascade's devices, or the flapping outages)
    more_members: number;
}

export interface OutageIncidents {
    range: OutageRange;
    total: number;
    outages: number;
    incidents: OutageIncident[];
}

export type ListSort = 'started' | 'ended' | 'duration' | 'device' | 'ip' | 'state' | 'cause';
export type DeviceSort = 'outages' | 'downtime' | 'longest' | 'last' | 'uptime' | 'name';
export type SortDir = 'asc' | 'desc';

const LIST_PAGE = 100;
const DEVICES_PAGE = 50;
const INCIDENTS_PAGE = 50;

export function useOutageSummary(q: Ranged, flap: number, enabled = true) {
    const params = { ...filterParams(q), flap };
    return useQuery({
        queryKey: ['outages', 'summary', params],
        queryFn: async () => (await apiClient.get<{ data: OutageSummary }>('/outages/summary', { params })).data.data,
        refetchInterval: 30000,
        enabled,
        placeholderData: keepPreviousData,
    });
}

/** The list, a page at a time (Load more), in the chosen order, with the total. */
export function useOutageList(q: OutageQuery, sort: ListSort, dir: SortDir, enabled = true) {
    const params: Record<string, unknown> = { ...filterParams(q), sort, dir, per_page: LIST_PAGE };
    if (q.window) {
        params.from = q.window.from;
        params.to = q.window.to;
        if (q.window.overlap) params.overlap = 1;
    }
    return useInfiniteQuery({
        queryKey: ['outages', 'list-paged', params],
        queryFn: async ({ pageParam }) => {
            const { data } = await apiClient.get<{ data: Outage[]; meta: { total: number } }>('/outages', { params: { ...params, offset: pageParam } });
            return data;
        },
        initialPageParam: 0,
        getNextPageParam: (last, all) => {
            const loaded = all.reduce((n, p) => n + p.data.length, 0);
            return loaded < last.meta.total && last.data.length > 0 ? loaded : undefined;
        },
        refetchInterval: 15000,
        enabled,
        placeholderData: keepPreviousData,
    });
}

export function useOutageDevices(q: Ranged, flap: number, sort: DeviceSort, dir: SortDir, enabled = true) {
    const params = { ...filterParams(q), flap, sort, dir, per_page: DEVICES_PAGE };
    return useInfiniteQuery({
        queryKey: ['outages', 'devices', params],
        queryFn: async ({ pageParam }) => (await apiClient.get<{ data: OutageDevices }>('/outages/devices', { params: { ...params, offset: pageParam } })).data.data,
        initialPageParam: 0,
        getNextPageParam: (last, all) => {
            const loaded = all.reduce((n, p) => n + p.devices.length, 0);
            return loaded < last.total && last.devices.length > 0 ? loaded : undefined;
        },
        refetchInterval: 30000,
        enabled,
        placeholderData: keepPreviousData,
    });
}

/** One device over the range, every outage of it (no other filter): the device panel. */
export function useOutageDevice(deviceId: number | null, range: OutageRange, flap: number) {
    const params = { ...filterParams({ range }), flap, device_id: deviceId };
    return useQuery({
        queryKey: ['outages', 'device', params],
        queryFn: async () => (await apiClient.get<{ data: OutageDevices }>('/outages/devices', { params })).data.data,
        enabled: deviceId !== null,
        refetchInterval: 30000,
    });
}

export function useOutageIncidents(q: Ranged, flap: number, enabled = true) {
    const params = { ...filterParams(q), flap, per_page: INCIDENTS_PAGE };
    return useInfiniteQuery({
        queryKey: ['outages', 'incidents', params],
        queryFn: async ({ pageParam }) => (await apiClient.get<{ data: OutageIncidents }>('/outages/incidents', { params: { ...params, offset: pageParam } })).data.data,
        initialPageParam: 0,
        getNextPageParam: (last, all) => {
            const loaded = all.reduce((n, p) => n + p.incidents.length, 0);
            return loaded < last.total && last.incidents.length > 0 ? loaded : undefined;
        },
        refetchInterval: 30000,
        enabled,
        placeholderData: keepPreviousData,
    });
}

/** Download the list as CSV: every outage it matches, in its order (the server writes the file). */
export async function downloadOutagesCsv(q: OutageQuery, sort: ListSort, dir: SortDir): Promise<void> {
    const params: Record<string, unknown> = { ...filterParams(q), sort, dir };
    if (q.window) {
        params.from = q.window.from;
        params.to = q.window.to;
        if (q.window.overlap) params.overlap = 1;
    }
    const res = await apiClient.get<Blob>('/outages/export', { params, responseType: 'blob', headers: { Accept: 'text/csv' } });
    const name = /filename="?([^";]+)"?/.exec(String(res.headers['content-disposition'] ?? ''))?.[1] ?? 'outages.csv';
    const url = URL.createObjectURL(res.data);
    const a = document.createElement('a');
    a.href = url;
    a.download = name;
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}
