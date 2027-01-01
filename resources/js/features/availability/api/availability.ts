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

/** One site's figures (`list=sites`). */
export interface AvailabilitySite {
    id: number;
    name: string;
    kind: string;
    kind_label: string;
    figures: AvailabilityFigures;
}

/** A kind of site's figures, averaged over its devices. Only kinds with a counted device. */
export interface AvailabilityKind {
    key: string;
    label: string;
    figures: Omit<AvailabilityFigures, 'cells' | 'reboot_cells'>;
}

export type AvailabilityList = 'maps' | 'sites';

export interface Availability {
    list: AvailabilityList;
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
    maps?: AvailabilityMap[]; // list=maps
    sites?: AvailabilitySite[]; // list=sites, as the two below
    kinds?: AvailabilityKind[];
    no_site?: AvailabilityFigures | null; // the devices at none; null when there aren't any
    names: Record<string, string>;
}

/** The scope as the query string carries it, or undefined for every device. */
export function scopeParam(scope: AlertScope | null): string | undefined {
    return scope ? JSON.stringify(scope) : undefined;
}

export function useAvailability(range: EventRange, scope: AlertScope | null, list: AvailabilityList) {
    const param = scopeParam(scope);
    return useQuery({
        queryKey: ['availability', 'all', list, range, param ?? null],
        queryFn: async (): Promise<Availability> => {
            const { data } = await apiClient.get<{ data: Availability }>('/availability', { params: { range, list, scope: param } });
            return data.data;
        },
        placeholderData: keepPreviousData,
        refetchInterval: 60_000,
    });
}

/** A place as the preview's parameters: only what's there counts. */
export type PreviewWithin = { view?: string; only?: 1; submaps?: 0 | 1 };

/**
 * How many devices a filter matches, of those this viewer can see (at `within`, when given): the filter dialog's
 * "Matches N devices" line. Debounced like the admin preview.
 */
export function useAvailabilityPreview(scope: AlertScope, enabled = true, within?: PreviewWithin) {
    const key = useDebounced(JSON.stringify(scope), 300);
    return useQuery({
        queryKey: ['availability-preview', key, within ?? null] as const,
        queryFn: async (): Promise<ScopePreview> => {
            const { data } = await apiClient.get<{ data: ScopePreview }>('/availability/preview', { params: { scope: key, ...within } });
            return data.data;
        },
        enabled,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
    });
}
