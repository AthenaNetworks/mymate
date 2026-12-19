import type { DeviceStatus } from '../types';
import { parseUtc } from './parseUtc';

/** "4 Nov" this year, "4 Nov 2025" otherwise; null when the pause date isn't known. */
export function pausedSince(pausedAt: string | null | undefined): string | null {
    if (!pausedAt) return null;
    const d = new Date(parseUtc(pausedAt));
    if (Number.isNaN(d.getTime())) return null;
    const sameYear = d.getFullYear() === new Date().getFullYear();
    return d.toLocaleDateString(undefined, { day: 'numeric', month: 'short', ...(sameYear ? {} : { year: 'numeric' }) });
}

/**
 * A paused device's hover text: "Paused since 4 Nov · not pinged or polled · last seen down".
 * Its status is the reading it had when it was paused, so it's given as "last seen", never as now.
 */
export function pausedTitle(status: DeviceStatus, pausedAt: string | null | undefined): string {
    const since = pausedSince(pausedAt);
    return `Paused${since ? ` since ${since}` : ''} · not pinged or polled · last seen ${status}`;
}
