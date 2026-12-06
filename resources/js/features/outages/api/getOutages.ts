import { keepPreviousData, useInfiniteQuery, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { DeviceType, Outage, OutageHistogram, OutageRange } from '../../../types';

export type OutageQuery = {
    state?: 'open' | 'closed';
    q?: string; // search: device name, alias or IP, the cause, or a map it's on
    mapId?: number; // only devices on this map...
    submaps?: boolean; // ...and its sub-maps (default true)
    deviceTypes?: DeviceType[]; // any of these types (empty/absent = every type)
    minDuration?: number; // seconds: hide resolved outages shorter than this
    range?: OutageRange; // started in this range (on the viewer's clock), plus any still ongoing
    window?: { from: string; to: string }; // or: started in exactly this window (one histogram bar)
};

/** The viewer's IANA time zone, so the server lines bars up with local hours and midnights. */
const viewerTz = (): string => {
    try {
        return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
    } catch {
        return 'UTC';
    }
};

function filterParams(q: OutageQuery): Record<string, string | number | string[]> {
    const params: Record<string, string | number | string[]> = {};
    if (q.state) params.state = q.state;
    if (q.q) params.q = q.q;
    if (q.mapId !== undefined) {
        params.map_id = q.mapId;
        params.submaps = q.submaps === false ? 0 : 1;
    }
    if (q.deviceTypes && q.deviceTypes.length > 0) params.device_types = [...q.deviceTypes].sort(); // axios sends device_types[]=..
    if (q.minDuration) params.min_duration = q.minDuration;
    if (q.range) {
        params.range = q.range;
        params.tz = viewerTz();
    }
    return params;
}

export const outageKeys = {
    all: ['outages'] as const,
    list: (q: OutageQuery) => ['outages', 'list', filterParams(q), q.window ?? null] as const,
    histogram: (q: OutageQuery, groupBy: 'map' | 'type') => ['outages', 'histogram', filterParams(q), groupBy] as const,
    count: () => ['outages', 'count'] as const,
};

/** Rows per page of the list. */
export const OUTAGE_PAGE_SIZE = 100;

export interface OutagePage {
    data: Outage[];
    meta: {
        per_page: number;
        next_cursor: string | null;
        total?: number; // the first page only: everything the filters match...
        open?: number; // ...and how many of those are still down
    };
}

async function fetchOutagePage(q: OutageQuery, cursor: string | null): Promise<OutagePage> {
    const params: Record<string, string | number | string[]> = { ...filterParams(q), per_page: OUTAGE_PAGE_SIZE };
    if (q.window) {
        params.from = q.window.from;
        params.to = q.window.to;
    }
    if (cursor !== null) params.cursor = cursor;
    const { data } = await apiClient.get<OutagePage>('/outages', { params });
    return data;
}

/** The outage timeline, still-down first then newest, a page at a time ("Show more" adds the
 *  next). Polls so it stays fresh as devices go down/recover (outages aren't pushed over the
 *  socket; a status flip invalidates it early, see useMapChannel). A refetch re-reads the pages
 *  already loaded, each after the one before it. */
export function useOutagePages(filter: OutageQuery, enabled = true) {
    return useInfiniteQuery({
        queryKey: outageKeys.list(filter),
        queryFn: ({ pageParam }) => fetchOutagePage(filter, pageParam),
        initialPageParam: null as string | null,
        getNextPageParam: (last) => last.meta.next_cursor ?? undefined,
        refetchInterval: 15000,
        enabled,
        placeholderData: keepPreviousData, // switching a filter keeps the old rows up until the new ones land
    });
}

/** How many outages are still open (the nav badge). Its own small endpoint, so the badge doesn't
 *  depend on the list; polled, and refreshed early by a status flip like the list. */
export function useOpenOutageCount(enabled = true) {
    return useQuery({
        queryKey: outageKeys.count(),
        queryFn: async () => {
            const { data } = await apiClient.get<{ data: { open: number } }>('/outages/count');
            return data.data.open;
        },
        refetchInterval: 15000,
        enabled, // off for an operator the Outages page isn't open to (it would only 403)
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
