import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { useDebounced } from '../../devices/api/getDevices';
import type { AlertScope, ScopePreview } from '../../../types';
import type { EventRange } from '../../device-page/api/devicePage';

/** A lane slice with anyone down: [index, devices down, devices parent down (and not down themselves), up to 4 of their ids]. */
export type AvailabilityCell = [number, number, number, number[]];

/** A slice with any reboots: [index, reboots, of them with no outage (silent), of them in maintenance, up to 4 device ids]. */
export type AvailabilityRebootCell = [number, number, number, number, number[]];

/** One map's figures over a set of devices (App\Actions\Availability\GetAvailability). */
export interface AvailabilityFigures {
    devices: number;
    monitored: number;
    with_downtime: number;
    uptime_pct: number | null; // the average of its monitored devices' uptime
    down_s: number;
    outages: number;
    parent_outages: number;
    down_now: number;
    paused?: number; // paused devices (never down now)
    cells: AvailabilityCell[];
    reboots: number; // recorded by uptime polling, so only SNMP-polled devices have any
    reboots_silent: number;
    reboot_cells: AvailabilityRebootCell[];
}

export interface AvailabilityMap {
    id: number;
    name: string;
    parent_id: number | null; // null for a top-level map (or one whose parent this viewer can't see)
    position: number;
    has_children: boolean;
    own: AvailabilityFigures; // the devices placed on this map
    rolled: AvailabilityFigures | null; // those plus every map below it; null when it has none
}

export interface Availability {
    range: EventRange;
    from: string;
    to: string;
    kept_from: string | null;
    retention_days: number;
    bucket_count: number;
    filtered: boolean;
    visible_devices: number;
    summary: {
        devices: number;
        monitored: number;
        with_downtime: number;
        outages: number;
        parent_outages: number;
        down_now: number;
        paused?: number;
        avg_uptime_pct: number | null;
        all_up_pct: number | null;
        reboots: number;
        reboots_silent: number;
        on_no_map: number;
    };
    maps: AvailabilityMap[];
    names: Record<string, string>;
}

/** The scope as the query string carries it, or undefined for every device. */
export function scopeParam(scope: AlertScope | null): string | undefined {
    return scope ? JSON.stringify(scope) : undefined;
}

export function useAvailability(range: EventRange, scope: AlertScope | null) {
    const param = scopeParam(scope);
    return useQuery({
        queryKey: ['availability', range, param ?? null],
        queryFn: async (): Promise<Availability> => {
            const { data } = await apiClient.get<{ data: Availability }>('/availability', { params: { range, scope: param } });
            return data.data;
        },
        placeholderData: keepPreviousData,
        refetchInterval: 60_000,
    });
}

/**
 * How many devices a filter matches, of those this viewer can see: the filter dialog's
 * "Matches N devices" line. Debounced like the admin preview.
 */
export function useAvailabilityPreview(scope: AlertScope, enabled = true) {
    const key = useDebounced(JSON.stringify(scope), 300);
    return useQuery({
        queryKey: ['availability-preview', key] as const,
        queryFn: async (): Promise<ScopePreview> => {
            const { data } = await apiClient.get<{ data: ScopePreview }>('/availability/preview', { params: { scope: key } });
            return data.data;
        },
        enabled,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
    });
}
