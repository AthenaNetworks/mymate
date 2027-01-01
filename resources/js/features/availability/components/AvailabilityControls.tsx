import { useRef, useState, type ReactNode } from 'react';
import { X } from '@phosphor-icons/react';
import { SCOPE_DEVICE_TYPES, type FullScope } from '../../../lib/scope';
import { ModalShell } from '../../../components/Dialog';
import { ScopeEditor } from '../../../components/ScopeEditor';
import { EVENT_RANGES, type EventRange } from '../../device-page/api/devicePage';
import { fmtStamp } from '../../device-page/lib/format';
import { LEGEND, REBOOT_COLOUR, RebootDot } from '../../maps/components/UptimeStrip';
import { cleanScope, moreCount, onlyType, toggleType, typeLit } from '../lib/availabilityPrefs';
import type { PreviewWithin } from '../api/availability';
import type { AlertScope, DeviceType } from '../../../types';

// The controls the two availability pages share (the Availability page and a map's report), so
// they look and sit the same on both: header (range, Clear), the filter row (type chips and More
// filters on the left; sub-maps, Reboots, Hide 100% uptime and Sort on the right), the legend and
// notes above the table, and the phone's Filters sheet.

export const pill = (on: boolean) =>
    `rounded-full px-3 py-1 text-xs font-medium transition-colors duration-200 ${on ? 'bg-white/10 text-white/90 ring-1 ring-white/15' : 'text-white/50 hover:text-white/80'}`;
export const ctl = 'rounded-full bg-white/[0.04] px-3 py-1.5 text-xs text-white/75 ring-1 ring-white/10 transition-colors hover:bg-white/[0.07]';

/** "routers, except unknown" -> "Routers, except unknown". */
export function sentence(s: string): string {
    return s.charAt(0).toUpperCase() + s.slice(1);
}

/** One choice of several, as pills in a group. */
export function Segments<T extends string>({ label, options, value, onChange }: { label: string; options: { value: T; label: string; title?: string }[]; value: T; onChange: (v: T) => void }) {
    return (
        <div className="flex items-center gap-0.5 rounded-full bg-white/5 p-0.5 ring-1 ring-white/10" role="group" aria-label={label}>
            {options.map((o) => (
                <button key={o.value} type="button" onClick={() => onChange(o.value)} aria-pressed={o.value === value} title={o.title} className={pill(o.value === value)}>
                    {o.label}
                </button>
            ))}
        </div>
    );
}

export function RangePills({ value, onChange }: { value: EventRange; onChange: (r: EventRange) => void }) {
    return (
        <Segments
            label="Range"
            options={EVENT_RANGES.map((r) => ({ value: r, label: r }))}
            value={value}
            onChange={onChange}
        />
    );
}

/** An on / off switch as a pill, like the Outages chart's Reboots. */
export function Toggle({ on, onChange, label, title, dot }: { on: boolean; onChange: (on: boolean) => void; label: string; title?: string; dot?: string }) {
    return (
        <button
            type="button"
            aria-pressed={on}
            onClick={() => onChange(!on)}
            title={title}
            className={`flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium ring-1 transition-colors ${on ? 'bg-white/10 text-white/90 ring-white/15' : 'text-white/50 ring-white/10 hover:text-white/80'}`}
        >
            {dot && <span aria-hidden className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: on ? dot : 'currentColor' }} />}
            {label}
        </button>
    );
}

export function RebootsToggle({ on, onChange }: { on: boolean; onChange: (on: boolean) => void }) {
    return <Toggle on={on} onChange={onChange} label="Reboots" dot={REBOOT_COLOUR} title="Mark reboots (devices polled over SNMP, the RouterOS API or an agent; ping-only devices can't report them)" />;
}

export function HideFullToggle({ on, onChange }: { on: boolean; onChange: (on: boolean) => void }) {
    return <Toggle on={on} onChange={onChange} label="Hide 100% uptime" title="Leave out what was up the whole range with nothing recorded" />;
}

export function SortSelect<T extends string>({ options, value, onChange }: { options: { value: T; label: string }[]; value: T; onChange: (v: T) => void }) {
    return (
        <label className="flex items-center gap-2 text-xs text-white/50">
            Sort
            <select value={value} onChange={(e) => onChange(e.target.value as T)} className={`${ctl} pr-2`}>
                {options.map((s) => (
                    <option key={s.value} value={s.value}>
                        {s.label}
                    </option>
                ))}
            </select>
        </label>
    );
}

