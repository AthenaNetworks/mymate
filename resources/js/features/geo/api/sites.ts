import { useMemo } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { DeviceType } from '../../../types';

export interface Site {
    id: number;
    name: string;
    kind: string;
    latitude: number | null;
    longitude: number | null;
    address: string | null;
    external_ref: string | null;
    note: string | null;
    device_count?: number;
    devices_down?: number;
}

export const siteKeys = {
    all: ['sites'] as const,
    list: () => [...siteKeys.all, 'list'] as const,
};

/** A device as the geo map needs it - compact, so the map doesn't pull the full device list. */
export interface GeoDevice {
    id: number;
    name: string;
    /** Friendly name shown in place of the hostname, when set. */
    alias?: string | null;
    /** Management address, or null when the device has none. */
    mgmt_ip: string | null;
    status: 'up' | 'down' | 'unknown';
    device_type: DeviceType;
    site_id: number | null;
    lat: number;
    lng: number;
    /** Start of the still-open outage (ISO) - null when the device isn't currently down. */
    down_since: string | null;
}

/**
 * Compact placed-device feed for the geo map (id/name/address/type/status/site/coords only) - a fraction of
 * the full /devices payload. Refetched periodically so site health + device dots stay current.
 */
/** The Geo page's backup refresh when the server hasn't said (seconds). */
export const GEO_REFRESH_DEFAULT = 180;

/**
 * The Geo page's device feed. Status changes arrive live (useMapChannel patches this cache), so
 * the whole feed is only re-read as a backup, every `refreshSeconds` (Settings > Geo map; 0 = never),
 * when the live connection comes back, and when the tab is shown again: it catches what isn't
 * broadcast, such as new or deleted devices and other people's pins and renames.
 */
export function useGeoDevices(refreshSeconds: number = GEO_REFRESH_DEFAULT) {
    const qc = useQueryClient();
    return useQuery({
        queryKey: ['geo', 'devices'],
        queryFn: async (): Promise<GeoDevice[]> => {
            const { data } = await apiClient.get<{ data: GeoDevice[]; meta?: { movable?: GeoMovable } }>('/geo/devices');
            // Kept apart from the device list, which the live channel patches in place.
            qc.setQueryData(geoMovableKey, data.meta?.movable ?? false);
            return data.data;
        },
        refetchInterval: refreshSeconds > 0 ? refreshSeconds * 1000 : false,
        refetchOnWindowFocus: true,
    });
}

/** Which pins the caller may drag (GitHub #122): all, none, or these device ids. */
export type GeoMovable = boolean | number[];

const geoMovableKey = ['geo', 'movable'] as const;

/** The geo feed's movable set, as last read by useGeoDevices (false until then). */
export function useGeoMovable(): (id: number) => boolean {
    const { data } = useQuery({ queryKey: geoMovableKey, queryFn: (): GeoMovable => false, enabled: false, staleTime: Infinity });
    return useMemo(() => {
        const movable = data ?? false;
        if (typeof movable === 'boolean') return () => movable;
        const ids = new Set(movable);
        return (id: number) => ids.has(id);
    }, [data]);
}

/** A site-to-site backhaul link as coordinate pairs (from the OSS backbone topology). */
export interface Backhaul {
    id: number;
    media_type: string | null;
    a: [number, number]; // [lng, lat]
    b: [number, number];
}

/** Site-to-site backhaul links for the geo map (real topology, imported from the OSS). */
export function useBackhauls() {
    return useQuery({
        queryKey: ['geo', 'backhauls'],
        queryFn: async (): Promise<Backhaul[]> => {
            const { data } = await apiClient.get<{ data: Backhaul[] }>('/geo/backhauls');
            return data.data;
        },
        staleTime: 5 * 60 * 1000, // topology changes rarely
    });
}

/** All sites with their device + down counts (the geo map's primary markers). */
export function useSites() {
    return useQuery({
        queryKey: siteKeys.list(),
        queryFn: async (): Promise<Site[]> => {
            const { data } = await apiClient.get<{ data: Site[] }>('/sites');
            return data.data;
        },
    });
}
