import { useState } from 'react';
import { ArrowUUpLeft, X } from '@phosphor-icons/react';
import { DevicePicker, type PickedDevice } from '../../../components/DevicePicker';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { ModalShell } from '../../../components/Dialog';
import { validationMessage } from '../../../lib/apiClient';
import { pushToast } from '../../../lib/toast';
import { primaryBtn, quietBtn } from '../../sites/lib/ui';
import { useAcceptChanges, useChangePreview, useUndoChanges, type AcceptItem, type CheckedDevice, type Preview, type Skipped } from '../api/topologies';
import { alertText, changeSummary, deviceCount } from '../lib/changes';
import { foundText } from '../lib/tree';
import { ChangeLines } from './ChangeLines';
import { Ip } from './DeviceLink';

const fail = (title: string) => (e: unknown) => pushToast({ tone: 'down', title, detail: validationMessage(e) });

/** Undo, and say what came of it. */
export function useUndo() {
    const { mutate, isPending } = useUndoChanges();
    const undo = (changes: number[]) => mutate(changes, {
        onSuccess: ({ undone, skipped }) => {
            if (undone.length > 0) pushToast({ tone: 'done', title: `${deviceCount(undone.length)} put back` });
            if (skipped.length > 0) {
                const more = skipped.length > 3 ? ` And ${skipped.length - 3} more.` : '';
                pushToast({ tone: 'down', title: `${deviceCount(skipped.length)} not undone`, detail: skipped.slice(0, 3).map((s) => `${s.device.name}: ${s.reason}`).join(' ') + more });
            }
            if (undone.length === 0 && skipped.length === 0) pushToast({ tone: 'info', title: 'It was already undone' });
        },
        onError: fail("Couldn't undo it"),
    });
    return { undo, undoing: isPending };
}

export interface Accept {
    /** Save straight away. */
    accept: (items: AcceptItem[]) => void;
    /** Show what would change first. */
    review: (devices: CheckedDevice[]) => void;
    /** Ask what these virtual machines, all found in one place, run on. */
    chooseHost: (vms: CheckedDevice[]) => void;
    busy: boolean;
}

type Open = { kind: 'review'; devices: CheckedDevice[] } | { kind: 'host'; vms: CheckedDevice[] } | { kind: 'result'; changed: number[]; skipped: Skipped[] };

/** Accepting what was found: its dialogs, and the message afterwards. */
export function useAccept(devices: CheckedDevice[], onShow: (id: number) => void): { accept: Accept; element: React.ReactNode } {
    const [open, setOpen] = useState<Open | null>(null);
    const { mutate, isPending } = useAcceptChanges();
    const { undo } = useUndo();
    const close = () => setOpen(null);
    const save = (items: AcceptItem[]) => mutate(items, {
        onSuccess: ({ changed, skipped }) => {
            if (skipped.length > 0) return setOpen({ kind: 'result', changed, skipped });
            close();
            if (changed.length === 0) pushToast({ tone: 'info', title: 'Nothing was changed' });
            else pushToast({ tone: 'done', title: `${deviceCount(changed.length)} changed`, action: { label: 'Undo', onClick: () => undo(changed) } }, 12_000);
        },
        onError: fail("Couldn't save the changes"),
    });

    return {
        accept: { accept: save, review: (d) => setOpen({ kind: 'review', devices: d }), chooseHost: (vms) => setOpen({ kind: 'host', vms }), busy: isPending },
        element: open?.kind === 'review' ? <ReviewDialog devices={open.devices} busy={isPending} onApply={save} onClose={close} />
            : open?.kind === 'host' ? <HostDialog vms={open.vms} devices={devices} busy={isPending} onApply={save} onClose={close} />
            : open?.kind === 'result' ? (
                <ResultDialog
                    {...open}
                    onUndo={() => {
                        close();
                        undo(open.changed);
                    }}
                    onShow={(id) => {
                        close();
                        onShow(id);
                    }}
                    onClose={close}
                />
            ) : null,
    };
}

export const box = 'rounded-xl bg-white/[0.02] px-3.5 py-3 ring-1 ring-white/[0.07]';