/** Puts every choice on the page back to its default; shown only when something differs. */
export function ClearButton({ onClick, title }: { onClick: () => void; title?: string }) {
    return (
        <button type="button" onClick={onClick} title={title ?? 'Put the range, filter and every choice on this page back to the defaults'} className="rounded-full px-3 py-1 text-xs text-white/60 ring-1 ring-white/10 hover:text-white/90">
            Clear
        </button>
    );
}

/**
 * The wide-screen filter row: type chips and More filters on the left, the page's own controls on
 * the right, and a line under it saying what the filter counts.
 */
export function FilterRow({
    scope,
    onScope,
    onMore,
    filterText,
    counting,
    children,
}: {
    scope: FullScope | null;
    onScope: (s: FullScope | null) => void;
    onMore: () => void;
    filterText: string | null;
    counting?: string; // "12 of 80 devices"
    children: ReactNode;
}) {
    const more = moreCount(scope);
    return (
        <div className="flex flex-col gap-2">
            <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2.5">
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="mr-0.5 text-xs text-white/45">Types</span>
                    <TypeChips scope={scope} big={false} onToggle={(t) => onScope(toggleType(scope, t))} onOnly={(t) => onScope(onlyType(scope, t))} />
                    <button type="button" onClick={onMore} className={`${ctl} ml-1`}>
                        More filters{more > 0 ? ` · ${more}` : ''}
                    </button>
                </div>
                <div className="flex flex-wrap items-center gap-2.5">{children}</div>
            </div>
            {filterText && (
                <p className="flex flex-wrap items-center gap-2 text-[11px] text-white/50">
                    Counting {counting ? `${counting}: ` : ''}
                    {filterText}
                    <button type="button" onClick={() => onScope(null)} className="rounded-full px-2 py-0.5 text-white/60 ring-1 ring-white/10 hover:text-white/90">
                        Clear filter
                    </button>
                </p>
            )}
        </div>
    );
}

/** The phone's line under the header: what the filter counts, with a cross to clear it. */
export function PhoneFilterLine({ filterText, counting, onClear }: { filterText: string; counting?: string; onClear: () => void }) {
    return (
        <div className="flex items-center gap-2 text-xs text-white/50">
            <span className="flex min-w-0 items-center gap-1 rounded-full bg-white/[0.07] py-0.5 pl-3 pr-0.5 text-white/85">
                <span className="truncate">{sentence(filterText)}</span>
                <button type="button" onClick={onClear} aria-label="Clear the device filter" className="grid h-8 w-8 shrink-0 place-items-center rounded-full text-white/50">
                    <X className="h-3.5 w-3.5" />
                </button>
            </span>
            {counting && <span className="shrink-0">{counting}</span>}
        </div>
    );
}

/** The legend and notes above the table: the same on both pages, plus a line of the page's own. */
export function LegendNotes({ reboots, keptFrom, retentionDays, note }: { reboots: boolean; keptFrom: string | null; retentionDays: number; note?: ReactNode }) {
    return (
        <div className="flex flex-col gap-1.5">
            <div className="flex flex-wrap gap-x-4 gap-y-1.5 text-[11px] text-white/60">
                {LEGEND.map((l) => (
                    <span key={l.key} className="flex items-center gap-1.5">
                        <span aria-hidden className={`h-2.5 w-2.5 rounded-[2px] ${l.swatch}`} />
                        {l.label}
                    </span>
                ))}
                <span className="flex items-center gap-1.5">
                    <span aria-hidden className="h-2 w-2 rounded-full bg-rose-500" />
                    Down now
                </span>
                {reboots && (
                    <>
                        <span className="flex items-center gap-1.5">
                            <RebootDot estimated={false} /> Reboot
                        </span>
                        <span className="flex items-center gap-1.5">
                            <RebootDot estimated /> Last boot (worked out from uptime)
                        </span>
                    </>
                )}
            </div>
            {note && <p className="text-[11px] text-white/45">{note}</p>}
            {keptFrom && (
                <p className="text-[11px] text-white/45">
                    Outages are kept for {retentionDays} days, so the time before {fmtStamp(Date.parse(keptFrom))} isn't measured.
                </p>
            )}
            {reboots && <p className="text-[11px] text-white/45">Reboots come from uptime polling (SNMP, the RouterOS API or an agent); devices that are only pinged show none.</p>}
        </div>
    );
}

