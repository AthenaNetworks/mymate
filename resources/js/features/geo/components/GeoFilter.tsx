import { useMemo, useRef, useState } from 'react';
import { Funnel } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import type { DeviceType } from '../../../types';
import type { GeoDevice } from '../api/sites';
import { NO_FILTER, type GeoFilter } from './geoLayers';
import { useEscapeToClose } from '../../../lib/useEscapeToClose';
import { isUncovered } from '../../topology/lib/keyboard';
import { keyHint, useMapKeys } from '../../topology/lib/shortcuts';

const STATUSES: { value: GeoDevice['status']; label: string; dot: string }[] = [
    { value: 'up', label: 'Up', dot: 'bg-emerald-400' },
    { value: 'down', label: 'Down', dot: 'bg-rose-500' },
    { value: 'unknown', label: 'Unknown', dot: 'bg-zinc-500' },
];

// "Other / unknown" rather than the usual "Unknown", so it can't be read as the Unknown status.
const TYPES: { value: DeviceType; label: string }[] = [
    { value: 'router', label: 'Router' },
    { value: 'switch', label: 'Switch' },
    { value: 'ap', label: 'Access point' },
    { value: 'server', label: 'Server' },
    { value: 'internet', label: 'Internet' },
    { value: 'unknown', label: 'Other / unknown' },
];

/** Whether a device passes the filter. */
export function passesFilter(d: GeoDevice, f: GeoFilter): boolean {
    return !f.hiddenStatus.includes(d.status) && !f.hiddenTypes.includes(d.device_type);
}

export const filterActive = (f: GeoFilter): boolean => f.hiddenStatus.length + f.hiddenTypes.length > 0;

// The two shortcuts. Each sets only its own section, so they combine (down routers).
const DOWN_ONLY: GeoDevice['status'][] = STATUSES.map((s) => s.value).filter((v) => v !== 'down');
const ROUTERS_ONLY: DeviceType[] = TYPES.map((t) => t.value).filter((v) => v !== 'router');
const sameSet = (a: readonly string[], b: readonly string[]) => a.length === b.length && a.every((v) => b.includes(v));

/**
 * The Geo page's Filter button and its panel: show or hide devices by status and by type. Every
 * option starts on; switching one off hides those devices (clusters re-count, as they only hold
 * what's shown). Down only and Routers only are shortcuts for their own section, and undo it when
 * tapped again. A round button like Search beside it, green with a dot while a filter is on (the
 * "N of M shown" bar gives the numbers). A popover above the button from `sm` up, a sheet along
 * the bottom on a phone.
 */
