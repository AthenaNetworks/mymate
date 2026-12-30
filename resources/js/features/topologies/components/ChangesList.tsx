import { ArrowUUpLeft, CaretDown, CaretRight } from '@phosphor-icons/react';
import { useState } from 'react';
import { relativeTime } from '../../../lib/relativeTime';
import { useCurrentUser, useIsAdmin } from '../../auth/api/auth';
import { useDebounced } from '../../devices/api/getDevices';
import { quietBtn, td } from '../../sites/lib/ui';
import { useTopologyChanges, type ChangeBatch, type CheckedDevice, type Scope } from '../api/topologies';
import { deviceCount } from '../lib/changes';
import { whoText } from '../lib/settled';
import { useHistoryState } from '../lib/historyState';
import { macHit } from '../lib/search';
import { ChangeLines } from './ChangeLines';
import { DeviceName, rowClick } from './DeviceLink';
import { SearchText } from './Hits';
import { useUndo } from './useAccept';

/** What was accepted for the devices here, newest first, with a way back. A search looks through all of it, on the server. */
export function ChangesList({ scope, search: typed, devices, selected, onSelect }: { scope: Scope; search: string; devices: CheckedDevice[]; selected: number | null; onSelect: (id: number) => void }) {
    const { data, isLoading, isError } = useTopologyChanges(scope, useDebounced(typed));
    const { undo, undoing } = useUndo();
    // The newest one is open; the rest are until they're clicked.
    const [flipped, setFlipped] = useHistoryState<ReadonlySet<string>>('batches', new Set());
    const flip = (batch: string) => setFlipped((s) => {
        const next = new Set(s);
        if (!next.delete(batch)) next.add(batch);
        return next;
    });
    // While searching they're all open, and shut one by one.
    const [shut, setShut] = useState<ReadonlySet<string>>(new Set());
    const flipShut = (batch: string) => setShut((s) => (s.has(batch) ? new Set([...s].filter((b) => b !== batch)) : new Set([...s, batch])));

    if (isLoading) return <p className="text-sm text-white/60">Loading…</p>;
    if (isError || !data) return <p className="text-sm text-rose-300">Couldn't load the changes.</p>;
    const { search, meta } = data;
    if (search && data.data.length === 0 && meta.batches > 0) return <p className="rounded-2xl bg-white/[0.02] p-5 text-sm text-white/70 ring-1 ring-white/[0.06]" aria-live="polite">Nothing changed here matches “{search}”.</p>;
    if (data.data.length === 0) {
        return <p className="rounded-2xl bg-white/[0.02] p-5 text-sm text-white/70 ring-1 ring-white/[0.06]">Nothing has been changed from this page yet. What you accept under Problems, or say about where a device is, is listed here and can be undone.</p>;
    }
    const macs = search ? new Map(devices.map((d) => [d.id, macHit(d, search)])) : null;
    return (
        <SearchText.Provider value={search}>
            <div className="flex flex-col gap-3">
                {meta.matched ? (
                    <p className="text-sm text-white/70" aria-live="polite">
                        {meta.matched.devices} {meta.matched.devices === 1 ? 'change matches' : 'changes match'}, in {meta.matched.batches} of {meta.batches} {meta.batches === 1 ? 'group' : 'groups'}. This looks through everything changed here, not only the newest.
                    </p>
                ) : <p className="text-sm text-white/70">Links and parents changed from this page. Undo puts back what was recorded before.</p>}
                {data.data.map((b, i) => (
                    <Batch key={b.batch} batch={b} macs={macs} open={macs ? !shut.has(b.batch) : (i === 0) !== flipped.has(b.batch)} onToggle={() => (macs ? flipShut : flip)(b.batch)} selected={selected} onSelect={onSelect} onUndo={undo} undoing={undoing} />
                ))}
                {meta.more && <p className="text-xs text-white/55">Only the newest {data.data.length} are shown.</p>}
            </div>
        </SearchText.Provider>
    );
}