/** What would change for each device. It's worked out again by the server, on the records as they are now. */
function ReviewDialog({ devices, busy, onApply, onClose }: { devices: CheckedDevice[]; busy: boolean; onApply: (items: AcceptItem[]) => void; onClose: () => void }) {
    // As they were when this opened: the page behind it is checked again every minute.
    const [items, setItems] = useState<AcceptItem[]>(() => devices.flatMap((d) => (d.token !== null ? [{ device: d.id, token: d.token }] : [])));
    const { data, isError, error, isPlaceholderData, refetch } = useChangePreview(items);
    const left = new Set(items.map((i) => i.device));
    // In the order they were listed in.
    const place = new Map(devices.map((d, i) => [d.id, i]));
    const rows = data?.devices.filter((d) => left.has(d.id)).sort((a, b) => place.get(a.id)! - place.get(b.id)!) ?? [];
    const skipped = data?.skipped.filter((s) => left.has(s.device.id)) ?? [];
    const leaveOut = (id: number) => (items.length === 1 ? onClose() : setItems(items.filter((i) => i.device !== id)));

    return (
        <ModalShell title={`Review ${deviceCount(items.length)}`} onClose={onClose} width="max-w-2xl">
            <div className="flex flex-col gap-3">
                {isError ? (
                    <p className="text-sm text-rose-300">
                        {validationMessage(error) ?? "Couldn't work out the changes."}{' '}
                        <button type="button" onClick={() => void refetch()} className="underline">Try again</button>
                    </p>
                ) : !data ? <p className="text-sm text-white/60">Checking…</p> : (
                    <>
                        <p className="text-sm text-white/75">{rows.length > 0 ? changeSummary(rows.flatMap((r) => r.changes)) : 'None of these can be changed now.'}</p>
                        <ul className="flex flex-col gap-2">
                            {rows.map((d) => (
                                <li key={d.id} className={`${box} flex items-start gap-3`}>
                                    <DeviceTypeBadge type={d.device_type} className="h-5 w-8 shrink-0" />
                                    <div className="flex min-w-0 flex-1 flex-col gap-1">
                                        <h3 className="flex flex-wrap items-baseline gap-x-2.5 text-sm font-semibold text-white"><span className="min-w-0 break-words">{d.name}</span> <Ip ip={d.mgmt_ip} className="font-normal" /></h3>
                                        <ChangeLines changes={d.changes} />
                                    </div>
                                    <button type="button" onClick={() => leaveOut(d.id)} aria-label={`Leave out ${d.name}`} title="Leave out" className="rounded-lg p-1 text-white/55 hover:text-white">
                                        <X weight="bold" className="h-4 w-4" />
                                    </button>
                                </li>
                            ))}
                        </ul>
                        {skipped.length > 0 && <SkippedList skipped={skipped} label="Will be skipped" />}
                        <AlertsNote alerts={data.alerts} />
                        <p className="text-xs text-white/55">Corrected links keep their place and look on maps. You can undo this from Changes.</p>
                    </>
                )}
                {/* Always in reach, however long the list is. */}
                <div className="sticky -bottom-6 -mx-6 -mb-6 flex items-center justify-end gap-2 bg-surface px-6 pb-6 pt-3">
                    <button type="button" onClick={onClose} className={quietBtn}>Cancel</button>
                    <button type="button" disabled={busy || isError || isPlaceholderData || rows.length === 0} onClick={() => onApply(items.filter((i) => rows.some((r) => r.id === i.device)))} className={primaryBtn}>
                        {busy ? 'Saving…' : `Apply to ${deviceCount(rows.length || items.length)}`}
                    </button>
                </div>
            </div>
        </ModalShell>
    );
}

export function SkippedList({ skipped, label, onShow }: { skipped: Skipped[]; label: string; onShow?: (id: number) => void }) {
    return (
        <ul className="flex flex-col gap-2">
            {skipped.map((s) => (
                <li key={s.device.id} className={`${box} flex items-start gap-3`}>
                    <DeviceTypeBadge type={s.device.device_type} className="h-5 w-8 shrink-0" />
                    <div className="min-w-0 flex-1 text-sm">
                        <h3 className="flex flex-wrap items-baseline gap-x-2.5 font-semibold text-white"><span className="min-w-0 break-words">{s.device.name}</span> <Ip ip={s.device.mgmt_ip} className="font-normal" /></h3>
                        <p className="text-white/75"><span className="text-amber-300">{label}.</span> {s.reason}</p>
                    </div>
                    {onShow && <button type="button" onClick={() => onShow(s.device.id)} className={quietBtn}>Show</button>}
                </li>
            ))}
        </ul>
    );
}

/** Whose down alerts the new parents hold back. */
export function AlertsNote({ alerts }: { alerts: Preview['alerts'] }) {
    if (alerts.length === 0) return null;
    return (
        <section className="flex flex-col gap-1 rounded-xl bg-amber-500/[0.07] px-3.5 py-3 text-sm text-white/80 ring-1 ring-amber-400/25">
            <h3 className="font-semibold text-white">This changes who alerts</h3>
            {alerts.map((a) => <p key={a.parent.id}>{alertText(a)}</p>)}
        </section>
    );
}

/** Only when something was skipped; otherwise a message in the corner is enough. */
export function ResultDialog({ changed, skipped, done = 'changed', onUndo, onShow, onClose }: { changed: number[]; skipped: Skipped[]; done?: string; onUndo: () => void; onShow: (id: number) => void; onClose: () => void }) {
    return (
        <ModalShell title={changed.length > 0 ? `${deviceCount(changed.length)} ${done}, ${skipped.length} skipped` : 'Nothing was changed'} onClose={onClose} width="max-w-lg">
            <div className="flex flex-col gap-3">
                <SkippedList skipped={skipped} label="Skipped" onShow={onShow} />
                {changed.length > 0 && <p className="text-sm text-white/75">The rest is saved, and the page has been checked again.</p>}
                <div className="flex items-center justify-end gap-2">
                    {changed.length > 0 && <button type="button" onClick={onUndo} className={quietBtn}><ArrowUUpLeft weight="bold" className="h-3.5 w-3.5" /> Undo</button>}
                    <button type="button" onClick={onClose} className={primaryBtn}>Done</button>
                </div>
            </div>
        </ModalShell>
    );
}