export function GeoFilterButton({ devices, filter, onChange, shown }: {
    devices: GeoDevice[];
    filter: GeoFilter;
    onChange: (f: GeoFilter) => void;
    shown: number;
}) {
    const [open, setOpen] = useState(false);
    const active = filterActive(filter);
    const statusOn = filter.hiddenStatus.length > 0;
    const typeOn = filter.hiddenTypes.length > 0;
    const downOnly = sameSet(filter.hiddenStatus, DOWN_ONLY);
    const routersOnly = sameSet(filter.hiddenTypes, ROUTERS_ONLY);

    useEscapeToClose(() => setOpen(false), open);

    // `F` opens the filter, as the button does. It only opens: Esc (or a click) closes it. Not
    // while typing, and not with a dialog over the button.
    const button = useRef<HTMLButtonElement>(null);
    useMapKeys((e) => {
        if ((e.key !== 'f' && e.key !== 'F') || open || !isUncovered(button.current)) return false;
        setOpen(true);
        return true;
    });

    // Counts are of every placed device, whatever the filter, so a hidden option still says how
    // many it would bring back.
    const counts = useMemo(() => {
        const status: Record<string, number> = {};
        const type: Record<string, number> = {};
        for (const d of devices) {
            status[d.status] = (status[d.status] ?? 0) + 1;
            type[d.device_type] = (type[d.device_type] ?? 0) + 1;
        }
        return { status, type };
    }, [devices]);

    const toggle = (key: 'hiddenStatus' | 'hiddenTypes', value: string) => {
        const list = filter[key];
        onChange({ ...filter, [key]: list.includes(value) ? list.filter((v) => v !== value) : [...list, value] });
    };
    // A section shortcut: plain text, a tinted pill while it's what the section shows.
    const shortcut = (on: boolean, tone: 'rose' | 'emerald') =>
        `h-8 rounded-md px-1.5 text-[13px] transition-colors sm:h-auto sm:py-0.5 sm:text-[11px] ${
            tone === 'rose'
                ? on ? 'bg-rose-500/20 font-semibold text-rose-200 ring-1 ring-rose-400/40' : 'text-rose-300 hover:text-rose-200'
                : on ? 'bg-emerald-500/20 font-semibold text-emerald-200 ring-1 ring-emerald-400/40' : 'text-emerald-300 hover:text-emerald-200'
        }`;
    const chip = (on: boolean) =>
        `flex h-11 items-center gap-2 rounded-xl px-2.5 text-[13px] font-medium ring-1 transition-colors sm:h-[34px] sm:rounded-lg sm:text-xs ${
            on ? 'bg-white/[0.08] text-white ring-white/20 hover:bg-white/[0.11]' : 'text-white/40 line-through ring-white/[0.08] hover:text-white/60'
        }`;

    return (
        <>
            <button
                ref={button}
                type="button"
                onClick={() => setOpen((o) => !o)}
                title={`Show or hide devices by status and type (${keyHint('filter')})`}
                aria-label={active ? `Filter devices (${[statusOn && 'status', typeOn && 'type'].filter(Boolean).join(' and ')} filtered)` : 'Filter devices'}
                aria-haspopup="dialog"
                aria-expanded={open}
                className={`relative grid h-9 w-9 shrink-0 place-items-center rounded-full bg-surface/95 shadow-[0_10px_30px_-10px_rgba(0,0,0,0.9)] ring-1 backdrop-blur-xl transition-colors ${
                    active || open ? 'text-emerald-300 ring-emerald-400/45' : 'text-white/75 ring-white/15 hover:text-white'
                }`}
            >
                <Funnel weight="bold" className="h-[18px] w-[18px]" />
                {active && <span aria-hidden="true" className="absolute right-0 top-0 h-2.5 w-2.5 rounded-full bg-emerald-400 ring-2 ring-surface" />}
            </button>

            {open && (
                <>
                    <button aria-label="Close filter" tabIndex={-1} className="fixed inset-0 z-10 cursor-default bg-black/50 sm:bg-transparent" onClick={() => setOpen(false)} />
                    <section
                        role="dialog"
                        aria-label="Filter devices"
                        className="fixed inset-x-0 bottom-0 z-20 flex flex-col gap-3.5 rounded-t-2xl bg-surface px-4 pb-5 pt-2 shadow-[0_-20px_50px_-15px_rgba(0,0,0,0.9)] ring-1 ring-white/10 sm:absolute sm:inset-x-auto sm:bottom-11 sm:left-0 sm:w-[360px] sm:gap-3 sm:rounded-2xl sm:bg-surface/95 sm:p-3 sm:pt-3 sm:backdrop-blur-xl"
                    >
                        <div className="mx-auto h-1 w-10 rounded-full bg-white/20 sm:hidden" />
                        <div className="flex items-center gap-2">
                            <span className="flex-1 text-base font-semibold text-white sm:text-[13px]">Show devices</span>
                            {active && (
                                <button type="button" onClick={() => onChange(NO_FILTER)} className="h-9 px-1.5 text-sm text-emerald-300 hover:text-emerald-200 sm:h-auto sm:text-xs">
                                    Reset
                                </button>
                            )}
                        </div>

                        <div className="space-y-2 sm:space-y-1.5">
                            <div className="flex items-center">
                                <span className="flex-1 text-[11px] font-semibold uppercase tracking-wider text-white/45 sm:text-[10px]">Status</span>
                                <button
                                    type="button"
                                    aria-pressed={downOnly}
                                    onClick={() => onChange({ ...filter, hiddenStatus: downOnly ? [] : DOWN_ONLY })}
                                    className={shortcut(downOnly, 'rose')}
                                >
                                    Down only
                                </button>
                            </div>
                            <div className="grid grid-cols-3 gap-2 sm:gap-1.5">
                                {STATUSES.map((st) => {
                                    const on = !filter.hiddenStatus.includes(st.value);
                                    return (
                                        <button key={st.value} type="button" aria-pressed={on} onClick={() => toggle('hiddenStatus', st.value)} className={chip(on)}>
                                            <span className={`h-2 w-2 shrink-0 rounded-full ${st.dot} ${on ? '' : 'opacity-40'}`} />
                                            <span className="flex-1 text-left">{st.label}</span>
                                            <span className="font-mono text-[11px] opacity-60">{counts.status[st.value] ?? 0}</span>
                                        </button>
                                    );
                                })}
                            </div>
                        </div>

                        <div className="space-y-2 sm:space-y-1.5">
                            <div className="flex items-center">
                                <span className="flex-1 text-[11px] font-semibold uppercase tracking-wider text-white/45 sm:text-[10px]">Type</span>
                                {/* Left out when the map has no routers, so it can't empty the map. */}
                                {(counts.type.router ?? 0) > 0 && (
                                    <button
                                        type="button"
                                        aria-pressed={routersOnly}
                                        onClick={() => onChange({ ...filter, hiddenTypes: routersOnly ? [] : ROUTERS_ONLY })}
                                        className={shortcut(routersOnly, 'emerald')}
                                    >
                                        Routers only
                                    </button>
                                )}
                            </div>
                            <div className="grid grid-cols-2 gap-2 sm:gap-1.5">
                                {TYPES.map((t) => {
                                    const on = !filter.hiddenTypes.includes(t.value);
                                    return (
                                        <button key={t.value} type="button" aria-pressed={on} onClick={() => toggle('hiddenTypes', t.value)} className={chip(on)}>
                                            <DeviceTypeBadge type={t.value} className={`h-5 w-8 ${on ? '' : 'opacity-40'}`} />
                                            <span className="min-w-0 flex-1 truncate text-left">{t.label}</span>
                                            <span className="font-mono text-[11px] opacity-60">{counts.type[t.value] ?? 0}</span>
                                        </button>
                                    );
                                })}
                            </div>
                        </div>

                        <p className="hidden border-t border-white/[0.08] pt-2.5 text-xs text-white/55 sm:block">
                            Showing <strong className="font-semibold text-white">{shown}</strong> of {devices.length} devices
                        </p>
                        <button type="button" onClick={() => setOpen(false)} className="h-12 rounded-xl bg-emerald-500 text-[15px] font-semibold text-emerald-950 active:bg-emerald-400 sm:hidden">
                            Show {shown} devices
                        </button>
                    </section>
                </>
            )}
        </>
    );
}

/** "Showing 149 of 883 devices · Show all" across the top of the map while a filter hides any. */
export function GeoFilterBar({ shown, total, onClear }: { shown: number; total: number; onClear: () => void }) {
    return (
        <div role="status" className="absolute left-[68px] right-[68px] top-3 z-10 flex justify-center sm:left-1/2 sm:right-auto sm:-translate-x-1/2">
            <div className="flex h-9 items-center gap-2 rounded-full bg-surface/95 pl-3.5 pr-1.5 text-xs text-white/80 shadow-[0_10px_30px_-10px_rgba(0,0,0,0.9)] ring-1 ring-emerald-400/35 backdrop-blur-xl">
                <Funnel weight="bold" className="hidden h-3.5 w-3.5 text-emerald-300 sm:block" />
                <span className="whitespace-nowrap">
                    <strong className="font-semibold text-white">{shown}</strong> of {total}<span className="hidden sm:inline"> devices</span> shown
                </span>
                <button type="button" onClick={onClear} className="whitespace-nowrap rounded-full bg-white/[0.06] px-2.5 py-1 text-xs text-white/80 hover:bg-white/10 hover:text-white">
                    Show all
                </button>
            </div>
        </div>
    );
}
