import type { AlertScope, DeviceType, NetworkMap, ScopeRule } from '../types';

/**
 * Helpers for targeting scopes (alert policies, maintenance windows, custom sensors). A saved
 * scope is either the original single choice or a combination (types / sites / maps / devices, with
 * exclusions); see AlertScope. The editor works on combinations only, so an old scope is converted
 * when it's opened - and saved that way, with the same meaning (a single map stays without its
 * sub-maps).
 */

export const SCOPE_DEVICE_TYPES: { value: DeviceType; label: string }[] = [
    { value: 'router', label: 'Router' },
    { value: 'switch', label: 'Switch' },
    { value: 'ap', label: 'Access point' },
    { value: 'server', label: 'Server' },
    { value: 'internet', label: 'Internet' },
    { value: 'unknown', label: 'Unknown' },
];

/** What naming a site needs of it. */
export interface NamedSite {
    id: number;
    name: string;
}

/**
 * Fully spelled-out combination: every list present, submaps a real boolean, and the
 * `combination` type so the saved shape can be told apart from the original single choice.
 */
export interface FullScope {
    type: 'combination';
    include: Required<ScopeRule>;
    exclude: Required<ScopeRule>;
}

const emptyRule = (): Required<ScopeRule> => ({ device_types: [], site_ids: [], map_ids: [], submaps: false, device_ids: [] });

/** Any saved scope (or none) as a full combination, with the same meaning. */
export function toCombination(scope: AlertScope | null | undefined): FullScope {
    const rule = (r?: ScopeRule): Required<ScopeRule> => ({
        device_types: r?.device_types ?? [],
        site_ids: r?.site_ids ?? [],
        map_ids: r?.map_ids ?? [],
        submaps: r?.submaps ?? false,
        device_ids: r?.device_ids ?? [],
    });
    const type = 'combination' as const;
    if (!scope) return { type, include: emptyRule(), exclude: emptyRule() };
    if (scope.type === 'combination' || scope.include || scope.exclude) return { type, include: rule(scope.include), exclude: rule(scope.exclude) };
    switch (scope.type) {
        case 'device_type':
            return { type, include: { ...emptyRule(), device_types: scope.device_type ? [scope.device_type] : [] }, exclude: emptyRule() };
        case 'map':
            // The old single-map scope never included sub-maps.
            return { type, include: { ...emptyRule(), map_ids: scope.map_id ? [scope.map_id] : [] }, exclude: emptyRule() };
        case 'devices':
            return { type, include: { ...emptyRule(), device_ids: scope.device_ids ?? [] }, exclude: emptyRule() };
        default:
            return { type, include: emptyRule(), exclude: emptyRule() };
    }
}

const ruleEmpty = (r: Required<ScopeRule>) => r.device_types.length === 0 && r.site_ids.length === 0 && r.map_ids.length === 0 && r.device_ids.length === 0;

/** True when a scope covers every device with nothing excluded. */
export function isFleetWide(scope: AlertScope | null | undefined): boolean {
    const s = toCombination(scope);
    return ruleEmpty(s.include) && ruleEmpty(s.exclude);
}

/**
 * The devices a scope lists by name (to include), eg for picking their ports - less any it also
 * excepts by name. (Exceptions by type are for the caller, which has the devices' types.)
 */
export function listedDeviceIds(scope: AlertScope | null | undefined): number[] {
    const { include, exclude } = toCombination(scope);
    return include.device_ids.filter((id) => !exclude.device_ids.includes(id));
}

/** True when the scope picks devices in (types, sites, maps, listed devices) rather than starting from every device. */
export function hasIncludeRules(scope: AlertScope | null | undefined): boolean {
    return !ruleEmpty(toCombination(scope).include);
}

function typeNames(types: DeviceType[]): string {
    return types.map((t) => SCOPE_DEVICE_TYPES.find((o) => o.value === t)?.label.toLowerCase() ?? t).join(', ');
}

function mapNames(ids: number[], maps: NetworkMap[] | undefined, submaps: boolean): string {
    const names = ids.map((id) => maps?.find((m) => m.id === id)?.name ?? `map ${id}`);
    const shown = names.length > 2 ? `${names.slice(0, 2).join(', ')} +${names.length - 2}` : names.join(', ');
    return `${shown}${submaps ? ' (+ sub-maps)' : ''}`;
}

function siteNames(ids: number[], sites: NamedSite[] | undefined): string {
    const names = ids.map((id) => sites?.find((s) => s.id === id)?.name ?? `site ${id}`);
    return names.length > 2 ? `${names.slice(0, 2).join(', ')} +${names.length - 2}` : names.join(', ');
}

const count = (n: number, one: string) => `${n} ${one}${n === 1 ? '' : 's'}`;

/**
 * A short label for a list row, eg "routers, switches on Site (+ sub-maps) + 2 devices, except
 * access points, Lab", or "routers at North Yard or on Site". `maps` and `sites` turn ids into
 * names when available.
 */
export function describeScope(scope: AlertScope | null | undefined, maps?: NetworkMap[], sites?: NamedSite[]): string {
    const { include: inc, exclude: exc } = toCombination(scope);

    let what: string;
    if (inc.device_types.length === 0 && inc.site_ids.length === 0 && inc.map_ids.length === 0) {
        what = inc.device_ids.length > 0 ? count(inc.device_ids.length, 'device') : 'all devices';
    } else {
        const types = inc.device_types.length > 0 ? typeNames(inc.device_types) : 'all devices';
        const places = [
            inc.site_ids.length > 0 ? `at ${siteNames(inc.site_ids, sites)}` : null,
            inc.map_ids.length > 0 ? `on ${mapNames(inc.map_ids, maps, inc.submaps)}` : null,
        ].filter(Boolean);
        what = places.length > 0 ? `${types} ${places.join(' or ')}` : types;
        if (inc.device_ids.length > 0) what += ` + ${count(inc.device_ids.length, 'device')}`;
    }

    const except = [
        exc.device_types.length > 0 ? typeNames(exc.device_types) : null,
        exc.site_ids.length > 0 ? siteNames(exc.site_ids, sites) : null,
        exc.map_ids.length > 0 ? mapNames(exc.map_ids, maps, exc.submaps) : null,
        exc.device_ids.length > 0 ? count(exc.device_ids.length, 'device') : null,
    ].filter(Boolean);

    return except.length > 0 ? `${what}, except ${except.join(', ')}` : what;
}
