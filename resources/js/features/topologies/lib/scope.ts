import type { Scope } from '../api/topologies';

/** A wider check that this one was narrowed from. */
export type Step = Scope;

const step = (s: Step) => `${s.kind}.${s.id}`;

/** "site.3,device.41" from the address, outermost first. Anything malformed is dropped. */
export function parseTrail(raw: string | null): Step[] {
    return (raw ?? '').split(',').flatMap((p) => {
        const m = p.match(/^(site|map|device)\.(\d{1,18})$/);
        return m ? [{ kind: m[1], id: Number(m[2]) } as Step] : [];
    }).slice(-10);
}

export const trailText = (trail: Step[]) => trail.map(step).join(',');

export function scopeUrl(scope: Scope, trail: Step[], view: string | null): string {
    const q = [view ? `view=${view}` : '', trail.length > 0 ? `trail=${trailText(trail)}` : ''].filter(Boolean).join('&');
    return `/topologies/${scope.kind}/${scope.id}${q ? `?${q}` : ''}`;
}

/** Where each diagram was left, so going back to one finds the same place. Forgotten on the list page. */
interface Place {
    viewport: { x: number; y: number; zoom: number };
    open: ReadonlySet<string>;
}
const places = new Map<string, Place>();

export const placeOf = (s: Scope) => places.get(step(s));
export const rememberPlace = (s: Scope, p: Place) => void places.set(step(s), p);
export const forgetPlaces = () => places.clear();
