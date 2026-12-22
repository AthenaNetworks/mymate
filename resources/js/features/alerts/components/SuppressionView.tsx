import { useState } from 'react';
import { BellSlash, CaretDown, CaretRight, Clock, MagnifyingGlass, Plus, SlidersHorizontal } from '@phosphor-icons/react';
import { ModalShell } from '../../../components/Dialog';
import { StatusDot } from '../../../components/StatusDot';
import { clockTime, timeLeft } from '../../../lib/alertSuppression';
import { validationMessage } from '../../../lib/apiClient';
import { pushToast } from '../../../lib/toast';
import { openDevicePage } from '../../device-page/lib/location';
import type { AlertConditionType, AlertEvent, AlertSuppression } from '../../../types';
import {
    useExtendSuppressions,
    useHeldAlerts,
    useSaveSuppressionDefaults,
    useStopSuppressions,
    useSuppressionDefaults,
    useSuppressions,
    type SuppressionDefaults,
} from '../api/alertSuppressions';
import { AutoSuppressionStatus } from './AutoSuppressionStatus';
import { SuppressDevicesForm } from './SuppressDevicesForm';
import { DurationField, label, primaryBtn, quietBtn, smallField, typeLabel, TypesField } from './suppressionFields';

const card = 'rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';
const headBtn = 'flex items-center gap-1.5 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs font-medium text-white/70 ring-1 ring-white/10 hover:text-white';
const SHOWN = 3; // held alerts listed before "Show all"

type Sort = 'recent' | 'left' | 'name' | 'held';
const SORTS: { value: Sort; label: string; by: (a: AlertSuppression, b: AlertSuppression) => number }[] = [
    { value: 'recent', label: 'Latest added', by: (a, b) => b.starts_at.localeCompare(a.starts_at) },
    { value: 'left', label: 'Time left', by: (a, b) => a.expires_at.localeCompare(b.expires_at) },
    { value: 'name', label: 'Name', by: (a, b) => (a.device_name ?? '').localeCompare(b.device_name ?? '', undefined, { numeric: true }) },
    { value: 'held', label: 'Alerts held', by: (a, b) => b.held_count - a.held_count },
];