/** The Outages tile's note on both pages: "3 of them parent down - 12 reboots". */
export function outagesNote(parent: number, reboots: number): string | undefined {
    return (
        [parent > 0 ? `${parent} of them parent down` : null, reboots > 0 ? `${reboots} reboot${reboots === 1 ? '' : 's'}` : null].filter(Boolean).join(' - ') || undefined
    );
}

/**
 * The phone's Filters sheet body, the same on every page that has it: the device filter, then the
 * page's own sections (sub-maps and sort on the availability pages, `children` on Outages), then
 * Reboots and the page's switches.
 */
export function FiltersSheetBody<S extends string>({
    scope,
    onScope,
    onMore,
    submaps,
    submapsLabel = 'Sub-maps',
    sorts,
    sort,
    onSort,
    showReboots,
    onReboots,
    hideFull,
    onHideFull,
    onReset,
    onDone,
    doneLabel,
    children,
}: {
    scope: FullScope | null;
    onScope: (s: FullScope | null) => void;
    onMore: () => void;
    submaps?: ReactNode;
    submapsLabel?: string;
    sorts?: { value: S; label: string }[];
    sort?: S;
    onSort?: (s: S) => void;
    showReboots: boolean;
    onReboots: (on: boolean) => void;
    hideFull?: boolean;
    onHideFull?: (on: boolean) => void;
    onReset: () => void;
    onDone: () => void;
    doneLabel: string;
    children?: ReactNode; // the page's own sections, after the device filter
}) {
    const more = moreCount(scope);
    return (
        <>
            <p className="mb-1.5 mt-1 text-[11px] uppercase tracking-wider text-white/45">Device types</p>
            <div className="flex flex-wrap gap-2">
                <TypeChips scope={scope} big onToggle={(t) => onScope(toggleType(scope, t))} onOnly={(t) => onScope(onlyType(scope, t))} />
            </div>
            <p className="mt-1.5 text-[11px] text-white/40">Tap to drop a type. Press and hold for only that type.</p>
            <button type="button" onClick={onMore} className="mt-4 flex min-h-[48px] w-full items-center justify-between rounded-xl bg-white/[0.03] px-3.5 text-left text-sm text-white/80 ring-1 ring-white/10">
                Maps, devices and exceptions
                <span className="text-xs text-white/45">{more > 0 ? `${more} set` : 'None'} ›</span>
            </button>
            {submaps && (
                <>
                    <p className="mb-1.5 mt-4 text-[11px] uppercase tracking-wider text-white/45">{submapsLabel}</p>
                    {submaps}
                </>
            )}
            {sorts && onSort && (
                <>
                    <p className="mb-1.5 mt-4 text-[11px] uppercase tracking-wider text-white/45">Sort</p>
                    {sorts.map((s) => (
                        <button
                            key={s.value}
                            type="button"
                            onClick={() => onSort(s.value)}
                            className={`flex min-h-[44px] w-full items-center justify-between rounded-lg px-3 text-left text-sm ${sort === s.value ? 'bg-emerald-500/10 text-white' : 'text-white/80'}`}
                        >
                            {s.label}
                            {sort === s.value && <span className="text-xs text-emerald-300">Selected</span>}
                        </button>
                    ))}
                </>
            )}
            {children}
            <label className="mt-3 flex min-h-[46px] items-center justify-between text-sm text-white/80">
                Reboots
                <input type="checkbox" checked={showReboots} onChange={(e) => onReboots(e.target.checked)} className="h-5 w-5 accent-emerald-500" />
            </label>
            {onHideFull && (
                <label className="flex min-h-[46px] items-center justify-between text-sm text-white/80">
                    Hide 100% uptime
                    <input type="checkbox" checked={hideFull === true} onChange={(e) => onHideFull(e.target.checked)} className="h-5 w-5 accent-emerald-500" />
                </label>
            )}
            <div className="mt-3 flex gap-2.5">
                <button type="button" onClick={onReset} className="min-h-[46px] flex-1 rounded-xl bg-white/[0.06] text-sm text-white/75">
                    Reset
                </button>
                <button type="button" onClick={onDone} className="min-h-[46px] flex-[2] rounded-xl bg-emerald-500/20 text-sm font-medium text-emerald-200">
                    {doneLabel}
                </button>
            </div>
        </>
    );
}

