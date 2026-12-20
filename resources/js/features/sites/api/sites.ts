import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import type { DeviceStatus, DeviceType } from '../../../types';

// The Sites page: sites, their devices, the kinds admins define, and suggested sites.
// Everything shares the ['sites'] key root with the Geo map's useSites(), so a change here
// refreshes the map's site markers too.

/** How a device got to its site. */
export type SiteSource = 'manual' | 'suggested' | 'import' | 'nearest' | 'discovery';

export interface SiteRow {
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
    /** Paused devices here (polling off): counted apart, never as down. */
    devices_paused?: number;
    /** The address blocks the devices are in, most first ("10.20.x"). */
    blocks?: string[];
    /** The discovery ranges whose new devices are put here. */
    ranges?: { id: number; cidr: string; label: string | null }[];
    /** How the devices got here: source => count. */
    sources?: Partial<Record<SiteSource | 'unknown', number>>;
}

export interface SiteInput {
    name: string;
    kind: string;
    latitude: number | null;
    longitude: number | null;
    address: string | null;
    external_ref: string | null;
    note: string | null;
}

export interface SiteDevice {
    id: number;
    name: string;
    alias: string | null;
    mgmt_ip: string | null;
    device_type: DeviceType;
    status: DeviceStatus;
    /** Polling is off, so `status` is the last reading. Older servers leave these out. */
    paused?: boolean;
    paused_at?: string | null;
    site_source: SiteSource | null;
}

export interface SiteCandidate extends SiteDevice {
    site: { id: number; name: string } | null;
    /** Already at this site. */
    here: boolean;
    /** The grouping it falls in, when it has no site (a router's name, or "10.20.x"). */
    grouping: string | null;
}

export interface SiteKind {
    id: number;
    key: string;
    label: string;
    sort: number;
    site_count: number;
}

export interface SiteSuggestion {
    key: string;
    found_by: 'router' | 'block' | 'site';
    /** A name from the router's name, the existing site's name, or null for an address block. */
    name: string | null;
    site: { id: number; name: string } | null;
    router: { id: number; name: string } | null;
    blocks: string[];
    device_count: number;
    devices_down: number;
    types: Partial<Record<DeviceType, number>>;
    sample: string[];
    devices: { id: number; name: string; mgmt_ip: string | null; device_type: DeviceType; status: DeviceStatus; paused?: boolean }[];
}

/** A device at no site, with the grouping it falls in and the maps it's on. */
export interface UnsitedDevice extends SiteDevice {
    /** Taken off a site by hand: nothing automatic puts it back. */
    manual: boolean;
    group: {
        key: string;
        kind: 'router' | 'block' | 'site';
        /** The router's name, the block ("10.4"), or the site's name. */
        label: string;
        /** For a site grouping: behind a device there (topology), or most of its block is there. */
        via: 'topology' | 'block' | 'site' | null;
        site_id: number | null;
    } | null;
    /** Its address block, "10.20.x". */
    block: string | null;
    maps: { id: number; name: string }[];
}

export interface ApplyItem {
    name?: string | null;
    kind?: string | null;
    keys: string[];
}

export const sitesKeys = {
    all: ['sites'] as const,
    list: () => [...sitesKeys.all, 'list'] as const,
    page: () => [...sitesKeys.all, 'page'] as const,
    devices: (id: number) => [...sitesKeys.all, 'devices', id] as const,
    candidates: (id: number, by: string, value: string) => [...sitesKeys.all, 'candidates', id, by, value] as const,
    suggestions: () => [...sitesKeys.all, 'suggestions'] as const,
    unsited: () => [...sitesKeys.all, 'unsited'] as const,
    kinds: () => ['site-kinds'] as const,
};

/** Sites with counts, address blocks and how their devices got there. */
export function useSitesPage() {
    return useQuery({
        queryKey: sitesKeys.page(),
        queryFn: async (): Promise<SiteRow[]> => (await apiClient.get<{ data: SiteRow[] }>('/sites')).data.data,
    });
}

export function useSiteDevices(siteId: number | null) {
    return useQuery({
        queryKey: sitesKeys.devices(siteId ?? 0),
        enabled: siteId !== null,
        queryFn: async (): Promise<SiteDevice[]> => (await apiClient.get<{ data: SiteDevice[] }>(`/sites/${siteId}/devices`)).data.data,
    });
}

export type CandidateBy = 'q' | 'behind' | 'cidr';

export function useSiteCandidates(siteId: number, by: CandidateBy, value: string) {
    const v = value.trim();
    return useQuery({
        queryKey: sitesKeys.candidates(siteId, by, v),
        enabled: v !== '' && (by !== 'q' || v.length >= 2),
        placeholderData: keepPreviousData,
        // A bad range or address is a 422: show it at once rather than after three retries.
        retry: false,
        queryFn: async (): Promise<{ data: SiteCandidate[]; meta: { total: number } }> =>
            (await apiClient.get(`/sites/${siteId}/candidates`, { params: { [by]: v } })).data,
    });
}

