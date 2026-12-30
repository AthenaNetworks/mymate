import { useState } from 'react';
import { EyeSlash, Flag, MapPin, UserCheck, X, type Icon } from '@phosphor-icons/react';
import { useCurrentUser, useIsAdmin } from '../../auth/api/auth';
import { card, primaryBtn, quietBtn } from '../../sites/lib/ui';
import { relativeTime } from '../../../lib/relativeTime';
import type { CheckedDevice } from '../api/topologies';
import { changeTodo, parentFirst } from '../lib/changes';
import { backText, isRecorded, isSettled, recordText, saidText, settledText, whoText } from '../lib/settled';
import { extraLinks, foundPlaces, foundText, portText, recordedLinks, recordedParent } from '../lib/tree';
import { DeviceLink, Ip, Places } from './DeviceLink';
import { OwnMacs, PanelMacs } from './PortMacs';
import { ResultPill } from './ResultPill';
import type { Accept } from './useAccept';
import { NoteField, settleItem, type Settling } from './useSettling';
import { ViewOnMap } from './ViewOnMap';

const heading = 'text-xs font-semibold uppercase tracking-wider text-white/55';

/** One device: what's recorded, what was found, and the evidence for it. */
export function EvidencePanel({ device: d, accept, settle, onClose }: { device: CheckedDevice; accept: Accept; settle: Settling; onClose: () => void }) {
    const isAdmin = useIsAdmin();
    const todo = d.needs_host ? ['Set the parent to the host it runs on'] : parentFirst(d.changes).map(changeTodo);
    const shared = d.found?.by === 'shared' ? d.found.others : 0;
    const extra = extraLinks(d).length;
    const up = d.found?.device.name;
    return (
        <aside aria-label={`Why: ${d.name}`} className={`${card} sticky top-0 flex w-full flex-col gap-4 lg:max-h-full lg:w-[340px] lg:shrink-0 lg:overflow-y-auto`}>
            <div className="flex items-start justify-between gap-2">
                <div className="flex flex-wrap items-center gap-2">
                    <h2 className="text-sm font-bold text-white">{d.name}</h2>
                    <ResultPill device={d} />
                </div>
                <button type="button" onClick={onClose} aria-label="Close" className="rounded-lg p-1 text-white/55 hover:text-white">
                    <X className="h-4 w-4" />
                </button>
            </div>
            <dl className="grid grid-cols-[72px_1fr] gap-x-3 gap-y-1.5 text-sm">
                <dt className="text-white/55">IP address</dt>
                <dd><Ip ip={d.mgmt_ip} /></dd>
                <dt className="text-white/55">{d.macs.length > 1 ? 'MACs' : 'MAC'}</dt>
                <dd><OwnMacs macs={d.macs} /></dd>
                <dt className="text-white/55">Parent</dt>
                <dd className="break-words text-white/85"><Places places={[recordedParent(d)]} /></dd>
                <dt className="text-white/55">Link</dt>
                <dd className="break-words text-white/85"><Places places={recordedLinks(d)} /></dd>
                <dt className="text-white/55">Found</dt>
                <dd className="break-words text-white/85"><Places places={foundPlaces(d)} /></dd>
            </dl>
            <MarkBox device={d} />
            {d.reason && <p className="text-sm text-white/80">{d.reason}</p>}
            {extra > 0 && (
                <section className="flex flex-col items-start gap-1.5 rounded-xl bg-amber-500/[0.07] px-3.5 py-3 text-sm text-white/80 ring-1 ring-amber-400/25">
                    <h3 className="font-semibold text-amber-300">{extra === 1 ? 'Extra link' : `${extra} extra links`} with no port</h3>
                    <p>
                        {extra === 1 ? `There's a second link to ${up} that doesn't say which port. ` : `There are ${extra} more links to ${up} that don't say which port. `}
                        The link on {portText(d.recorded.links[0].far_port ?? '')} matches the network, so {extra === 1 ? 'this one is' : 'these are'} probably left over.
                    </p>
                    {!isAdmin && d.maps.length > 0 && <p>To remove {extra === 1 ? 'it' : 'them'}, open the device on a map and delete {extra === 1 ? 'the link' : 'the links'} in its panel.</p>}
                    {(!isAdmin || d.maps.length > 0) && <ViewOnMap device={d} />}
                </section>
            )}
            <section className="flex flex-col gap-3">
                <h3 className={heading}>Evidence</h3>
                {d.evidence.length === 0 && <p className="text-sm text-white/60">Nothing on the network shows where it is.</p>}
                <ul className="flex flex-col gap-3">
                    {d.evidence.map((e, i) => (
                        <li key={i} className="flex flex-col gap-0.5 text-sm">
                            <span className="break-words font-semibold text-white">{e.title}</span>
                            {e.detail && <span className="text-white/75">{e.detail}</span>}
                            {e.at && <span className="text-xs text-white/55">Read {relativeTime(e.at)}</span>}
                        </li>
                    ))}
                </ul>
                {d.found && d.found.reads > 1 && <p className="text-xs text-white/55">The last {d.found.reads} reads agree.</p>}
            </section>
            {/* Siblings need different keys, or React leaves the last device's behind. */}
            <PanelMacs key={`macs-${d.id}`} device={d} />
            {shared > 0 && d.changes.length > 0 && (
                <p className="rounded-xl bg-amber-500/[0.07] px-3.5 py-3 text-sm text-white/80 ring-1 ring-amber-400/25">
                    <span className="font-semibold text-white">{shared === 1 ? '1 other MAC is' : `${shared} other MACs are`} on this port.</span> There may be a switch between them that isn't in My Mate.
                </p>
            )}
            {isAdmin && d.changes.length > 0 ? <AcceptForm key={`accept-${d.token}`} device={d} accept={accept} /> : todo.length > 0 && (
                <section className="flex flex-col gap-1.5">
                    <h3 className={heading}>What would put it right</h3>
                    <ul className="list-disc space-y-1 pl-4 text-sm text-white/85">
                        {todo.map((t) => <li key={t}>{t}</li>)}
                    </ul>
                </section>
            )}
            {isAdmin && d.needs_host && <button type="button" disabled={accept.busy} onClick={() => accept.chooseHost([d])} className={`${primaryBtn} w-fit`}>Choose where it runs</button>}
            {isAdmin && ['wrong', 'incomplete', 'unverified'].includes(d.result) && <SettleOptions key={`settle-${d.id}`} device={d} settle={settle} />}
            <div className="flex flex-wrap items-center gap-2">
                {isAdmin && isSettled(d) && <button type="button" disabled={settle.busy} onClick={() => settle.reopen([d])} className={quietBtn}>Reopen</button>}
                <DeviceLink id={d.id} className={quietBtn}>Open device</DeviceLink>
            </div>
        </aside>
    );
}

