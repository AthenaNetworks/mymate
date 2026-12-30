import { useState } from 'react';
import { ArrowRight } from '@phosphor-icons/react';
import { DevicePicker, type PickedDevice } from '../../../components/DevicePicker';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { ModalShell } from '../../../components/Dialog';
import { validationMessage } from '../../../lib/apiClient';
import { pushToast } from '../../../lib/toast';
import { field, primaryBtn, quietBtn } from '../../sites/lib/ui';
import { useDeviceInterfaces } from '../../topology/api/getDeviceInterfaces';
import { useReopen, useSettle, useSettlePreview, type CheckedDevice, type Settled, type SettleItem, type Skipped } from '../api/topologies';
import { deviceCount } from '../lib/changes';
import { wantsLink } from '../lib/settled';
import { byPlace, placeText, portText, recordedLinks, recordedParent } from '../lib/tree';
import { ChangeLines } from './ChangeLines';
import { Ip } from './DeviceLink';
import { Segments } from './Segments';
import { AlertsNote, box, ResultDialog, SkippedList, useUndo } from './useAccept';

export interface Settling {
    /** Save straight away. */
    save: (kind: Settled, items: SettleItem[], note?: string) => void;
    /** Confirm what's recorded, after showing it. */
    confirm: (devices: CheckedDevice[]) => void;
    /** Ask where a device is. */
    sayWhere: (device: CheckedDevice) => void;
    reopen: (devices: CheckedDevice[]) => void;
    busy: boolean;
}

export const settleItem = (d: CheckedDevice): SettleItem => ({ device: d.id, state: d.state });

const DONE: Record<Settled, string> = { confirmed: 'confirmed', intended: 'marked as intended', dismissed: 'dismissed' };

type Open = { kind: 'confirm'; devices: CheckedDevice[] } | { kind: 'where'; device: CheckedDevice } | { kind: 'result'; done: string; settled: number[]; changed: number[]; skipped: Skipped[] };

