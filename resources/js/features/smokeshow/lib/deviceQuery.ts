import type { GraphRange } from '../../device-page/lib/range';

/** The device page's Graphs tab over the same time. */
export function deviceQuery(range: GraphRange): URLSearchParams {
    const q = new URLSearchParams({ tab: 'graphs' });
    if (range.preset) q.set('range', range.preset);
    else {
        q.set('from', String(range.from));
        q.set('to', String(range.to));
    }
    return q;
}