/** What was settled by hand, or, for one that's back, what had been. */
function MarkBox({ device: d }: { device: CheckedDevice }) {
    const { data: me } = useCurrentUser();
    const m = d.mark;
    if (!m) return null;
    const quote = m.note && <p className="break-words text-white/90">“{m.note}”</p>;
    if (!m.stands) return <section className="flex flex-col gap-1 rounded-xl bg-white/[0.04] px-3.5 py-3 text-sm text-white/80"><p>{backText(m, me?.id)}.</p>{quote}</section>;
    const said = saidText(m);
    return (
        <section className="flex flex-col gap-1 rounded-xl bg-sky-500/[0.09] px-3.5 py-3 text-sm text-white/80">
            <h3 className="font-semibold text-white">{settledText(d)}</h3>
            {said && <p>{said}</p>}
            {quote}
            <p className="text-xs text-white/65" title={new Date(m.at).toLocaleString()}>{whoText(m.user, me?.id)}, {relativeTime(m.at)}</p>
        </section>
    );
}

/** What can be said by hand about a device the network can't place, or places somewhere else. */
function SettleOptions({ device: d, settle }: { device: CheckedDevice; settle: Settling }) {
    const [asking, setAsking] = useState<'intended' | 'dismissed' | null>(null);
    const [note, setNote] = useState('');
    const unsure = d.result === 'unverified';
    const ask = (kind: 'intended' | 'dismissed') => {
        setNote('');
        setAsking(kind);
    };
    if (asking) {
        const label = asking === 'intended' ? 'Mark as intended' : 'Dismiss';
        const parent = d.recorded.parent;
        return (
            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    settle.save(asking, [settleItem(d)], note);
                }}
                className="flex flex-col gap-3 rounded-xl p-3.5 ring-1 ring-sky-400/40"
            >
                <h3 className="text-sm font-bold text-white">{label}</h3>
                <NoteField value={note} onChange={setNote} label="Why? (optional)" placeholder="" autoFocus />
                <p className="text-xs text-white/75">
                    {asking === 'dismissed' ? 'It comes back when the network or the record says something new.'
                        : `${parent ? `Its parent stays ${parent.name}.` : 'Its record stays as it is.'} It comes back if it's found anywhere but ${foundText(d)}.`}
                </p>
                <div className="flex flex-wrap items-center gap-2">
                    <button type="submit" disabled={settle.busy} className={primaryBtn}>{settle.busy ? 'Saving…' : label}</button>
                    <button type="button" onClick={() => setAsking(null)} className={quietBtn}>Cancel</button>
                </div>
            </form>
        );
    }
    return (
        <section className="flex flex-col gap-2">
            <h3 className={heading}>{unsure ? 'Do you know?' : 'Or leave the record alone'}</h3>
            {unsure && isRecorded(d) && <Option icon={UserCheck} title="Confirm as recorded" text={recordText(d)} onClick={() => settle.confirm([d])} />}
            {unsure && <Option icon={MapPin} title={isRecorded(d) ? "It's somewhere else" : 'Say where it is'} text="Say where, and the record is put right." onClick={() => settle.sayWhere(d)} />}
            {!unsure && <Option icon={Flag} title="It's intended" text="The record is meant to differ from the network." onClick={() => ask('intended')} />}
            <Option icon={EyeSlash} title="Dismiss" text="Take it off the list for now." onClick={() => ask('dismissed')} />
        </section>
    );
}