/** Settling by hand what the network can't: its dialogs, and the message afterwards. */
export function useSettling(onShow: (id: number) => void): { settle: Settling; element: React.ReactNode } {
    const [open, setOpen] = useState<Open | null>(null);
    const settling = useSettle();
    const reopening = useReopen();
    const { undo } = useUndo();
    const close = () => setOpen(null);
    const fail = (title: string) => (e: unknown) => pushToast({ tone: 'down', title, detail: validationMessage(e) });
    // The parents and links saved with it go back too.
    const takeBack = (settled: number[], changed: number[]) => reopening.mutate(settled, {
        onSuccess: () => (changed.length > 0 ? undo(changed) : pushToast({ tone: 'done', title: `${deviceCount(settled.length)} put back on the list` })),
        onError: fail("Couldn't undo it"),
    });
    const save = (kind: Settled, items: SettleItem[], note = '') => settling.mutate({ kind, items, note }, {
        onSuccess: ({ settled, changed, disputed, skipped }) => {
            if (skipped.length > 0) return setOpen({ kind: 'result', done: DONE[kind], settled, changed, skipped });
            close();
            if (settled.length === 0) pushToast({ tone: 'info', title: 'Nothing was changed' });
            else {
                pushToast({
                    tone: 'done',
                    title: `${deviceCount(settled.length)} ${DONE[kind]}`,
                    detail: disputed.length > 0 ? `The network shows ${disputed.length === settled.length && disputed.length === 1 ? 'it' : `${disputed.length} of them`} somewhere else, so look at the problems again.` : undefined,
                    action: { label: 'Undo', onClick: () => takeBack(settled, changed) },
                }, 12_000);
            }
        },
        onError: fail("Couldn't save it"),
    });
    const busy = settling.isPending || reopening.isPending;

    return {
        settle: {
            save,
            confirm: (devices) => setOpen({ kind: 'confirm', devices }),
            sayWhere: (device) => setOpen({ kind: 'where', device }),
            reopen: (devices) => reopening.mutate(devices.map((d) => d.id), {
                onSuccess: () => pushToast({ tone: 'done', title: `${devices.length === 1 ? devices[0].name : deviceCount(devices.length)} reopened` }),
                onError: fail("Couldn't reopen it"),
            }),
            busy,
        },
        element: open?.kind === 'confirm' ? <ConfirmDialog devices={open.devices} busy={busy} onSave={save} onClose={close} />
            : open?.kind === 'where' ? <WhereDialog device={open.device} busy={busy} onSave={save} onClose={close} />
            : open?.kind === 'result' ? (
                <ResultDialog
                    changed={open.settled}
                    skipped={open.skipped}
                    done={open.done}
                    onUndo={() => {
                        close();
                        takeBack(open.settled, open.changed);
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

export function NoteField({ value, onChange, label = 'Note (optional)', placeholder = 'Such as: checked on site', autoFocus = false }: { value: string; onChange: (v: string) => void; label?: string; placeholder?: string; autoFocus?: boolean }) {
    return (
        <label className="flex flex-col gap-1.5 text-xs font-semibold text-white/75">
            {label}
            <input type="text" value={value} maxLength={200} autoFocus={autoFocus} onChange={(e) => onChange(e.target.value)} placeholder={placeholder} className={`${field} font-normal`} />
        </label>
    );
}

function Failed({ error, retry }: { error: unknown; retry: () => void }) {
    return (
        <p className="text-sm text-rose-300">
            {validationMessage(error) ?? "Couldn't work out what this changes."}{' '}
            <button type="button" onClick={retry} className="underline">Try again</button>
        </p>
    );
}

function Buttons({ busy, disabled, label, onSave, onClose }: { busy: boolean; disabled: boolean; label: string; onSave: () => void; onClose: () => void }) {
    return (
        // Always in reach, however long the list is.
        <div className="sticky -bottom-6 -mx-6 -mb-6 flex items-center justify-end gap-2 bg-surface px-6 pb-6 pt-3">
            <button type="button" onClick={onClose} className={quietBtn}>Cancel</button>
            <button type="button" disabled={busy || disabled} onClick={onSave} className={primaryBtn}>{busy ? 'Saving…' : label}</button>
        </div>
    );
}

/** What's recorded for each device, and the parent it gets from its link when it has none. */
function ConfirmDialog({ devices, busy, onSave, onClose }: { devices: CheckedDevice[]; busy: boolean; onSave: Settling['save']; onClose: () => void }) {
    // As they were when this opened: the page behind it is checked again every minute.
    const [items] = useState(() => devices.map(settleItem));
    const [note, setNote] = useState('');
    const { data, isError, error, refetch } = useSettlePreview('confirmed', items);
    const changes = new Map(data?.devices.map((d) => [d.id, d.changes]));
    const rows = devices.filter((d) => changes.has(d.id));
    return (
        <ModalShell title={devices.length === 1 ? `Confirm ${devices[0].name} as recorded` : `Confirm ${deviceCount(devices.length)} as recorded`} onClose={onClose} width="max-w-xl">
            <div className="flex flex-col gap-3">
                {isError ? <Failed error={error} retry={() => void refetch()} /> : !data ? <p className="text-sm text-white/60">Checking…</p> : (
                    <>
                        <ul className="flex flex-col gap-2">
                            {rows.map((d) => {
                                const parent = changes.get(d.id)!.find((c) => c.kind === 'parent')?.after?.device;
                                const link = recordedLinks(d)[0];
                                return (
                                    <li key={d.id} className={`${box} flex items-start gap-3`}>
                                        <DeviceTypeBadge type={d.device_type} className="h-5 w-8 shrink-0" />
                                        <div className="flex min-w-0 flex-1 flex-col gap-1">
                                            <h3 className="flex flex-wrap items-baseline gap-x-2.5 text-sm font-semibold text-white"><span className="min-w-0 break-words">{d.name}</span> <Ip ip={d.mgmt_ip} className="font-normal" /></h3>
                                            <dl className="grid grid-cols-[72px_1fr] gap-x-3 gap-y-1 text-sm text-white/80">
                                                <dt className="text-white/55">Parent</dt>
                                                <dd className="min-w-0 break-words">
                                                    {parent ? <><del className="text-white/50"><span className="sr-only">was </span>none</del> to <span className="text-emerald-300">{parent.name}</span>, from its link</> : placeText(recordedParent(d))}
                                                </dd>
                                                {link.device && <><dt className="text-white/55">Link</dt><dd className="min-w-0 break-words">{placeText(link)}</dd></>}
                                            </dl>
                                        </div>
                                    </li>
                                );
                            })}
                        </ul>
                        {data.skipped.length > 0 && <SkippedList skipped={data.skipped} label="Will be skipped" />}
                        {rows.length > 0 && <NoteField value={note} onChange={setNote} />}
                        <AlertsNote alerts={data.alerts} />
                        <p className="text-sm text-white/70">If the network later shows {devices.length === 1 ? 'it' : 'one'} somewhere else, it comes back as a problem.</p>
                    </>
                )}
                <Buttons busy={busy} disabled={isError || rows.length === 0} label={`Confirm ${deviceCount(rows.length || devices.length)}`} onSave={() => onSave('confirmed', items.filter((i) => changes.has(i.device)), note)} onClose={onClose} />
            </div>
        </ModalShell>
    );
}

/** A port of a device, or that it isn't known. */
function PortSelect({ label, device, value, onChange }: { label: string; device: number | null; value: number | null; onChange: (id: number | null) => void }) {
    const { data, isLoading } = useDeviceInterfaces(device);
    const ports = (data ?? []).filter((p) => !/^(-> |if-\d+$)/.test(p.name)).sort((a, b) => byPlace.compare(a.name, b.name));
    return (
        <label className="flex min-w-0 flex-col gap-1.5 text-xs font-semibold text-white/75">
            {label}
            <select value={value ?? ''} disabled={device === null || isLoading} onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)} className={`${field} font-normal disabled:opacity-50`}>
                <option value="">{device !== null && isLoading ? 'Loading…' : 'Not known'}</option>
                {ports.map((p) => <option key={p.id} value={p.id}>{p.name}{p.oper_status ? ` (${p.oper_status})` : ''}</option>)}
            </select>
        </label>
    );
}

/** Where a device is, when neither the network nor the record says so (or the record is wrong). */
function WhereDialog({ device: d, busy, onSave, onClose }: { device: CheckedDevice; busy: boolean; onSave: Settling['save']; onClose: () => void }) {
    const [vm, setVm] = useState(d.virtual);
    const [on, setOn] = useState<PickedDevice | null>(null);
    const [port, setPort] = useState<number | null>(null);
    const [own, setOwn] = useState<number | null>(null);
    const [link, setLink] = useState(() => wantsLink(d));
    const [note, setNote] = useState('');
    // As it was when this opened.
    const [item] = useState(() => settleItem(d));
    const hasLink = recordedLinks(d)[0].device !== null;
    const items = on ? [{ ...item, place: { on: on.id, port: vm ? null : port, own_port: vm ? null : own, link: !vm && link } }] : [];
    const { data, isError, error, isPlaceholderData, refetch } = useSettlePreview('confirmed', items);
    const now = on ? data : undefined;
    const row = now?.devices[0];
    const { data: ports } = useDeviceInterfaces(on?.id ?? null);
    const portName = ports?.find((p) => p.id === port)?.name;

    return (
        <ModalShell title={`Where is ${d.name}?`} onClose={onClose} width="max-w-xl">
            <div className="flex flex-col gap-4">
                <Segments label="What it is" value={vm ? 'vm' : 'plugged'} onChange={(v) => setVm(v === 'vm')} options={[{ value: 'plugged', label: 'Plugged into something' }, { value: 'vm', label: 'A virtual machine' }]} />
                <div className="flex flex-col gap-1.5">
                    <span className="text-xs font-semibold text-white/75">{vm ? 'It runs on' : 'Plugged into'}</span>
                    <DevicePicker value={on} onChange={(x) => {
                        setOn(x);
                        setPort(null);
                    }} excludeId={d.id} placeholder={vm ? 'Select a host or cluster' : 'Select a device'} />
                </div>
                {!vm && (
                    <>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <PortSelect label="Port there" device={on?.id ?? null} value={port} onChange={setPort} />
                            <PortSelect label="Its own port" device={d.id} value={own} onChange={setOwn} />
                        </div>
                        <label className="flex items-start gap-2.5 text-sm text-white/85">
                            <input type="checkbox" checked={link} onChange={(e) => setLink(e.target.checked)} className="mt-0.5 h-4 w-4 shrink-0 accent-emerald-500" />
                            <span>
                                {hasLink ? 'Correct its link too' : 'Add a link too'}
                                {!hasLink && !wantsLink(d) && <span className="block text-xs text-white/60">A device like this one doesn't need one. Switches, routers, access points and servers do.</span>}
                            </span>
                        </label>
                    </>
                )}
                <NoteField value={note} onChange={setNote} placeholder="Such as: traced the cable" />
                {isError && on ? <Failed error={error} retry={() => void refetch()} /> : row && (row.changes.length > 0 || (portName && !link && !vm)) ? (
                    <div className={`${box} flex flex-col gap-1`}>
                        <ChangeLines changes={row.changes} />
                        {portName && !link && !vm && (
                            <p className="grid grid-cols-[72px_1fr] gap-x-3 text-sm">
                                <span className="text-white/55">On</span>
                                <span className="text-emerald-300">{portText(portName)}, kept with the confirmation</span>
                            </p>
                        )}
                    </div>
                ) : row && <p className="flex items-center gap-2 text-sm text-white/70"><ArrowRight className="h-3.5 w-3.5 shrink-0" aria-hidden="true" /> That's what is recorded already, so this only confirms it.</p>}
                {now && now.skipped.length > 0 && <SkippedList skipped={now.skipped} label="Can't be saved" />}
                {now && <AlertsNote alerts={now.alerts} />}
                <Buttons busy={busy} disabled={!row || isError || isPlaceholderData} label="Save and confirm" onSave={() => onSave('confirmed', items, note)} onClose={onClose} />
            </div>
        </ModalShell>
    );
}
