import { useState } from 'react';
import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { devicePageKeys, fetchHistory, type HistoryParams, type HistoryResult } from '../../device-page/api/devicePage';
import type { GraphRange } from '../../device-page/lib/range';
import type { FullScope } from '../../../lib/scope';
import type { Device, DeviceType } from '../../../types';
import { worstOf, type Place, type QuickView } from '../lib/place';
import type { SmokeSort } from '../lib/smokeshowStore';

// The menu and the devices come from Smokeshow's own endpoints, which know each device's place in
// the topology. The graphs read the ping history every other page uses.

/** A device with its place: the nearest one above it that's also shown, and the port it's on there. */
export interface SmokeDevice extends Device {
    tree_parent_id: number | null;
    tree_port: string | null;
}

export interface MenuEntry {
    id: number;
    name: string;
    count: number;
    down: number;
}

export interface SmokeMenuData {
    quick: Partial<Record<QuickView, number | null>>;
    maps: (MenuEntry & { parent_map_id: number | null })[];
    kinds: { key: string; label: string; sites: MenuEntry[] }[];
}

export function useSmokeMenu() {
    return useQuery({
        queryKey: ['smokeshow', 'menu'],
        queryFn: async (): Promise<SmokeMenuData> => (await apiClient.get<{ data: SmokeMenuData }>('/smokeshow/menu')).data.data,
        refetchInterval: 60_000,
    });
}

/** The devices of a place, or every one a custom smokeshow's filter matches. */
export function useSmokeDevices(of: Place | FullScope) {
    const params = 'kind' in of ? { [of.kind]: of.id } : { scope: JSON.stringify(of) };
    return useQuery({
        queryKey: ['smokeshow', 'devices', params],
        queryFn: async () => (await apiClient.get<{ data: { name: string | null; devices: SmokeDevice[] } }>('/smokeshow/devices', { params })).data.data,
        // The worst ones change all the time: slowly enough here to read the graphs.
        refetchInterval: 'kind' in of && worstOf(of) ? 5 * 60_000 : 60_000,
    });
}

export interface FoundDevice {
    id: number;
    name: string;
    device_type: DeviceType;
    site: { id: number; name: string } | null;
}

export function useSmokeSearch(q: string) {
    return useQuery({
        queryKey: ['smokeshow', 'search', q],
        enabled: q.length >= 2,
        placeholderData: keepPreviousData,
        queryFn: async () => (await apiClient.get<{ data: FoundDevice[]; meta: { more: boolean } }>('/smokeshow/search', { params: { q } })).data,
    });
}

/** The ping history of a device, or of several alike ones as one graph. Only fetched while `enabled`. */
export function useSmokeHistory(ids: number[], q: HistoryParams, enabled: boolean, live: boolean) {
    const one = ids.length === 1;
    return useQuery({
        queryKey: one ? devicePageKeys.history(ids[0], q) : ['smokeshow', 'group', ids, q],
        queryFn: async (): Promise<GroupHistory> => {
            if (one) return fetchHistory(ids[0], q);
            const params = { ids: ids.join(','), from: new Date(q.from * 1000).toISOString(), to: new Date(q.to * 1000).toISOString(), points: q.points };
            return (await apiClient.get<{ data: GroupHistory }>('/smokeshow/group-history', { params })).data.data;
        },
        enabled,
        placeholderData: keepPreviousData,
        staleTime: 30_000,
        refetchInterval: live && enabled ? 60_000 : false,
    });
}

/** `worst`: the device that lost the most, when it's several. */
type GroupHistory = HistoryResult & { worst?: { device_id: number; loss_pct: number } | null };

/** A device's averages over the range; a null latency means it never answered. */
export interface SmokeRank {
    loss: number | null;
    rtt: number | null;
    jitter: number | null;
}

const RANK_AT_ONCE = 4;
const RANK_EVERY = 15 * 60_000;

/**
 * Averages over the range for every device, to sort by. Asking for hourly points makes the
 * server read the hourly rollups (the 5 minute ones for a short range), a few dozen rows a
 * device, so this is far lighter than loading their graphs. A few at a time, so a big filter
 * doesn't crowd out the rest of the app. It's redone every 15 minutes rather than with every
 * refresh, which also keeps the graphs from swapping places while they're being read.
 */
export function useSmokeRanks(ids: number[], range: GraphRange, enabled: boolean) {
    const key = JSON.stringify([ids, range.live ? range.preset : [range.from, range.to]]);
    const [progress, setProgress] = useState({ key: '', done: 0 });
    const query = useQuery({
        queryKey: ['smokeshow', 'ranks', key],
        queryFn: async ({ signal }): Promise<Map<number, SmokeRank>> => {
            const points = Math.min(200, Math.max(10, Math.ceil((range.to - range.from) / 3600)));
            const out = new Map<number, SmokeRank>();
            const queue = [...ids];
            let done = 0;
            let error: unknown = null;
            setProgress({ key, done });
            const worker = async () => {
                for (let id = queue.shift(); id !== undefined && !signal.aborted; id = queue.shift()) {
                    try {
                        const r = await fetchHistory(id, { family: 'ping', metrics: ['rtt_ms', 'loss_pct', 'jitter_ms'], from: range.from, to: range.to, points });
                        const avg = (metric: string) => r.series.find((s) => s.metric === metric)?.stats.avg ?? null;
                        out.set(id, { loss: avg('loss_pct'), rtt: avg('rtt_ms'), jitter: avg('jitter_ms') });
                    } catch (e) {
                        error = e; // one that fails goes last rather than losing the whole order
                    }
                    done++;
                    if (!signal.aborted) setProgress({ key, done });
                }
            };
            await Promise.all(Array.from({ length: RANK_AT_ONCE }, worker));
            if (out.size === 0 && error !== null) throw error;
            return out;
        },
        enabled: enabled && ids.length > 0,
        staleTime: RANK_EVERY,
        refetchInterval: range.live ? RANK_EVERY : false,
    });
    return { ranks: query.data, failed: query.isError, done: progress.key === key ? progress.done : 0 };
}

const byName = (a: Device, b: Device) => a.name.localeCompare(b.name, undefined, { numeric: true, sensitivity: 'base' }) || a.id - b.id;

/**
 * The devices in the chosen order. One that never answered in the range has nothing to draw, so
 * every sort but Name puts those last instead of starting with empty graphs. `now` keeps the order they came in.
 */
export function sortDevices<T extends Device>(devices: T[], ranks: Map<number, SmokeRank> | undefined, sort: SmokeSort): T[] {
    if (sort === 'now') return devices;
    const list = [...devices].sort(byName);
    if (sort === 'name' || !ranks) return list;
    const keys = (d: T): number[] => {
        if (d.paused) return [2, 0, 0]; // paused: its figures stop at the pause, so it goes last
        const r = ranks.get(d.id);
        if (!r || r.rtt === null) return [1, 0, 0];
        if (sort === 'latency') return [0, -r.rtt, 0];
        if (sort === 'jitter') return [0, -(r.jitter ?? 0), 0];
        return [0, -(r.loss ?? 0), -r.rtt];
    };
    const keyed = list.map((d) => ({ d, k: keys(d) }));
    keyed.sort((a, b) => a.k[0] - b.k[0] || a.k[1] - b.k[1] || a.k[2] - b.k[2]); // stable: ties stay by name
    return keyed.map((x) => x.d);
}
