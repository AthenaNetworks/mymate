import { keepPreviousData, useInfiniteQuery, useMutation, useQuery, useQueryClient, type InfiniteData } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

/** One received message, as `GET /api/syslog` returns it (FR-41). */
export type SyslogMessage = {
    id: number;
    received_at: string;
    source_ip: string;
    device_id: number | null;
    device_name: string | null;
    facility: number;
    severity: number;
    hostname: string | null;
    program: string | null;
    message: string;
};

export type SyslogRange = '15m' | '1h' | '6h' | '24h' | '7d' | '30d';

export type SyslogFilters = {
    deviceId?: number;
    sourceIp?: string;
    unmatched?: boolean;
    severity?: number; // this or worse
    facility?: number;
    program?: string;
    q?: string;
    range?: SyslogRange;
};

export type SyslogSender = {
    id: number;
    source_ip: string;
    last_hostname: string | null;
    message_count: number;
    first_seen_at: string | null;
    last_seen_at: string | null;
    assigned_device_id: number | null;
    device_id: number | null;
    device_name: string | null;
    matched_by: 'assigned' | 'management_ip' | null;
};

export type SyslogStatus = {
    running: boolean;
    last_heartbeat_at: string | null;
    port: number;
    tcp: boolean;
    store_unmatched: boolean;
    max_rate: number;
    retention_days: number;
    last_minute: number;
    received: number;
    dropped: number;
    last_message_at: string | null;
    sources: number;
    unmatched_sources: number;
};

type Page = { data: SyslogMessage[]; has_more: boolean };

const PAGE_SIZE = 200;

function params(f: SyslogFilters): Record<string, string | number> {
    const p: Record<string, string | number> = {};
    if (f.deviceId !== undefined) p.device_id = f.deviceId;
    if (f.sourceIp) p.source_ip = f.sourceIp;
    if (f.unmatched) p.unmatched = 1;
    if (f.severity !== undefined) p.severity = f.severity;
    if (f.facility !== undefined) p.facility = f.facility;
    if (f.program) p.program = f.program;
    if (f.q) p.q = f.q;
    if (f.range) p.range = f.range;
    return p;
}

export const syslogKeys = {
    all: ['syslog'] as const,
    list: (f: SyslogFilters) => ['syslog', 'list', params(f)] as const,
    senders: ['syslog', 'senders'] as const,
    status: ['syslog', 'status'] as const,
};

/** Newest first, a page at a time; `fetchNextPage` loads older ones. */
export function useSyslog(filters: SyslogFilters, enabled = true) {
    return useInfiniteQuery({
        queryKey: syslogKeys.list(filters),
        queryFn: async ({ pageParam }) => {
            const { data } = await apiClient.get<Page>('/syslog', {
                params: { ...params(filters), limit: PAGE_SIZE, ...(pageParam ? { before_id: pageParam } : {}) },
            });
            return data;
        },
        initialPageParam: 0,
        getNextPageParam: (last) => (last.has_more && last.data.length > 0 ? last.data[last.data.length - 1].id : undefined),
        placeholderData: keepPreviousData,
        enabled,
    });
}

/**
 * Fetch what's arrived since the newest message on screen and put it on top of the first page,
 * so new lines appear without reloading (and losing) the older pages already loaded. Falls back
 * to a refetch when nothing is loaded yet.
 */
export async function pullNewer(qc: ReturnType<typeof useQueryClient>, filters: SyslogFilters): Promise<number> {
    const key = syslogKeys.list(filters);
    const cached = qc.getQueryData<InfiniteData<Page, number>>(key);
    const newest = cached?.pages[0]?.data[0]?.id;
    if (cached === undefined || newest === undefined) {
        await qc.invalidateQueries({ queryKey: key });
        return 0;
    }
    const { data } = await apiClient.get<Page>('/syslog', { params: { ...params(filters), limit: 500, after_id: newest } });
    if (data.data.length === 0) return 0;
    qc.setQueryData<InfiniteData<Page, number>>(key, (old) => {
        if (!old) return old;
        const [first, ...rest] = old.pages;
        const known = new Set(first.data.map((m) => m.id));
        const fresh = data.data.filter((m) => !known.has(m.id));
        return { ...old, pages: [{ ...first, data: [...fresh, ...first.data] }, ...rest] };
    });
    return data.data.length;
}

export function useSyslogSenders(enabled = true) {
    return useQuery({
        queryKey: syslogKeys.senders,
        queryFn: async () => (await apiClient.get<{ data: SyslogSender[] }>('/syslog/sources')).data.data,
        refetchInterval: 30000,
        enabled,
    });
}

export function useSyslogStatus(enabled = true) {
    return useQuery({
        queryKey: syslogKeys.status,
        queryFn: async () => (await apiClient.get<SyslogStatus>('/syslog/status')).data,
        refetchInterval: 10000,
        enabled,
    });
}

/** Assign a sender to a device, or clear it (null). Its stored messages follow. */
export function useAssignSender() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ id, deviceId }: { id: number; deviceId: number | null }) =>
            (await apiClient.patch<{ messages_moved: number }>(`/syslog/sources/${id}`, { device_id: deviceId })).data,
        onSuccess: () => void qc.invalidateQueries({ queryKey: syslogKeys.all }),
    });
}

export type SyslogSetupSettings = {
    advertise_address: string | null;
    advertise_port: number;
    auto_setup: boolean;
};

export type SyslogSetupResult = {
    queued: number[];
    skipped: { id: number; name: string; reason: string }[];
};

const settingsKey = ['syslog', 'settings'] as const;

/** Automatic setup settings (FR-43): where devices send syslog, and whether to set up new ones. */
export function useSyslogSetupSettings() {
    return useQuery({
        queryKey: settingsKey,
        queryFn: async () => (await apiClient.get<SyslogSetupSettings>('/syslog/settings')).data,
    });
}

export function useSaveSyslogSetupSettings() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async (v: SyslogSetupSettings) => (await apiClient.put<SyslogSetupSettings>('/syslog/settings', v)).data,
        onSuccess: (data) => qc.setQueryData(settingsKey, data),
    });
}

/**
 * Push (enable) or remove (disable) syslog config on MikroTik devices over the RouterOS API.
 * The server queues one job per device and says which it skipped and why.
 */
export function useSyslogSetup() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ deviceIds, action }: { deviceIds: number[]; action: 'enable' | 'disable' }) =>
            (await apiClient.post<SyslogSetupResult>('/syslog/setup', { device_ids: deviceIds, action })).data,
        onSuccess: () => void qc.invalidateQueries({ queryKey: ['devices'] }),
    });
}

export interface SyslogRuleTestResult {
    scanned: number;
    matched: number;
    examples: SyslogMessage[];
}

/** Try a syslog alert rule (FR-42) on the latest stored messages before saving the policy. */
export function useTestSyslogRule() {
    return useMutation({
        mutationFn: async (rule: { pattern: string; match?: 'text' | 'regex'; severity?: number; program?: string }) =>
            (await apiClient.post<{ data: SyslogRuleTestResult }>('/syslog/rule-test', rule)).data.data,
    });
}

/** When the device's newest stored message arrived, for "configured but nothing arriving". */
export function useLatestSyslogAt(deviceId: number) {
    return useQuery({
        queryKey: ['syslog', 'latest', deviceId],
        queryFn: async () => (await apiClient.get<Page>('/syslog', { params: { device_id: deviceId, limit: 1 } })).data.data[0]?.received_at ?? null,
        refetchInterval: 30000,
    });
}
