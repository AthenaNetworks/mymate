import { compareIp } from '../../../lib/ipSort';
import { displayName } from '../../../lib/deviceName';
import { DEVICE_TYPE_OPTIONS } from '../../outages/lib/outagePrefs';
import type { DeviceType } from '../../../types';
import type { MapAvailabilityDevice } from '../api/mapAvailability';

// The map availability report's list: how it sorts and filters, and the choices kept per browser.
// The range and "include sub-maps" live in the URL instead, so a copied link shows the same report.

export type AvailabilitySort = 'worst' | 'outages' | 'reboots' | 'name' | 'address' | 'type' | 'submap';

export const SORTS: { value: AvailabilitySort; label: string }[] = [
    { value: 'worst', label: 'Worst uptime first' },
    { value: 'outages', label: 'Most outages' },
    { value: 'reboots', label: 'Most reboots' },
    { value: 'name', label: 'Name' },
    { value: 'address', label: 'Management address' },
    { value: 'type', label: 'Type' },
    { value: 'submap', label: 'By sub-map' },
];

export interface AvailabilityPrefs {
    sort: AvailabilitySort;
    hideFull: boolean; // hide devices at 100% with no outages
    types: DeviceType[]; // none = every type
}

const KEY = 'mymate.mapAvailability';
const DEFAULTS: AvailabilityPrefs = { sort: 'worst', hideFull: false, types: [] };

export function readAvailabilityPrefs(): AvailabilityPrefs {
    try {
        const raw = JSON.parse(window.localStorage.getItem(KEY) ?? '{}') as Partial<Record<string, unknown>>;
        const known = DEVICE_TYPE_OPTIONS.map((o) => o.value);
        return {
            sort: SORTS.some((s) => s.value === raw.sort) ? (raw.sort as AvailabilitySort) : DEFAULTS.sort,
            hideFull: raw.hideFull === true,
            types: Array.isArray(raw.types) ? (raw.types as DeviceType[]).filter((t) => known.includes(t)) : [],
        };
    } catch {
        return DEFAULTS;
    }
}

export function writeAvailabilityPrefs(p: AvailabilityPrefs): void {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(p));
    } catch {
        // private mode or full storage: the choice just doesn't stick
    }
}

const collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });
const byName = (a: MapAvailabilityDevice, b: MapAvailabilityDevice) => collator.compare(displayName(a), displayName(b)) || a.id - b.id;

/** Down right now first, then lowest uptime, then most downtime; devices that aren't monitored last. */
export function worstFirst(a: MapAvailabilityDevice, b: MapAvailabilityDevice): number {
    if (a.monitored !== b.monitored) return a.monitored ? -1 : 1;
    if (a.down_now !== b.down_now) return a.down_now ? -1 : 1;
    const ua = a.uptime_pct ?? 101;
    const ub = b.uptime_pct ?? 101;
    return ua - ub || b.down_s - a.down_s || byName(a, b);
}

const typeIndex = (t: DeviceType | null) => {
    const i = DEVICE_TYPE_OPTIONS.findIndex((o) => o.value === (t ?? 'unknown'));
    return i < 0 ? DEVICE_TYPE_OPTIONS.length : i;
};

export function sortDevices(list: MapAvailabilityDevice[], sort: AvailabilitySort): MapAvailabilityDevice[] {
    const out = [...list];
    switch (sort) {
        case 'outages':
            return out.sort((a, b) => b.outage_count - a.outage_count || worstFirst(a, b));
        case 'reboots':
            return out.sort((a, b) => b.reboot_count - a.reboot_count || worstFirst(a, b));
        case 'name':
            return out.sort(byName);
        case 'address':
            return out.sort((a, b) => compareIp(a.mgmt_ip, b.mgmt_ip) || byName(a, b));
        case 'type':
            return out.sort((a, b) => typeIndex(a.device_type) - typeIndex(b.device_type) || worstFirst(a, b));
        default:
            // 'submap' sorts worst first inside each group; the page does the grouping
            return out.sort(worstFirst);
    }
}

/** At 100% with nothing recorded: what "Hide 100% uptime" leaves out. Unmonitored devices stay. */
export function isFull(d: MapAvailabilityDevice): boolean {
    return d.monitored && d.uptime_pct === 100 && d.outage_count === 0;
}

export function filterDevices(list: MapAvailabilityDevice[], prefs: AvailabilityPrefs): MapAvailabilityDevice[] {
    return list.filter((d) => (prefs.types.length === 0 || prefs.types.includes(d.device_type ?? 'unknown')) && !(prefs.hideFull && isFull(d)));
}

/** What a reboot most likely was, in words. */
export const REBOOT_HINTS: Record<'maintenance' | 'outage' | 'silent', string> = {
    maintenance: 'During maintenance: planned',
    outage: 'During or just after an outage: likely power',
    silent: 'No outage recorded: back within the ping interval',
};

/** An uptime as the report shows it: two decimals, but a clean 100%. */
export function fmtUptime(pct: number | null): string {
    if (pct === null) return '-';
    return pct >= 100 ? '100%' : `${pct.toFixed(2)}%`;
}

/** The uptime's text colour: rose under 99%, amber under 99.9%, green at 100%. */
export function uptimeTone(pct: number | null): string {
    if (pct === null) return 'text-white/40';
    if (pct < 99) return 'text-rose-300';
    if (pct < 99.9) return 'text-amber-300';
    return pct >= 100 ? 'text-emerald-300/90' : 'text-white/80';
}