export function useSiteKinds() {
    return useQuery({
        queryKey: sitesKeys.kinds(),
        queryFn: async (): Promise<SiteKind[]> => (await apiClient.get<{ data: SiteKind[] }>('/site-kinds')).data.data,
        staleTime: 60_000,
    });
}

/** Suggested sites. Admin-only on the server, so only ask when the operator is one. */
export function useSiteSuggestions(enabled: boolean) {
    return useQuery({
        queryKey: sitesKeys.suggestions(),
        enabled,
        queryFn: async (): Promise<SiteSuggestion[]> => (await apiClient.get<{ data: SiteSuggestion[] }>('/site-suggestions')).data.data,
    });
}

/** Devices at no site. Admin-only on the server, so only ask when the operator is one. */
export function useUnsitedDevices(enabled: boolean) {
    return useQuery({
        queryKey: sitesKeys.unsited(),
        enabled,
        queryFn: async (): Promise<UnsitedDevice[]> => (await apiClient.get<{ data: UnsitedDevice[] }>('/sites/unsited')).data.data,
    });
}

function useInvalidateSites() {
    const qc = useQueryClient();
    return () => {
        qc.invalidateQueries({ queryKey: sitesKeys.all });
        qc.invalidateQueries({ queryKey: sitesKeys.kinds() });
        qc.invalidateQueries({ queryKey: ['geo'] });
    };
}

export function useSaveSite() {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async ({ id, ...input }: Partial<SiteInput> & { id?: number }): Promise<SiteRow> => {
            const { data } = id
                ? await apiClient.put<{ data: SiteRow }>(`/sites/${id}`, input)
                : await apiClient.post<{ data: SiteRow }>('/sites', input);
            return data.data;
        },
        onSuccess: done,
    });
}

/** Give several sites one kind. Resolves to how many changed. */
export function useSetSitesKind() {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async ({ siteIds, kind }: { siteIds: number[]; kind: string }): Promise<number> =>
            (await apiClient.post<{ data: { updated: number } }>('/sites/kind', { site_ids: siteIds, kind })).data.data.updated,
        onSuccess: done,
    });
}

export function useDeleteSite() {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async (id: number): Promise<void> => {
            await apiClient.delete(`/sites/${id}`);
        },
        onSuccess: done,
    });
}

export function useAddSiteDevices(siteId: number) {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async (deviceIds: number[]): Promise<number> =>
            (await apiClient.post<{ data: { assigned: number } }>(`/sites/${siteId}/devices`, { device_ids: deviceIds })).data.data.assigned,
        onSuccess: done,
    });
}

/** Put devices at a site by hand, the site chosen at call time (the unsited list's Move). */
export function useMoveDevicesToSite() {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async ({ siteId, deviceIds }: { siteId: number; deviceIds: number[] }): Promise<number> =>
            (await apiClient.post<{ data: { assigned: number } }>(`/sites/${siteId}/devices`, { device_ids: deviceIds })).data.data.assigned,
        onSuccess: done,
    });
}

export function useRemoveSiteDevices(siteId: number) {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async (deviceIds: number[]): Promise<number> =>
            (await apiClient.post<{ data: { removed: number } }>(`/sites/${siteId}/devices/remove`, { device_ids: deviceIds })).data.data.removed,
        onSuccess: done,
    });
}

export function useApplySuggestions() {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async (sites: ApplyItem[]): Promise<{ created: number; assigned: number; sites: number[] }> =>
            (await apiClient.post('/site-suggestions/apply', { sites })).data.data,
        onSuccess: done,
    });
}

export function useSaveSiteKind() {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async ({ id, label }: { id?: number; label: string }): Promise<SiteKind> => {
            const { data } = id
                ? await apiClient.patch<{ data: SiteKind }>(`/site-kinds/${id}`, { label })
                : await apiClient.post<{ data: SiteKind }>('/site-kinds', { label });
            return data.data;
        },
        onSuccess: done,
    });
}

export function useOrderSiteKinds() {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async (keys: string[]): Promise<void> => {
            await apiClient.post('/site-kinds/order', { keys });
        },
        onSuccess: done,
    });
}

export function useDeleteSiteKind() {
    const done = useInvalidateSites();
    return useMutation({
        mutationFn: async (id: number): Promise<void> => {
            await apiClient.delete(`/site-kinds/${id}`);
        },
        onSuccess: done,
    });
}

/** A kind's label from its key, falling back to the key itself. */
export function kindLabel(kinds: SiteKind[] | undefined, key: string): string {
    return kinds?.find((k) => k.key === key)?.label ?? key;
}

export const SOURCE_LABEL: Record<SiteSource, string> = {
    manual: 'By hand',
    suggested: 'Suggestion',
    import: 'CSV import',
    nearest: 'Nearest site',
    discovery: 'Discovery range',
};