/** `macs`: set while searching, with the MAC that matched for each device. Then only the devices that match are here, so there's no undoing the whole batch. */
function Batch({ batch: b, macs, open, onToggle, selected, onSelect, onUndo, undoing }: { batch: ChangeBatch; macs: ReadonlyMap<number, string | null> | null; open: boolean; onToggle: () => void; selected: number | null; onSelect: (id: number) => void; onUndo: (ids: number[]) => void; undoing: boolean }) {
    const { data: me } = useCurrentUser();
    const isAdmin = useIsAdmin();
    const who = (u: ChangeBatch['user'], start = false) => (start || (u !== null && u.id !== me?.id) ? whoText(u, me?.id) : u === null ? 'a removed user' : 'you');
    const can = b.devices.filter((d) => d.undone === null && d.blocked === null);
    const last = b.devices.every((d) => d.undone !== null) ? b.devices[b.devices.length - 1].undone : null;
    const undoneText = (u: NonNullable<ChangeBatch['devices'][number]['undone']>) => `Undone by ${who(u.user)}, ${relativeTime(u.at)}`;
    const Caret = open ? CaretDown : CaretRight;
    const button = (label: string, ids: number[], name?: string) => (
        <button type="button" disabled={undoing} onClick={() => onUndo(ids)} aria-label={name} className={`${quietBtn} whitespace-nowrap`}>
            <ArrowUUpLeft weight="bold" className="h-3.5 w-3.5" aria-hidden="true" /> {label}
        </button>
    );

    return (
        <section className="overflow-hidden rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
            <div className="flex flex-wrap items-center justify-between gap-3 px-3 py-2.5">
                <button type="button" onClick={onToggle} aria-expanded={open} className="flex min-w-0 items-center gap-2.5 text-left text-sm">
                    <Caret weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/60" aria-hidden="true" />
                    <span className="truncate font-semibold text-white">{b.device_count === 1 ? b.devices[0].device.name : b.devices.length < b.device_count ? `${b.devices.length} of ${b.device_count} devices` : deviceCount(b.devices.length)}</span>
                    <span className="shrink-0 text-xs text-white/60" title={new Date(b.at).toLocaleString()}>{who(b.user, true)}, {relativeTime(b.at)}</span>
                </button>
                {macs ? null : last ? <span className="text-xs text-white/60">{undoneText(last)}</span>
                    : isAdmin && can.length > 0 && button(can.length === b.devices.length ? 'Undo' : `Undo the other ${can.length}`, can.map((d) => d.id))}
            </div>
            {open && (
                <div className="overflow-x-auto border-t border-white/10">
                    <table className="w-full min-w-[640px] table-fixed border-collapse">
                        <colgroup><col className="w-[28%]" /><col /><col className="w-[190px]" /></colgroup>
                        <thead className="sr-only">
                            <tr>
                                <th scope="col">Device</th>
                                <th scope="col">Change</th>
                                <th scope="col">Undo</th>
                            </tr>
                        </thead>
                        <tbody>
                            {b.devices.map((d) => (
                                <tr key={d.id} onClick={rowClick(() => onSelect(d.device.id))} className={`cursor-pointer border-b border-white/[0.05] last:border-0 ${selected === d.device.id ? 'bg-white/[0.05]' : 'hover:bg-white/[0.02]'}`}>
                                    <th scope="row" className="px-3 py-2 text-left align-top text-sm font-normal">
                                        <DeviceName device={d.device} open={selected === d.device.id} onSelect={onSelect} mac={macs?.get(d.device.id)} />
                                    </th>
                                    <td className={td}><ChangeLines changes={d.changes} links /></td>
                                    <td className="px-3 py-2 text-right align-top text-xs text-white/60">
                                        {d.undone ? undoneText(d.undone) : (d.blocked ?? (isAdmin && (macs || b.devices.length > 1) && button('Undo', [d.id], `Undo ${d.device.name}`)))}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </section>
    );
}
