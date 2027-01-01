import { parseUtc } from '../../../lib/parseUtc';
import { niceMax } from '../../device-page/lib/format';
import type { HistoryResult } from '../../device-page/api/devicePage';

/**
 * The numbers behind a smoke graph, worked out in the browser from the ordinary ping history
 * (GET /devices/{id}/history): the graph's time is cut into steps of several stored readings, and
 * each step gets the median of its readings, how far they spread and the packet loss.
 *
 * A stored reading is the average of one ping sweep plus its jitter (slowest less fastest ping),
 * not the pings themselves, so the outermost smoke is an estimate: half the jitter either side.
 * Where the history comes from rollups a reading is itself an average over 5 minutes or an hour,
 * and the outermost smoke is that rollup's lowest and highest sweep.
 */
export interface SmokeStep {
    t: number; // start, epoch ms
    median: number | null; // null: nothing answered (or nothing was recorded)
    low: number; // the spread of the readings, outermost, whole and middle half
    high: number;
    min: number;
    max: number;
    q1: number;
    q3: number;
    loss: number | null; // 0-100; null: nothing was recorded
    readings: number;
}

export interface SmokeData {
    stepMs: number;
    steps: SmokeStep[];
    top: number | null; // a y axis maximum that suits it; null when nothing answered
    stats: { avg: number; max: number; min: number } | null; // of the medians
    now: number | null; // the newest median, when it's recent
    loss: { avg: number; max: number } | null;
}

export const SMOKE_METRICS = ['rtt_ms', 'loss_pct', 'jitter_ms'];

const MINUTE = 60;
const HOUR = 3600;
/** The history endpoint's own limit on points is 2000, which is about 33 hours of minutes. */
const MAX_POINTS = 2000;
const MAX_STEPS = 360;

/**
 * How many points to ask the history endpoint for, which is also what picks where it reads from:
 * one a minute gets the raw readings, one per 5 minutes the 5 minute rollups and one an hour the
 * hourly ones.
 */
export function smokePoints(spanSec: number): number {
    const per = spanSec <= MAX_POINTS * MINUTE ? MINUTE : spanSec <= 10 * 24 * HOUR ? 5 * MINUTE : HOUR;
    return Math.min(MAX_POINTS, Math.max(10, Math.ceil(spanSec / per)));
}

/** Loss as Smokeping colours it: the line's colour for each band, worst last. */
export const LOSS_BANDS: { upTo: number; color: string; label: string }[] = [
    { upTo: 0, color: '#22c55e', label: '0' },
    { upTo: 5, color: '#06b6d4', label: 'up to 5%' },
    { upTo: 10, color: '#3b82f6', label: 'up to 10%' },
    { upTo: 25, color: '#8b5cf6', label: 'up to 25%' },
    { upTo: 50, color: '#d946ef', label: 'up to 50%' },
    { upTo: 100, color: '#f43f5e', label: 'over 50%' },
];

export function lossBand(loss: number): number {
    const i = LOSS_BANDS.findIndex((b) => loss <= b.upTo);
    return i === -1 ? LOSS_BANDS.length - 1 : i;
}

function quantile(sorted: number[], q: number): number {
    const k = (sorted.length - 1) * q;
    const a = Math.floor(k);
    const b = Math.ceil(k);
    return sorted[a] + (sorted[b] - sorted[a]) * (k - a);
}

const mean = (v: number[]) => v.reduce((a, b) => a + b, 0) / v.length;

export function buildSmoke(r: HistoryResult, spanSec: number): SmokeData {
    const find = (metric: string) => r.series.find((s) => s.metric === metric);
    const rtt = find('rtt_ms');
    const loss = find('loss_pct');
    const jitter = find('jitter_ms');

    // At least 5 raw readings (4 rollup rows) a step, or there's no spread to draw.
    const each = Math.max(r.tier === 'raw' ? 5 : 4, Math.ceil(spanSec / (MAX_STEPS * r.step)));
    const stepMs = each * r.step * 1000;
    const origin = parseUtc(r.origin);

    interface Bin {
        rtts: number[];
        losses: number[];
        low: number;
        high: number;
    }
    // Steps start on round times, so a graph that keeps moving forward doesn't reshuffle them.
    const first = Math.floor(origin / stepMs);
    const bins: Bin[] = [];
    for (let i = 0; i < r.count; i++) {
        const b = Math.floor((origin + i * r.step * 1000) / stepMs) - first;
        while (bins.length <= b) bins.push({ rtts: [], losses: [], low: Infinity, high: -Infinity });
        const bin = bins[b];
        const l = loss?.avg[i] ?? null;
        if (l !== null) bin.losses.push(l);
        const v = rtt?.avg[i] ?? null;
        if (v === null) continue;
        bin.rtts.push(v);
        const half = r.tier === 'raw' ? (jitter?.avg[i] ?? 0) / 2 : 0;
        bin.low = Math.min(bin.low, Math.max(0, (rtt?.min?.[i] ?? v) - half));
        bin.high = Math.max(bin.high, (rtt?.max?.[i] ?? v) + half);
    }

    const steps = bins.map((bin, i): SmokeStep => {
        const v = [...bin.rtts].sort((a, b) => a - b);
        const some = v.length > 0;
        return {
            t: (first + i) * stepMs,
            median: some ? quantile(v, 0.5) : null,
            low: some ? Math.min(bin.low, v[0]) : 0,
            high: some ? Math.max(bin.high, v[v.length - 1]) : 0,
            min: some ? v[0] : 0,
            max: some ? v[v.length - 1] : 0,
            q1: some ? quantile(v, 0.25) : 0,
            q3: some ? quantile(v, 0.75) : 0,
            loss: bin.losses.length > 0 ? mean(bin.losses) : null,
            readings: Math.max(v.length, bin.losses.length),
        };
    });

    const answered = steps.filter((s) => s.median !== null);
    const medians = answered.map((s) => s.median as number);
    const losses = steps.flatMap((s) => (s.loss === null ? [] : [s.loss]));
    // The tallest 2% of steps may run off the top, so one spike doesn't flatten the rest.
    const tops = answered.map((s) => s.max).sort((a, b) => a - b);

    return {
        stepMs,
        steps,
        top: tops.length > 0 ? niceMax(quantile(tops, 0.98) * 1.15) : null,
        stats: medians.length > 0 ? { avg: mean(medians), max: medians.reduce((a, b) => Math.max(a, b)), min: medians.reduce((a, b) => Math.min(a, b)) } : null,
        // The last step may have only just begun, so the one before counts as now too.
        now: steps[steps.length - 1]?.median ?? steps[steps.length - 2]?.median ?? null,
        loss: losses.length > 0 ? { avg: loss?.stats.avg ?? mean(losses), max: losses.reduce((a, b) => Math.max(a, b)) } : null,
    };
}
