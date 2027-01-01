import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { DeviceType } from '../../../types';
import type { EventRange } from '../../device-page/api/devicePage';

/** One outage in the report's range (App\Actions\Maps\GetMapAvailability). */
export interface MapAvailabilityOutage {
    id: number;
    started_at: string;
    ended_at: string | null;
    open: boolean;
    duration_s: number;
    cause: string | null;
    parent: boolean; // its parent (or one further up) was down for most of it
    until_paused?: boolean; // still running when the device was paused: it stops counting there
}

/**
 * A reboot in the report's range. `hint` says what it most likely was: planned (in maintenance),
 * part of an outage (likely power) or silent (no outage near it: back within the ping interval).
 * `estimated` marks the last boot worked out from the device's uptime when the poller didn't catch it.
 */
export interface MapAvailabilityReboot {
    at: string;
    previous_uptime_s: number | null;
    estimated: boolean;
    os_version: string | null;
    hint: 'maintenance' | 'outage' | 'silent';
}

/** A strip bucket that wasn't all up: [index, share down, share parent down, share in maintenance], each 0-1. */
export type AvailabilityBucket = [number, number, number, number];

export interface MapAvailabilityDevice {
    id: number;
    name: string;
    alias: string | null;
    device_type: DeviceType | null;
    mgmt_ip: string | null;
    status: string | null;
    monitored: boolean;
    paused?: boolean; // polling is off: measured up to paused_at (not at all when that's unknown or before the range)
    paused_at?: string | null;
    map_id: number | null; // null in a site's or a device's report
    branch_map_id: number | null; // the map directly under the report's map that it sits beneath (or that map)
    measured_from: string;
    uptime_pct: number | null; // null when it isn't monitored
    down_s: number;
    outage_count: number;
    parent_count: number;
    down_now: boolean;
    reboot_count: number; // from uptime polling: a device that's only pinged has none
    buckets: AvailabilityBucket[];
    outages: MapAvailabilityOutage[]; // oldest first, the newest 50
    reboots: MapAvailabilityReboot[]; // oldest first, the newest 50
}

export interface MapAvailability {
    map: { id: number; name: string } | null; // null when it isn't a map's
    range: EventRange;
    submaps: boolean;
    from: string;
    to: string;
    kept_from: string | null; // outages before this may have been pruned, so it isn't measured
    retention_days: number;
    bucket_count: number;
    maps: { id: number; name: string | null }[];
    summary: {
        devices: number;
        monitored: number;
        with_downtime: number;
        outages: number;
        parent_outages: number;
        reboots: number;
        down_now: number;
        paused?: number;
        avg_uptime_pct: number | null;
        all_up_pct: number | null;
    };
    devices: MapAvailabilityDevice[];
}

/**
 * The report for a place: `view` is a site, map or device ("map:12"), or "site:none" for the devices
 * with no site. `submaps` counts only for a map, `only` for a device. `scope` narrows the devices
 * (the Availability page's device filter, as JSON); undefined for all of them.
 */
export function usePlaceReport(view: string, range: EventRange, { submaps = true, only = false, scope }: { submaps?: boolean; only?: boolean; scope?: string } = {}) {
    return useQuery({
        queryKey: ['availability', 'report', view, range, submaps, only, scope ?? null],
        queryFn: async (): Promise<MapAvailability> => {
            const { data } = await apiClient.get<{ data: MapAvailability }>('/availability/report', { params: { view, range, submaps: submaps ? 1 : 0, only: only ? 1 : 0, scope } });
            return data.data;
        },
        // the last figures stay up while a choice changes them, but never another place's
        placeholderData: (last, query) => (query?.queryKey[2] === view ? keepPreviousData(last) : undefined),
        refetchInterval: 60_000,
        // somewhere that's gone or not this operator's isn't going to appear on a retry
        retry: (count, err: unknown) => count < 2 && !((err as { response?: { status?: number } })?.response?.status ?? 0).toString().startsWith('4'),
    });
}
