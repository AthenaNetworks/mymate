import { useCallback, useEffect, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';

export type ToolKind = 'ping' | 'trace' | 'sweep' | 'portscan' | 'looking-glass';
export type RunStatus = 'running' | 'done' | 'stopped' | 'failed';

/** The uniform envelope every streaming tool run polls (see App\Services\Tools\ToolRun).
 *  `result` is the only kind-specific part - each tool narrows R to its own payload. */
export interface ToolRun<R = unknown> {
    run_id: string;
    kind: ToolKind;
    target: string;
    status: RunStatus;
    error: string | null;
    result: R;
}

interface RunStarted {
    run_id: string;
    kind: ToolKind;
    status: RunStatus;
}

// ---- Result payload shapes, one per streaming tool ----

export interface PingProbe {
    seq: number;
    ms: number | null;
}
export interface PingResult {
    sent: number;
    recv: number;
    loss_pct: number;
    last_ms: number | null;
    avg_ms: number | null;
    best_ms: number | null;
    worst_ms: number | null;
    stdev_ms: number | null;
    probes: PingProbe[];
}

export interface TraceHop {
    ttl: number;
    ip: string | null;
    ptr: string | null;
    sent: number;
    recv: number;
    loss_pct: number;
    last_ms: number | null;
    avg_ms: number | null;
    best_ms: number | null;
    worst_ms: number | null;
    stdev_ms: number | null;
}
export interface TraceResult {
    rounds_total: number;
    rounds_done: number;
    hops: TraceHop[];
}

export interface OpenPort {
    port: number;
    state?: string;
    service: string | null;
}
export interface PortScanResult {
    total: number;
    scanned: number;
    open: OpenPort[];
}

export interface SweepHost {
    ip: string;
    rdns: string | null;
    netbios: string | null;
    group: string | null;
    mac: string | null;
    ports: { port: number; service: string | null }[];
    pending: boolean;
}
export interface SweepResult {
    total: number;
    phase: string;
    alive: number;
    hosts: SweepHost[];
}

const START_PATHS: Record<ToolKind, string> = {
    ping: '/tools/ping',
    trace: '/tools/trace',
    sweep: '/tools/sweep',
    portscan: '/tools/portscan',
    'looking-glass': '/tools/looking-glass',
};

async function fetchRun<R>(runId: string): Promise<ToolRun<R>> {
    const { data } = await apiClient.get<ToolRun<R>>(`/tools/runs/${runId}`);
    return data;
}

/** Fire-and-forget stop, used both by the Stop button and the unmount/navigate-away cleanup.
 *  Errors are swallowed: a run that already finished 404s, and by unmount the component is gone. */
export function stopRun(runId: string): void {
    void apiClient.delete(`/tools/runs/${runId}`).catch(() => undefined);
}

/**
 * Drives one streaming tool: start a run, poll its snapshot once a second while it runs, stop
 * it on demand, and - the important part for a tool page - cancel the server-side run when the
 * component unmounts (tab switch or leaving the page), so an abandoned sweep/trace doesn't hold
 * the worker. Terminal snapshots stop polling on their own; a 404 (expired run) surfaces as an
 * error rather than an infinite retry.
 */
export function useToolRunner<R>(kind: ToolKind) {
    const [runId, setRunId] = useState<string | null>(null);

    const start = useMutation({
        mutationFn: async (body: Record<string, unknown>): Promise<RunStarted> => {
            const { data } = await apiClient.post<RunStarted>(START_PATHS[kind], body);
            return data;
        },
    });

    const query = useQuery({
        queryKey: ['tool-run', kind, runId ?? ''],
        queryFn: () => fetchRun<R>(runId as string),
        enabled: runId !== null,
        refetchInterval: (q) => (q.state.data?.status === 'running' ? 1000 : false),
        retry: false,
        gcTime: 0,
    });

    const run = query.data ?? null;

    // Same "in flight" span the device trace uses: the POST, the wait for the first poll, and the
    // run itself - so the button doesn't flicker back to idle for a second right after starting.
    const awaitingFirstPoll = runId !== null && query.data === undefined && query.error == null;
    const running = start.isPending || awaitingFirstPoll || run?.status === 'running';

    // A ref mirrors the live run id/running so the unmount cleanup sees the latest without the
    // effect re-subscribing on every poll.
    const activeRef = useRef<{ runId: string; running: boolean } | null>(null);
    useEffect(() => {
        activeRef.current = runId === null ? null : { runId, running: run === null || run.status === 'running' };
    }, [runId, run]);

    const unmountedRef = useRef(false);

    const startMutate = start.mutate;
    const begin = useCallback(
        (body: Record<string, unknown>): void => {
            const previous = activeRef.current;
            if (previous?.running) stopRun(previous.runId); // never leave two runs going at once
            setRunId(null);
            startMutate(body, {
                onSuccess: (started) => {
                    setRunId(started.run_id);
                    if (unmountedRef.current) stopRun(started.run_id); // closed during the round-trip
                },
            });
        },
        [startMutate],
    );

    const stop = useCallback((): void => {
        const active = activeRef.current;
        if (active?.running) stopRun(active.runId);
    }, []);

    // Cancel the run server-side when this tool unmounts mid-run (tab switch / navigating away).
    useEffect(
        () => () => {
            unmountedRef.current = true;
            const active = activeRef.current;
            if (active?.running) stopRun(active.runId);
        },
        [],
    );

    return {
        run,
        running,
        begin,
        stop,
        startFailed: start.isError,
        startError: start.error,
        expired: query.error != null,
    };
}

// ---- bgp.tools lookup (synchronous, cached server-side) ----

export interface BgpResult {
    query: string;
    asn: string | null;
    name: string | null;
    prefix: string | null;
    ip: string | null;
    country: string | null;
    registry: string | null;
    allocated: string | null;
    raw: string;
}

export function useBgpLookup() {
    return useMutation({
        mutationFn: async (query: string): Promise<BgpResult> => {
            const { data } = await apiClient.post<BgpResult>('/tools/bgp', { query });
            return data;
        },
    });
}

// ---- DNS lookup, WHOIS / RDAP, NTP check (FR-44: synchronous, like bgp) ----

export const DNS_TYPES = ['A', 'AAAA', 'CNAME', 'MX', 'NS', 'TXT', 'SOA', 'SRV', 'CAA', 'PTR'] as const;
export type DnsType = (typeof DNS_TYPES)[number] | 'ALL';

export interface DnsRecord {
    name: string;
    type: string;
    ttl: number;
    data: string;
}

export interface DnsQueryResult {
    type: string;
    ok: boolean;
    error?: string;
    rcode?: string;
    flags?: { aa: boolean; ra: boolean; ad: boolean; tc: boolean };
    tcp?: boolean;
    answers?: DnsRecord[];
    authority?: DnsRecord[];
    time_ms: number;
}

export interface DnsResult {
    name: string;
    server: string;
    queries: DnsQueryResult[];
}

export function useDnsLookup() {
    return useMutation({
        mutationFn: async (v: { name: string; type: DnsType; server?: string }): Promise<DnsResult> =>
            (await apiClient.post<DnsResult>('/tools/dns', v)).data,
    });
}

export interface WhoisResult {
    query: string;
    kind: 'domain' | 'ip' | 'asn';
    source: 'rdap' | 'whois';
    server: string;
    summary: Record<string, string | string[] | boolean>;
    raw: string;
}

export function useWhoisLookup() {
    return useMutation({
        mutationFn: async (query: string): Promise<WhoisResult> => (await apiClient.post<WhoisResult>('/tools/whois', { query })).data,
    });
}

export interface NtpSample {
    version: number;
    stratum: number;
    leap: string;
    reference: string;
    poll_s: number;
    precision_s: number;
    root_delay_ms: number;
    root_dispersion_ms: number;
    reference_time: string | null;
    server_time: string | null;
    offset_ms: number;
    delay_ms: number;
    kiss: { code: string; meaning: string } | null;
}

export interface NtpResult {
    host: string;
    address: string | null;
    answered: boolean;
    samples: NtpSample[];
    best: NtpSample | null;
    error: string | null;
}

export function useNtpCheck() {
    return useMutation({
        mutationFn: async (target: string): Promise<NtpResult> => (await apiClient.post<NtpResult>('/tools/ntp', { target })).data,
    });
}

/** The API's message for a failed lookup (422 / validation), or a fallback. */
export function lookupError(error: unknown, fallback: string): string {
    const data = (error as { response?: { data?: { message?: string; errors?: Record<string, string[]> } } })?.response?.data;
    const first = data?.errors ? Object.values(data.errors)[0]?.[0] : undefined;
    return first ?? data?.message ?? fallback;
}

// ---- Router looking glass (FR-45): commands run on an opted-in MikroTik, polled like the others ----

export type LookingGlassCommand = 'ping' | 'traceroute' | 'route' | 'bgp';

export interface LookingGlassRouter {
    id: number;
    name: string;
    mgmt_ip: string | null;
    os_version: string | null;
    enabled: boolean;
    ready: boolean;
    reason: string | null;
}

export interface LgPingResult {
    command: 'ping';
    target: string;
    router: string;
    replies: { seq: number; host: string | null; time_ms: number | null; ttl: number | null; size: number | null; status: string | null }[];
    sent: number;
    received: number;
    loss_pct: number;
    min_ms: number | null;
    avg_ms: number | null;
    max_ms: number | null;
}

export interface LgTraceResult {
    command: 'traceroute';
    target: string;
    router: string;
    reached: boolean;
    hops: { hop: number; address: string | null; loss_pct: number; last_ms: number | null; avg_ms: number | null; best_ms: number | null; worst_ms: number | null; status: string | null }[];
}

export interface LgRoutePath {
    dst: string | null;
    active: boolean;
    protocol: string | null;
    from: string | null;
    gateway: string | null;
    immediate_gw: string | null;
    distance: number | null;
    table: string | null;
    blackhole: boolean;
    bgp: { key: string; label: string; value: string }[];
}

export interface LgRouteResult {
    command: 'route';
    target: string;
    router: string;
    prefix: string | null;
    paths: LgRoutePath[];
}

export interface LgBgpResult {
    command: 'bgp';
    router: string;
    peers: { name: string; remote_address: string | null; remote_as: string | null; role: string | null; state: 'established' | 'down' | 'disabled' | 'idle'; uptime: string | null; prefixes: number | null; last_down: string | null }[];
}

export type LookingGlassResult = LgPingResult | LgTraceResult | LgRouteResult | LgBgpResult | { command: LookingGlassCommand; router?: undefined };

export function useLookingGlassRouters() {
    return useQuery({
        queryKey: ['looking-glass', 'routers'],
        queryFn: async () => (await apiClient.get<{ data: LookingGlassRouter[] }>('/tools/looking-glass/routers')).data.data,
    });
}

export function useSetLookingGlassRouter() {
    const qc = useQueryClient();
    return useMutation({
        mutationFn: async ({ id, enabled }: { id: number; enabled: boolean }) =>
            (await apiClient.put<{ id: number; enabled: boolean; reason: string | null }>(`/devices/${id}/looking-glass`, { enabled })).data,
        onSuccess: () => void qc.invalidateQueries({ queryKey: ['looking-glass', 'routers'] }),
    });
}
