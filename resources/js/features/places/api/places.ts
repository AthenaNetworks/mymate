import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { viewedParams, type PlaceKind, type ViewedPlace } from '../../../lib/place';
import type { DeviceType } from '../../../types';

export interface PlaceCount {
    count: number; // every device there this viewer can see
    down: number; // of them, down now
}
export interface PlaceSite extends PlaceCount {
    id: number;
    name: string;
    kind: string;
    kind_label: string;
}
export interface PlaceMap extends PlaceCount {
    id: number;
    name: string;
    parent_map_id: number | null;
}
export interface Places {
    everything: PlaceCount;
    sites: PlaceSite[] | null; // null for a restricted operator
    maps: PlaceMap[];
}

export interface PlaceDevice {
    id: number;
    name: string;
    device_type: DeviceType;
    mgmt_ip: string | null;
    down: boolean;
}

/** What a link names: its name and, for a device, what's below it and where it is. */
export interface PlaceInfo {
    type: PlaceKind;
    id: number;
    name: string;
    only: boolean;
    device?: PlaceDevice & { below: number; below_names: string[]; site: { id: number; name: string } | null; maps: { id: number; name: string }[] };
}

export function usePlaces(enabled = true) {
    return useQuery({
        queryKey: ['places'],
        queryFn: async () => (await apiClient.get<{ data: Places }>('/places')).data.data,
        enabled,
        staleTime: 30_000,
    });
}

export function usePlaceSearch(q: string, limit: number) {
    return useQuery({
        queryKey: ['places', 'search', q, limit],
        queryFn: async () => (await apiClient.get<{ data: PlaceDevice[]; meta: { total: number } }>('/places/search', { params: { q, limit } })).data,
        enabled: q !== '',
        placeholderData: keepPreviousData,
        staleTime: 30_000,
    });
}

/** Whether a request was refused for good: there's nothing there, or it isn't this operator's. */
export function isMissing(err: unknown): boolean {
    const status = (err as { response?: { status?: number } } | null)?.response?.status;
    return status === 403 || status === 404;
}

export function usePlace(place: ViewedPlace | null) {
    return useQuery({
        queryKey: ['places', 'show', viewedParams(place)],
        queryFn: async () => (await apiClient.get<{ data: PlaceInfo }>('/places/show', { params: viewedParams(place) })).data.data,
        enabled: place !== null,
        refetchInterval: 60_000,
        retry: (count, err) => count < 2 && !isMissing(err),
    });
}