export const groupLabel = 'mb-1.5 text-xs font-semibold uppercase tracking-wider text-white/55';

/** The network shows which port virtual machines are behind, not what they run on, so that's picked by hand. */
function HostDialog({ vms, devices, busy, onApply, onClose }: { vms: CheckedDevice[]; devices: CheckedDevice[]; busy: boolean; onApply: (items: AcceptItem[]) => void; onClose: () => void }) {
    const hosts = vms[0].needs_host?.hosts ?? [];
    const [choice, setChoice] = useState<number | 'other'>(hosts[0]?.id ?? 'other');
    const [other, setOther] = useState<PickedDevice | null>(null);
    const [off, setOff] = useState<ReadonlySet<number>>(new Set());
    const host = choice === 'other' ? other?.id : choice;
    const picked = vms.filter((v) => !off.has(v.id));
    const one = vms.length === 1;
    const running = (id: number) => devices.filter((d) => d.virtual && d.recorded.parent?.id === id).length;
    const toggle = (id: number) => setOff((s) => {
        const next = new Set(s);
        if (!next.delete(id)) next.add(id);
        return next;
    });
    const option = (value: number | 'other', name: string, detail: string, ip?: string | null) => (
        <label key={value} className={`${box} flex cursor-pointer items-start gap-3 ${choice === value ? 'ring-emerald-400/60' : ''}`}>
            <input type="radio" name="host" checked={choice === value} onChange={() => setChoice(value)} className="mt-0.5 h-4 w-4 accent-emerald-500" />
            <span className="min-w-0 text-sm">
                <span className="flex flex-wrap items-baseline gap-x-2.5"><span className="min-w-0 break-words font-semibold text-white">{name}</span>{ip !== undefined && <> <Ip ip={ip} /></>}</span>
                <span className="text-white/65">{detail}</span>
            </span>
        </label>
    );

    return (
        <ModalShell title={one ? `Where does ${vms[0].name} run?` : `Where do these ${vms.length} virtual machines run?`} onClose={onClose} width="max-w-lg">
            <div className="flex flex-col gap-4">
                <p className="text-sm text-white/75">{one ? "It's" : 'All of them are'} behind {foundText(vms[0])}. Pick a cluster if {one ? 'it' : 'they'} can move between hosts.</p>
                <fieldset>
                    <legend className={groupLabel}>{one ? 'It runs on' : 'They run on'}</legend>
                    <div className="flex flex-col gap-2">
                        {hosts.map((h) => {
                            const n = running(h.id);
                            return option(h.id, h.name, n > 0 ? `${n} virtual ${n === 1 ? 'machine is' : 'machines are'} already recorded on it.` : 'Found in the same place.', h.mgmt_ip);
                        })}
                        {option('other', 'Another device', 'Search for it.')}
                        {choice === 'other' && <DevicePicker value={other} onChange={setOther} placeholder="Select a host or cluster" />}
                    </div>
                </fieldset>
                {!one && (
                    <fieldset>
                        <legend className={groupLabel}>Virtual machines</legend>
                        <div className="grid gap-x-4 gap-y-2 sm:grid-cols-2">
                            {vms.map((v) => (
                                <label key={v.id} className="flex min-w-0 items-start gap-2.5 text-sm text-white/85">
                                    <input type="checkbox" checked={!off.has(v.id)} onChange={() => toggle(v.id)} className="mt-0.5 h-4 w-4 shrink-0 accent-emerald-500" />
                                    <span className="flex min-w-0 flex-col items-start"><span className="max-w-full truncate" title={v.name}>{v.name}</span> <Ip ip={v.mgmt_ip} /></span>
                                </label>
                            ))}
                        </div>
                    </fieldset>
                )}
                <p className="text-xs text-white/55">This sets {one ? 'its' : 'their'} parent. No links are added.</p>
                <div className="flex items-center justify-end gap-2">
                    <button type="button" onClick={onClose} className={quietBtn}>Cancel</button>
                    <button
                        type="button"
                        disabled={busy || host === undefined || picked.length === 0}
                        onClick={() => onApply(picked.flatMap((v) => (v.token !== null ? [{ device: v.id, token: v.token, host }] : [])))}
                        className={primaryBtn}
                    >
                        {busy ? 'Saving…' : one ? 'Set the parent' : `Set the parent of ${deviceCount(picked.length)}`}
                    </button>
                </div>
            </div>
        </ModalShell>
    );
}
