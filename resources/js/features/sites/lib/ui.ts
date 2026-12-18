import { NAVIGATE_EVENT, navigateTo } from '../../../lib/shellStore';
import { useSyncExternalStore } from 'react';

// Shared look for the Sites page (the same tokens the Alerts and Settings pages use).
export const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
export const field =
    'w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none placeholder:text-white/30 ' +
    '[color-scheme:dark] transition duration-300 ease-fluid focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';
export const primaryBtn =
    'inline-flex items-center gap-1.5 rounded-full bg-emerald-500 px-4 py-2 text-sm font-semibold text-emerald-950 transition hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40';
export const quietBtn =
    'inline-flex items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs font-medium text-white/70 ring-1 ring-white/10 transition hover:text-white disabled:opacity-40';
export const th = 'px-3 py-2 text-left text-[11px] font-semibold uppercase tracking-wider text-white/45';
export const td = 'px-3 py-2 align-top text-sm text-white/80';

/** Where the Sites page is: the list, the suggestions, devices without a site, or one site. */
export type SitesRoute = { page: 'list' } | { page: 'suggested' } | { page: 'unsited' } | { page: 'site'; id: number };

function subscribe(cb: () => void) {
    window.addEventListener('popstate', cb);
    window.addEventListener(NAVIGATE_EVENT, cb);
    return () => {
        window.removeEventListener('popstate', cb);
        window.removeEventListener(NAVIGATE_EVENT, cb);
    };
}

export function useSitesRoute(): SitesRoute {
    const path = useSyncExternalStore(subscribe, () => window.location.pathname);
    const m = path.replace(/\/+$/, '').match(/^\/sites\/(suggested|unsited|\d+)$/i);
    if (!m) return { page: 'list' };
    const sub = m[1].toLowerCase();
    if (sub === 'suggested' || sub === 'unsited') return { page: sub };
    return { page: 'site', id: Number(m[1]) };
}

export function openSites(to: SitesRoute = { page: 'list' }): void {
    navigateTo(to.page === 'site' ? `/sites/${to.id}` : to.page === 'list' ? '/sites' : `/sites/${to.page}`);
}

/** "3 switches, 2 APs, 4 other" from type counts. */
export function typeSummary(types: Partial<Record<string, number>>): string {
    const names: Record<string, [string, string]> = {
        router: ['router', 'routers'], switch: ['switch', 'switches'], ap: ['AP', 'APs'], server: ['server', 'servers'],
    };
    const parts: string[] = [];
    let other = 0;
    for (const [type, n] of Object.entries(types)) {
        if (!n) continue;
        if (names[type]) parts.push(`${n} ${names[type][n === 1 ? 0 : 1]}`);
        else other += n;
    }
    if (other) parts.push(`${other} other`);
    return parts.join(', ');
}