// --- Device-type chips: every type lit by default; click one to drop it, "only" keeps just one.

export function TypeChips({ scope, big, onToggle, onOnly }: { scope: FullScope | null; big: boolean; onToggle: (t: DeviceType) => void; onOnly: (t: DeviceType) => void }) {
    const held = useRef<{ timer: number | null; fired: boolean }>({ timer: null, fired: false });
    const startHold = (t: DeviceType) => {
        held.current.fired = false;
        held.current.timer = window.setTimeout(() => {
            held.current.fired = true;
            onOnly(t);
        }, 550);
    };
    const endHold = () => {
        if (held.current.timer !== null) window.clearTimeout(held.current.timer);
        held.current.timer = null;
    };

    return (
        <>
            {SCOPE_DEVICE_TYPES.map((o) => {
                const lit = typeLit(scope, o.value);
                const look = lit ? 'bg-white/[0.08] text-white/90 ring-white/20' : 'text-white/40 ring-white/10 line-through decoration-white/40';
                if (big) {
                    // Phone: tap drops or lights it, press and hold keeps only this one.
                    return (
                        <button
                            key={o.value}
                            type="button"
                            aria-pressed={lit}
                            onPointerDown={() => startHold(o.value)}
                            onPointerUp={endHold}
                            onPointerLeave={endHold}
                            onContextMenu={(e) => e.preventDefault()}
                            onClick={() => (held.current.fired ? (held.current.fired = false) : onToggle(o.value))}
                            className={`min-h-[38px] select-none rounded-full px-3.5 text-sm ring-1 ${look}`}
                        >
                            {o.label}
                        </button>
                    );
                }
                return (
                    <span key={o.value} className={`group flex items-center rounded-full text-[11px] font-medium ring-1 ${look}`}>
                        <button type="button" aria-pressed={lit} onClick={() => onToggle(o.value)} title={lit ? `Leave out ${o.label.toLowerCase()}` : `Count ${o.label.toLowerCase()}`} className="rounded-full py-0.5 pl-2.5 pr-2.5 group-hover:pr-1.5">
                            {o.label}
                        </button>
                        <button
                            type="button"
                            onClick={() => onOnly(o.value)}
                            aria-label={`Only ${o.label.toLowerCase()}`}
                            className="hidden rounded-full py-0.5 pr-2.5 text-[10px] text-emerald-300 no-underline hover:text-emerald-200 focus:inline group-focus-within:inline group-hover:inline"
                        >
                            only
                        </button>
                    </span>
                );
            })}
        </>
    );
}

// --- The include / except dialog.

export function FilterDialog({ scope, within, onClose, onApply }: { scope: FullScope | null; within?: PreviewWithin; onClose: () => void; onApply: (s: FullScope | null) => void }) {
    const [draft, setDraft] = useState<AlertScope>(scope ?? { type: 'combination', include: {}, exclude: {} });
    return (
        <ModalShell title="Devices to count" onClose={onClose} width="max-w-xl">
            <ScopeEditor scope={draft} onChange={setDraft} heading="Count" preview="visible" within={within} />
            <div className="mt-4 flex items-center justify-between gap-2">
                <button type="button" onClick={() => setDraft({ type: 'combination', include: {}, exclude: {} })} className="text-sm text-white/50 hover:text-white/80">
                    Clear: all devices
                </button>
                <div className="flex gap-2">
                    <button type="button" onClick={onClose} className="rounded-full px-4 py-2 text-sm font-medium text-white/60 hover:text-white/90">
                        Cancel
                    </button>
                    <button
                        type="button"
                        onClick={() => onApply(cleanScope(draft))}
                        className="rounded-full bg-emerald-500 px-4 py-2 text-sm font-semibold text-emerald-950 transition-colors hover:bg-emerald-400"
                    >
                        Apply
                    </button>
                </div>
            </div>
        </ModalShell>
    );
}