/** The Suppression tab: the alert suppressed devices, adding to them, and the defaults. */
export function SuppressionView({ isAdmin, defaultsOpen, onPolicies }: { isAdmin: boolean; defaultsOpen: boolean; onPolicies: () => void }) {
    const { data: entries, isError } = useSuppressions('active');
    const stop = useStopSuppressions();
    const [panel, setPanel] = useState<'add' | 'defaults' | null>(isAdmin && defaultsOpen ? 'defaults' : null);
    const [query, setQuery] = useState('');
    const [sort, setSort] = useState<Sort>('recent');
    const [ticked, setTicked] = useState<Set<number>>(new Set());
    const [extending, setExtending] = useState<number[] | null>(null);

    const needle = query.trim().toLowerCase();
    const shown = (entries ?? [])
        .filter((e) => needle === '' || [e.device_name, e.device_ip, e.reason].some((v) => v?.toLowerCase().includes(needle)))
        .sort(SORTS.find((s) => s.value === sort)!.by);
    // Only what's on screen: an entry that ended, or is filtered out, isn't changed unseen.
    const selected = shown.filter((e) => ticked.has(e.id)).map((e) => e.id);

    const toggle = (id: number) =>
        setTicked((prev) => {
            const next = new Set(prev);
            next.has(id) ? next.delete(id) : next.add(id);
            return next;
        });

    function stopNow(ids: number[]) {
        stop.mutate(ids, {
            onSuccess: () => {
                setTicked(new Set());
                pushToast({ title: `Alerts are sent again for ${ids.length} device${ids.length === 1 ? '' : 's'}`, detail: 'If something is still wrong, one message follows.', tone: 'info' });
            },
            onError: () => pushToast({ title: "Couldn't stop suppressing", tone: 'down' }),
        });
    }

    return (
        <section className={card}>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 className="text-sm font-bold text-white">Alert suppressed devices</h2>
                    <p className="text-xs text-white/40">Still monitored, but their repeat alerts aren't sent.</p>
                </div>
                {isAdmin && panel === null && (
                    <div className="flex gap-1.5">
                        <button onClick={() => setPanel('defaults')} className={headBtn}>
                            <SlidersHorizontal weight="bold" className="h-3.5 w-3.5" /> Defaults
                        </button>
                        <button onClick={() => setPanel('add')} className={headBtn}>
                            <Plus weight="bold" className="h-3.5 w-3.5" /> Add
                        </button>
                    </div>
                )}
            </div>

            <AutoSuppressionStatus
                className="mb-4 rounded-xl bg-white/[0.02] px-3 py-2.5 ring-1 ring-white/[0.06]"
                detailed
                onSettings={isAdmin && panel !== 'defaults' ? () => setPanel('defaults') : undefined}
                onPolicies={isAdmin ? onPolicies : undefined}
            />

            {isAdmin && panel !== null && (
                <div className="mb-4 rounded-xl bg-white/[0.02] p-4 ring-1 ring-white/[0.06]">
                    {panel === 'add' ? <SuppressDevicesForm onDone={() => setPanel(null)} /> : <DefaultsPanel onDone={() => setPanel(null)} />}
                </div>
            )}

            {isError ? (
                <p className="text-xs text-rose-300">Couldn't load the list.</p>
            ) : !entries ? (
                <p className="text-xs text-white/40">Loading...</p>
            ) : entries.length === 0 ? (
                <p className="text-xs text-white/40">No alert suppressed devices.</p>
            ) : (
                <>
                    <div className="mb-2 flex flex-wrap items-center gap-2">
                        <div className="relative min-w-[10rem] flex-1">
                            <MagnifyingGlass weight="bold" className="pointer-events-none absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-white/30" />
                            <input value={query} onChange={(e) => setQuery(e.target.value)} placeholder="Search name, IP or reason" className={`${smallField} w-full py-1.5 pl-8 text-xs placeholder:text-white/30`} />
                        </div>
                        <select value={sort} aria-label="Sort" onChange={(e) => setSort(e.target.value as Sort)} className={`${smallField} py-1.5 text-xs`}>
                            {SORTS.map((s) => <option key={s.value} value={s.value}>{s.label}</option>)}
                        </select>
                    </div>
                    {isAdmin && (
                        <div className="mb-1 flex min-h-8 flex-wrap items-center gap-2 px-3 text-xs text-white/50">
                            <label className="flex cursor-pointer items-center gap-2">
                                <input
                                    type="checkbox"
                                    checked={shown.length > 0 && selected.length === shown.length}
                                    onChange={() => setTicked(selected.length === shown.length ? new Set() : new Set(shown.map((e) => e.id)))}
                                    className="h-3.5 w-3.5 cursor-pointer accent-emerald-500"
                                />
                                {selected.length > 0 ? `${selected.length} selected` : 'Select all'}
                            </label>
                            {selected.length > 0 && (
                                <>
                                    <button onClick={() => setExtending(selected)} className={headBtn}>
                                        <Clock weight="bold" className="h-3.5 w-3.5" /> Change how long
                                    </button>
                                    <button onClick={() => stopNow(selected)} disabled={stop.isPending} className={headBtn}>Stop suppressing</button>
                                </>
                            )}
                        </div>
                    )}
                    <div className="space-y-2">
                        {shown.map((e) => (
                            <EntryRow key={e.id} entry={e} ticked={isAdmin ? ticked.has(e.id) : undefined} onTick={() => toggle(e.id)} />
                        ))}
                        {shown.length === 0 && <p className="px-3 text-xs text-white/40">Nothing matches.</p>}
                    </div>
                </>
            )}

            <History />
            {extending && <ExtendDialog ids={extending} onClose={() => setExtending(null)} />}
        </section>
    );
}

function DeviceName({ entry }: { entry: AlertSuppression }) {
    return (
        <>
            <button onClick={() => openDevicePage(entry.device_id)} className="truncate text-left text-sm text-white/90 hover:underline">
                {entry.device_name}
            </button>
            <span className="truncate font-mono text-[11px] text-white/35">{entry.device_ip}</span>
        </>
    );
}

function EntryRow({ entry, ticked, onTick }: { entry: AlertSuppression; ticked?: boolean; onTick: () => void }) {
    const [open, setOpen] = useState(false);
    return (
        <div className="rounded-xl bg-white/[0.02] px-3 py-2.5 ring-1 ring-white/[0.06]">
            <div className="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                {ticked !== undefined && (
                    <input type="checkbox" checked={ticked} onChange={onTick} aria-label={`Select ${entry.device_name}`} className="h-3.5 w-3.5 cursor-pointer accent-emerald-500" />
                )}
                {entry.device_status && <StatusDot status={entry.device_status} />}
                <DeviceName entry={entry} />
                <span className="ml-auto shrink-0 text-xs tabular-nums text-white/70">{timeLeft(entry.expires_at)}</span>
            </div>
            <p className="mt-1 text-xs text-white/60">{entry.reason}</p>
            <div className="mt-1 flex flex-wrap items-center gap-x-2 text-[11px] text-white/40">
                {entry.held_count > 0 ? (
                    <button onClick={() => setOpen(!open)} aria-expanded={open} className="flex items-center gap-1 text-white/70 hover:text-white">
                        {open ? <CaretDown weight="bold" className="h-3 w-3" /> : <CaretRight weight="bold" className="h-3 w-3" />}
                        {entry.held_count} alert{entry.held_count === 1 ? '' : 's'} held
                    </button>
                ) : (
                    <span>None held</span>
                )}
                <span>since {clockTime(entry.starts_at)}</span>
                {entry.source === 'flapping' && <span>added automatically, ends after a quiet spell</span>}
                {entry.created_by_name && <span>by {entry.created_by_name}</span>}
                {entry.conditions && <span>only {entry.conditions.map(typeLabel).join(', ').toLowerCase()}</span>}
                {!entry.outage_alert && <span>no alert if it stays down</span>}
            </div>
            {open && <HeldAlerts id={entry.id} total={entry.held_count} />}
        </div>
    );
}

