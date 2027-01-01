import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { viewedParams, type ViewedPlace } from '../../../lib/place';
import type { FullScope } from '../../../lib/scope';
import type { DeviceType, Outage, OutageHistogram, OutageLaneDevices, OutageLanes, OutageRange } from '../../../types';

export type OutageQuery = {
    place?: ViewedPlace | null; // only the devices at this site, map or device (null / absent = everything)
    state?: 'open' | 'closed';
    scope?: FullScope | null; // the device filter shared with the Availability pages (null / absent = every device)
    mapId?: number; // and only devices on this map (a lane picked in the chart)...
    submaps?: boolean; // ...and its sub-maps (default true)
    deviceTypes?: DeviceType[]; // any of these types (empty/absent = every type)
    minDuration?: number; // seconds: hide resolved outages shorter than this
    q?: string; // search: device name, alias or address, or the cause
    range?: OutageRange; // started in this range (on the viewer's clock), plus any still ongoing
    longDown?: 'hide' | 'only'; // with a range: leave out, or show only, outages down the whole range...
    longDownAfter?: number; // ...that started at least this many seconds ago (server default: a day)
    window?: { from: string; to: string; overlap?: boolean }; // or: started in exactly this window (one histogram bar), or with overlap, down at any point in it (a stretch of a lane)
};

/** The viewer's IANA time zone, so the server lines bars up with local hours and midnights. */
const viewerTz = (): string => {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    } catch {
        return 'UTC';
    }
};

export function filterParams(q: OutageQuery): Record<string, string | number | string[]> {
    const params: Record<string, string | number | string[]> = {};
    Object.assign(params, viewedParams(q.place));
    if (q.state) params.state = q.state;
    if (q.scope) params.scope = JSON.stringify(q.scope);
    if (q.mapId !== undefined) {
        params.map_id = q.mapId;
        params.submaps = q.submaps === false ? 0 : 1;
    }
    if (q.deviceTypes && q.deviceTypes.length > 0) params.device_types = [...q.deviceTypes].sort(); // axios sends device_types[]=..
    if (q.minDuration) params.min_duration = q.minDuration;
    if (q.q && q.q.trim() !== '') params.q = q.q.trim();
    if (q.range) {
        params.range = q.range;
        params.tz = viewerTz();
        if (q.longDown) {
            params.long_down = q.longDown;
            if (q.longDownAfter !== undefined) params.long_down_after = q.longDownAfter;
        }
    }
    return params;
}

export const outageKeys = {
    all: ['outages'] as const,
    list: (q: OutageQuery) => ['outages', 'list', filterParams(q), q.window ?? null] as const,
    histogram: (q: OutageQuery, groupBy: 'map' | 'type') => ['outages', 'histogram', filterParams(q), groupBy] as const,
    lanes: (q: OutageQuery, groupBy: 'map' | 'type' | 'kind') => ['outages', 'lanes', filterParams(q), groupBy] as const,
    laneDevices: (q: OutageQuery, groupBy: 'map' | 'type' | 'kind', lane: string | null) => ['outages', 'lane-devices', filterParams(q), groupBy, lane] as const,
    longDown: (params: Record<string, unknown>) => ['outages', 'long-down', params] as const,
};

async function fetchOutages(q: OutageQuery): Promise<Outage[]> {
    const params = filterParams(q);
    if (q.window) {
        params.from = q.window.from;
        params.to = q.window.to;
        if (q.window.overlap) params.overlap = 1;
    }
    const { data } = await apiClient.get<{ data: Outage[] }>('/outages', { params });
    return data.data;
}

/** The outage timeline, optionally filtered. Polls so it stays fresh as devices go down/recover
 *  (outages aren't pushed over the socket). */
export function useOutages(state?: 'open' | 'closed', filter: Omit<OutageQuery, 'state'> = {}, enabled = true) {
    const q: OutageQuery = { state, ...filter };
    return useQuery({
        queryKey: outageKeys.list(q),
        queryFn: () => fetchOutages(q),
        refetchInterval: 15000,
        enabled, // off for an operator the Outages page isn't open to (it would only 403)
        placeholderData: keepPreviousData, // switching a filter keeps the old rows up until the new ones land
    });
}

/** Distinct devices that went down per bar of the range, stacked by map branch or device type. */
export function useOutageHistogram(q: OutageQuery & { range: OutageRange }, groupBy: 'map' | 'type', enabled = true) {
    return useQuery({
        queryKey: outageKeys.histogram(q, groupBy),
        queryFn: async () => {
            const { data } = await apiClient.get<{ data: OutageHistogram }>('/outages/histogram', {
                params: { ...filterParams(q), group_by: groupBy },
            });
            return data.data;
        },
        refetchInterval: 30000,
        enabled,
        placeholderData: keepPreviousData,
    });
}

/** Devices down per quarter-bar slice of the range, one lane per map branch, device type or kind of downtime. */
export function useOutageLanes(q: OutageQuery & { range: OutageRange }, groupBy: 'map' | 'type' | 'kind', enabled = true) {
    return useQuery({
        queryKey: outageKeys.lanes(q, groupBy),
        queryFn: async () => {
            const { data } = await apiClient.get<{ data: OutageLanes }>('/outages/lanes', {
                params: { ...filterParams(q), group_by: groupBy },
            });
            return data.data;
        },
        refetchInterval: 30000,
        enabled,
        placeholderData: keepPreviousData,
    });
}

/** How many devices are down the whole range and older than the threshold (what hiding them leaves out). */
export function useOutageLongDown(q: OutageQuery & { range: OutageRange }, enabled = true) {
    // The count is of the hidden ones, whatever the list is showing.
    const params = { ...filterParams({ ...q, longDown: undefined }), ...(q.longDownAfter !== undefined ? { long_down_after: q.longDownAfter } : {}) };
    return useQuery({
        queryKey: outageKeys.longDown(params),
        queryFn: async () => {
            const { data } = await apiClient.get<{ data: { devices: number } }>('/outages/long-down', { params });
            return data.data.devices;
        },
        refetchInterval: 30000,
        enabled,
        placeholderData: keepPreviousData,
    });
}

/** An opened lane's devices (the ones with the most downtime), with their downtime split by kind. */
export function useOutageLaneDevices(q: OutageQuery & { range: OutageRange }, groupBy: 'map' | 'type' | 'kind', lane: string | null, enabled = true) {
    return useQuery({
        queryKey: outageKeys.laneDevices(q, groupBy, lane),
        queryFn: async () => {
            const { data } = await apiClient.get<{ data: OutageLaneDevices }>('/outages/lanes/devices', {
                params: { ...filterParams(q), group_by: groupBy, lane },
            });
            return data.data;
        },
        refetchInterval: 30000,
        enabled: enabled && lane !== null,
    });
}
