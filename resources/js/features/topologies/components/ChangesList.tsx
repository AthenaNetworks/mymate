import { useState } from 'react';
import { ArrowUUpLeft, CaretDown, CaretRight } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { relativeTime } from '../../../lib/relativeTime';
import { useCurrentUser, useIsAdmin } from '../../auth/api/auth';
import { quietBtn, td } from '../../sites/lib/ui';
import { useTopologyChanges, type ChangeBatch, type Scope } from '../api/topologies';
import { deviceCount } from '../lib/changes';
import { ChangeLines } from './ChangeLines';
import { useUndo } from './useAccept';

/** What was accepted for the devices here, newest first, with a way back. */
export function ChangesList({ scope, onSelect }: { scope: Scope; onSelect: (id: number) => void }) {
    const { data, isLoading, isError } = useTopologyChanges(scope);
    const { undo, undoing } = useUndo();
    // The newest one is open; the rest are until they're clicked.
    const [flipped, setFlipped] = useState<ReadonlySet<string>>(new Set());
    const flip = (batch: string) => setFlipped((s) => {
        const next = new Set(s);
        if (!next.delete(batch)) next.add(batch);
        return next;
    });

    if (isLoading) return <p className="text-sm text-white/60">Loading…</p>;
    if (isError || !data) return <p className="text-sm text-rose-300">Couldn't load the changes.</p>;
    if (data.data.length === 0) {
        return <p className="rounded-2xl bg-white/[0.02] p-5 text-sm text-white/70 ring-1 ring-white/[0.06]">Nothing has been changed from this page yet. What you accept under Problems is listed here, and can be undone.</p>;
    }
    return (
        <div className="flex flex-col gap-3">
            <p className="text-sm text-white/70">Links and parents changed from this page. Undo puts back what was recorded before.</p>
            {data.data.map((b, i) => (
                <Batch key={b.batch} batch={b} open={(i === 0) !== flipped.has(b.batch)} onToggle={() => flip(b.batch)} onSelect={onSelect} onUndo={undo} undoing={undoing} />
            ))}
            {data.meta.more && <p className="text-xs text-white/55">Only the newest {data.data.length} are shown.</p>}
        </div>
    );
}

function Batch({ batch: b, open, onToggle, onSelect, onUndo, undoing }: { batch: ChangeBatch; open: boolean; onToggle: () => void; onSelect: (id: number) => void; onUndo: (ids: number[]) => void; undoing: boolean }) {
    const { data: me } = useCurrentUser();
    const isAdmin = useIsAdmin();
    const who = (u: ChangeBatch['user'], start = false) => (u === null ? (start ? 'A removed user' : 'a removed user') : u.id === me?.id ? (start ? 'You' : 'you') : u.name);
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
                    <span className="truncate font-semibold text-white">{b.devices.length === 1 ? b.devices[0].device.name : deviceCount(b.devices.length)}</span>
                    <span className="shrink-0 text-xs text-white/60" title={new Date(b.at).toLocaleString()}>{who(b.user, true)}, {relativeTime(b.at)}</span>
                </button>
                {last ? <span className="text-xs text-white/60">{undoneText(last)}</span>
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
                                <tr key={d.id} className="border-b border-white/[0.05] last:border-0">
                                    <th scope="row" className="px-3 py-2 text-left align-top text-sm font-normal">
                                        <div className="flex min-w-0 items-center gap-2">
                                            <DeviceTypeBadge type={d.device.device_type} className="h-5 w-8" />
                                            <button type="button" onClick={() => onSelect(d.device.id)} title={d.device.name} className="min-w-0 truncate text-left font-semibold text-white hover:underline">{d.device.name}</button>
                                        </div>
                                    </th>
                                    <td className={td}><ChangeLines changes={d.changes} /></td>
                                    <td className="px-3 py-2 text-right align-top text-xs text-white/60">
                                        {d.undone ? undoneText(d.undone) : (d.blocked ?? (isAdmin && b.devices.length > 1 && button('Undo', [d.id], `Undo ${d.device.name}`)))}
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