function outcome(e: AlertEvent): string {
    if (!e.resolved_at) return 'still wrong';
    const min = Math.max(1, Math.round((new Date(e.resolved_at).getTime() - new Date(e.fired_at).getTime()) / 60_000));
    return min < 60 ? `cleared after ${min} min` : `cleared after ${Math.floor(min / 60)} h ${min % 60} min`;
}

function HeldAlerts({ id, total }: { id: number; total: number }) {
    const { data } = useHeldAlerts(id);
    const [all, setAll] = useState(false);
    if (!data) return <p className="mt-2 text-xs text-white/40">Loading...</p>;
    const rows = all ? data : data.slice(0, SHOWN);
    return (
        <div className="mt-2 space-y-1 border-t border-white/[0.06] pt-2 text-xs">
            {rows.map((e) => (
                <div key={e.id} className="flex gap-3">
                    <span className="shrink-0 tabular-nums text-white/35">{clockTime(e.fired_at)}</span>
                    <span className="min-w-0 flex-1 text-white/75">{e.message}</span>
                    <span className="shrink-0 text-white/40">{outcome(e)}</span>
                </div>
            ))}
            {data.length > SHOWN && (
                <button onClick={() => setAll(!all)} className="text-white/50 hover:text-white">
                    {all ? 'Show fewer' : total > data.length ? `Show the latest ${data.length}` : `Show all ${data.length}`}
                </button>
            )}
        </div>
    );
}

function endedHow(e: AlertSuppression): string {
    if (e.end_reason === 'stopped') return `stopped${e.ended_by_name ? ` by ${e.ended_by_name}` : ''}`;
    if (e.end_reason === 'paused') return 'device paused';
    if (e.end_reason === 'switched_off') return 'suppressing flapping devices was switched off';
    return 'time was up';
}

function History() {
    const [open, setOpen] = useState(false);
    const { data } = useSuppressions('ended', open);
    return (
        <div className="mt-4 border-t border-white/[0.06] pt-3">
            <button onClick={() => setOpen(!open)} aria-expanded={open} className="flex items-center gap-1.5 text-xs text-white/50 hover:text-white/80">
                {open ? <CaretDown weight="bold" className="h-3 w-3" /> : <CaretRight weight="bold" className="h-3 w-3" />}
                Ended in the last 30 days
            </button>
            {open && (
                <div className="mt-2 space-y-2">
                    {!data ? (
                        <p className="text-xs text-white/40">Loading...</p>
                    ) : data.length === 0 ? (
                        <p className="text-xs text-white/40">None.</p>
                    ) : (
                        data.map((e) => (
                            <div key={e.id} className="px-3 text-xs">
                                <div className="flex items-center gap-2.5">
                                    <DeviceName entry={e} />
                                    <span className="ml-auto shrink-0 text-white/40">{e.held_count} held</span>
                                </div>
                                <p className="text-white/45">
                                    {e.reason} - ended {e.ended_at ? clockTime(e.ended_at) : ''}, {endedHow(e)}
                                </p>
                            </div>
                        ))
                    )}
                </div>
            )}
        </div>
    );
}

function ExtendDialog({ ids, onClose }: { ids: number[]; onClose: () => void }) {
    const save = useExtendSuppressions();
    const [minutes, setMinutes] = useState(240);
    return (
        <ModalShell title="Change how long" icon={<Clock weight="light" className="h-5 w-5" />} onClose={onClose}>
            <div className="space-y-4">
                <p className="text-sm text-white/60">Counted from now, for {ids.length === 1 ? 'this device' : `these ${ids.length} devices`}.</p>
                <DurationField minutes={minutes} onChange={setMinutes} />
                <div className="flex justify-end gap-2">
                    <button onClick={onClose} className={quietBtn}>Cancel</button>
                    <button
                        disabled={minutes === 0 || save.isPending}
                        onClick={() =>
                            save.mutate(
                                { ids, minutes },
                                { onSuccess: onClose, onError: (e) => pushToast({ title: "Couldn't change the time", detail: validationMessage(e), tone: 'down' }) },
                            )
                        }
                        className={primaryBtn}
                    >
                        Save
                    </button>
                </div>
            </div>
        </ModalShell>
    );
}