function Option({ icon: Icon, title, text, onClick }: { icon: Icon; title: string; text: string; onClick: () => void }) {
    return (
        <button type="button" onClick={onClick} className="flex w-full items-start gap-3 rounded-xl px-3 py-2.5 text-left ring-1 ring-inset ring-white/10 transition hover:bg-white/[0.04]">
            <Icon className="mt-0.5 h-4 w-4 shrink-0 text-sky-300" aria-hidden="true" />
            <span className="min-w-0">
                <span className="block text-sm font-semibold text-white">{title}</span>
                <span className="block break-words text-xs text-white/70">{text}</span>
            </span>
        </button>
    );
}

/** What accepting would do, each part of which can be left out. It's saved straight away: there's an undo. */
function AcceptForm({ device: d, accept }: { device: CheckedDevice; accept: Accept }) {
    const [off, setOff] = useState<ReadonlySet<string>>(new Set());
    const keys = d.changes.map((c) => c.key).filter((k) => !off.has(k));
    const toggle = (key: string) => setOff((s) => {
        const next = new Set(s);
        if (!next.delete(key)) next.add(key);
        return next;
    });
    return (
        <fieldset className="flex flex-col items-start gap-2.5">
            <legend className={`${heading} mb-2`}>Accepting will</legend>
            {parentFirst(d.changes).map((c) => (
                <label key={c.key} className="flex items-start gap-2.5 text-sm text-white/85">
                    <input type="checkbox" checked={!off.has(c.key)} onChange={() => toggle(c.key)} className="mt-0.5 h-4 w-4 shrink-0 accent-emerald-500" />
                    <span className="min-w-0 break-words">{changeTodo(c)}</span>
                </label>
            ))}
            <button type="button" disabled={accept.busy || keys.length === 0 || d.token === null} onClick={() => d.token !== null && accept.accept([{ device: d.id, token: d.token, keys }])} className={primaryBtn}>
                {accept.busy ? 'Saving…' : 'Accept'}
            </button>
        </fieldset>
    );
}
