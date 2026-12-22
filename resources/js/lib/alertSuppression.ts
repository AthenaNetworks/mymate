import type { Device } from '../types';

/** Whether a device is alert suppressed now. An entry that has run out since we fetched it doesn't count. */
export function alertsSuppressed(d: Pick<Device, 'alert_suppression' | 'alerts_suppressed'>): boolean {
    if (d.alerts_suppressed !== undefined) return d.alerts_suppressed; // public wallboard: the server has already checked the time
    return !!d.alert_suppression && new Date(d.alert_suppression.expires_at).getTime() > Date.now();
}

/** "3 h 10 min left", "2 days 5 h left". */
export function timeLeft(iso: string): string {
    const min = Math.ceil((new Date(iso).getTime() - Date.now()) / 60_000);
    if (min <= 0) return 'ending now';
    const d = Math.floor(min / 1440);
    const h = Math.floor((min % 1440) / 60);
    const m = min % 60;
    if (d > 0) return `${d} day${d === 1 ? '' : 's'}${h > 0 ? ` ${h} h` : ''} left`;
    if (h > 0) return `${h} h${m > 0 ? ` ${m} min` : ''} left`;
    return `${m} min left`;
}

/** "14:20 today", "09:05 tomorrow", otherwise "Dec 24, 09:05". */
export function clockTime(at: string | Date): string {
    const d = new Date(at);
    const time = d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    const day = (offset: number) => {
        const t = new Date();
        t.setDate(t.getDate() + offset);
        return t.toDateString() === d.toDateString();
    };
    if (day(0)) return `${time} today`;
    if (day(1)) return `${time} tomorrow`;
    if (day(-1)) return `${time} yesterday`;
    return `${d.toLocaleDateString([], { month: 'short', day: 'numeric' })}, ${time}`;
}