function DefaultsPanel({ onDone }: { onDone: () => void }) {
    const { data } = useSuppressionDefaults();
    return data ? <DefaultsForm initial={data} onDone={onDone} /> : <p className="text-xs text-white/40">Loading...</p>;
}

function DefaultsForm({ initial, onDone }: { initial: SuppressionDefaults; onDone: () => void }) {
    const save = useSaveSuppressionDefaults();
    const [types, setTypes] = useState<AlertConditionType[]>(initial.conditions);
    const [minutes, setMinutes] = useState(String(initial.outage_minutes));
    const [flapping, setFlapping] = useState(initial.flapping_enabled);
    const [quiet, setQuiet] = useState(String(initial.flapping_quiet_minutes));
    const [hours, setHours] = useState(String(initial.flapping_max_hours));
    const within = (v: string, min: number, max: number) => Number.isInteger(Number(v)) && Number(v) >= min && Number(v) <= max;
    const ready = types.length > 0 && within(minutes, 1, 1440) && within(quiet, 10, 1440) && within(hours, 1, 168) && !save.isPending;

    return (
        <form
            className="space-y-4"
            onSubmit={(e) => {
                e.preventDefault();
                if (!ready) return;
                save.mutate(
                    {
                        conditions: types,
                        outage_minutes: Number(minutes),
                        flapping_enabled: flapping,
                        flapping_quiet_minutes: Number(quiet),
                        flapping_max_hours: Number(hours),
                    },
                    { onSuccess: onDone, onError: (err) => pushToast({ title: "Couldn't save the defaults", detail: validationMessage(err), tone: 'down' }) },
                );
            }}
        >
            <div>
                <TypesField title="Alerts to hold by default" choices={initial.choices} value={types} onChange={setTypes} />
                <p className="mt-1.5 text-xs text-white/40">You can change it when you add a device. Devices already on the list follow along unless they have their own choice.</p>
            </div>
            <div>
                <label className={label} htmlFor="suppression-outage">Still alert if a device stays down for</label>
                <span className="flex items-center gap-2 text-sm text-white/60">
                    <input id="suppression-outage" type="number" min={1} max={1440} value={minutes} onChange={(e) => setMinutes(e.target.value)} className={`${smallField} w-20 text-right tabular-nums`} />
                    minutes
                </span>
                <p className="mt-1.5 text-xs text-white/40">So a real outage isn't missed. It can be switched off when you add a device.</p>
            </div>
            <div>
                <span className={label}>Flapping devices</span>
                <label className="flex cursor-pointer items-center gap-2 text-sm text-white/80">
                    <input type="checkbox" checked={flapping} onChange={(e) => setFlapping(e.target.checked)} className="h-3.5 w-3.5 cursor-pointer accent-emerald-500" />
                    Suppress a device's alerts while it's flapping
                </label>
                <p className="mt-1.5 text-xs text-white/40">
                    A device is added when a connection health policy alerts that it keeps dropping. Everyone that policy notifies is told once. Needs a
                    connection health policy that isn't on trial.
                </p>
                {flapping && (
                    <div className="mt-3 space-y-2 text-sm text-white/60">
                        <label className="flex flex-wrap items-center gap-2">
                            Send alerts again after
                            <input type="number" min={10} max={1440} value={quiet} onChange={(e) => setQuiet(e.target.value)} className={`${smallField} w-20 text-right tabular-nums`} />
                            minutes without a drop
                        </label>
                        <label className="flex flex-wrap items-center gap-2">
                            If it never stops, say so every
                            <input type="number" min={1} max={168} value={hours} onChange={(e) => setHours(e.target.value)} className={`${smallField} w-20 text-right tabular-nums`} />
                            hours
                        </label>
                    </div>
                )}
            </div>
            <div className="flex justify-end gap-2">
                <button type="button" onClick={onDone} className={quietBtn}>Cancel</button>
                <button type="submit" disabled={!ready} className={primaryBtn}>Save</button>
            </div>
        </form>
    );
}

/** Suppress alerts for a selection made elsewhere (the Devices page). */
export function SuppressDevicesDialog({ deviceIds, onClose }: { deviceIds: number[]; onClose: () => void }) {
    return (
        <ModalShell title={`Suppress alerts for ${deviceIds.length} device${deviceIds.length === 1 ? '' : 's'}`} icon={<BellSlash weight="light" className="h-5 w-5" />} onClose={onClose}>
            <SuppressDevicesForm deviceIds={deviceIds} onDone={onClose} />
        </ModalShell>
    );
}
