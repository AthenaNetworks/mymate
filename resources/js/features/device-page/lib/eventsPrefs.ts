import { EVENT_RANGES, type EventRange } from '../api/devicePage';

// The device page Events tab's choices, kept per browser like the Outages page's: the range the
// chart and the list share, whether the chart is a strip or lanes, and whether it's folded away.

const KEY = 'mymate.deviceEvents';

export type EventsView = 'strip' | 'lanes';

export interface EventsPrefs {
    range: EventRange;
    view: EventsView;
    collapsed: boolean;
}

const DEFAULTS: EventsPrefs = { range: '7d', view: 'strip', collapsed: false };

export function readEventsPrefs(): EventsPrefs {
    try {
        const raw = JSON.parse(window.localStorage.getItem(KEY) ?? '{}') as Partial<Record<string, unknown>>;
        return {
            range: EVENT_RANGES.includes(raw.range as EventRange) ? (raw.range as EventRange) : DEFAULTS.range,
            view: raw.view === 'lanes' ? 'lanes' : 'strip',
            collapsed: raw.collapsed === true,
        };
    } catch {
        return DEFAULTS;
    }
}

export function writeEventsPrefs(p: EventsPrefs): void {
    try {
        window.localStorage.setItem(KEY, JSON.stringify(p));
    } catch {
        // private mode or full storage: the choice just doesn't stick
    }
}
