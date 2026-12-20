import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { fetchDevicePage } from '../../devices/api/getDevices';
import { fetchHistory } from '../../device-page/api/devicePage';
import type { GraphRange } from '../../device-page/lib/range';
import type { FullScope } from '../../../lib/scope';
import type { Device } from '../../../types';
import type { SmokeSort } from '../lib/smokeshowStore';

// Everything here reads endpoints other pages already use: the device list (which takes the
// filter) and each device's ping history.

const PER_PAGE = 200; // the device list's limit

/** Every device the filter matches, of those this viewer can see. */
export function useSmokeDevices(scope: FullScope | null) {
    return useQuery({
        queryKey: ['smokeshow', 'devices', scope],
        queryFn: async (): Promise<Device[]> => {
            const out = new Map<number, Device>();
            for (let page = 1, last = 1; page <= last; page++) {
                const r = await fetchDevicePage({ scope: scope as FullScope, fields: 'summary', per_page: PER_PAGE, page });
                for (const d of r.data) out.set(d.id, d);
                last = r.meta.last_page;
            }
            return [...out.values()];
        },
        enabled: scope !== null,
        refetchInterval: 60_000,
    });
}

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
 * every sort but Name puts those last instead of filling the first page with empty graphs.
 */
export function sortDevices(devices: Device[], ranks: Map<number, SmokeRank> | undefined, sort: SmokeSort): Device[] {
    const list = [...devices].sort(byName);
    if (sort === 'name' || !ranks) return list;
    const keys = (d: Device): number[] => {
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
