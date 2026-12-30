import { CaretDown, CaretRight } from '@phosphor-icons/react';
import { useEffect } from 'react';
import { relativeTime } from '../../../lib/relativeTime';
import { useCurrentUser, useIsAdmin } from '../../auth/api/auth';
import { primaryBtn, quietBtn, td, th } from '../../sites/lib/ui';
import { SortTh, type Sort } from '../../sites/components/SortTh';
import type { CheckedDevice, Strength } from '../api/topologies';
import { deviceCount, strengthText } from '../lib/changes';
import { useHistoryState } from '../lib/historyState';
import { sortProblems, type Col } from '../lib/problems';
import { inRow, isDevice, macHit } from '../lib/search';
import { backText, isIdle, isRecorded, isSettled, saidText, whoText } from '../lib/settled';
import { extraLinks, extraText, foundPlaces, recordedLinks, recordedParent } from '../lib/tree';
import { RowMenuCell, rowMenu, type DeviceMenuHandle } from './DeviceMenu';
import { DeviceLink, DeviceName, Ip, Places, rowClick } from './DeviceLink';
import { EvidenceFilter } from './EvidenceFilter';
import { Hits } from './Hits';
import { ResultPill } from './ResultPill';
import { Segments } from './Segments';
import type { Accept } from './useAccept';
import { settleItem, type Settling } from './useSettling';
import { ViewOnMap } from './ViewOnMap';

type Show = 'fix' | 'unverified' | 'settled';

const LISTS: Record<Show, string> = { fix: 'Can be fixed', unverified: "Can't verify", settled: 'Settled' };

interface Rows {
    /** What's searched for, cleaned. */
    search: string;
    selected: number | null;
    onSelect: (id: number) => void;
    menu: DeviceMenuHandle;
}

interface Ticks {
    can: (d: CheckedDevice) => boolean;
    has: (d: CheckedDevice) => boolean;
    set: (devices: CheckedDevice[], on: boolean) => void;
}

const byName = (a: CheckedDevice, b: CheckedDevice) => a.name.localeCompare(b.name, undefined, { numeric: true });
const canAccept = (d: CheckedDevice) => d.changes.length > 0 && d.token !== null;

/** The same findings as a flat list: what can be put right, what can't be checked, and what was settled by hand. */
export function ProblemsTable({ devices, accept, settle, onTree, ...rows }: Rows & { devices: CheckedDevice[]; accept: Accept; settle: Settling; onTree: () => void }) {
    const { search } = rows;
    const isAdmin = useIsAdmin();
    const [show, setShow] = useHistoryState<Show>('show', 'fix');
    const [sort, setSort] = useHistoryState<Sort<Col>>('sort', { col: 'result', dir: 'asc' });
    const [kinds, setKinds] = useHistoryState<ReadonlySet<Strength>>('evidence', new Set());
    const byKind = show === 'fix' && kinds.size > 0;
    const filtered = byKind || search !== '';
    const allVms = devices.filter((d) => d.needs_host !== null).sort(byName);
    const allFix = devices.filter((d) => d.needs_host === null && (d.result === 'wrong' || d.result === 'incomplete'));
    const allUnverified = devices.filter((d) => d.needs_host === null && d.result === 'unverified');
    const allSettled = devices.filter(isSettled);
    const allExtra = devices.filter((d) => extraLinks(d).length > 0 && !allFix.includes(d)).sort(byName);
    const found = (list: CheckedDevice[]) => (search ? list.filter((d) => inRow(d, search, true)) : list);
    const [vms, fix, unverified, settled, extra] = [found(allVms), found(allFix), found(allUnverified), found(allSettled), found(allExtra)];
    const fixable = new Set([...fix, ...vms, ...extra]).size;
    const allFixable = new Set([...allFix, ...allVms, ...allExtra]).size;
    const count = (n: number, all: number) => (search ? `${n} of ${all}` : `${n}`);

    // Ticked to begin with where the evidence is strong, unless someone had settled it otherwise; `flipped` are the ones changed by hand.
    // Kept for coming Back from a device's page.
    const [suggest, setSuggest] = useHistoryState('suggest', true);
    const [flipped, setFlipped] = useHistoryState<ReadonlySet<number>>('flipped', new Set());
    const isExtra = new Set(allExtra.map((d) => d.id));
    const ticks: Ticks = {
        can: canAccept,
        has: (d) => canAccept(d) && (suggest && (isExtra.has(d.id) || (d.found?.strong === true && d.mark === null))) !== flipped.has(d.id),
        set: (list, on) => setFlipped((s) => {
            const next = new Set(s);
            for (const d of list) if (canAccept(d) && ticks.has(d) !== on && !next.delete(d.id)) next.add(d.id);
            return next;
        }),
    };
    // The last columns aren't the same in every list, so sorting by one doesn't carry over.
    const own: Col[] = show === 'fix' ? ['why', 'note', 'who'] : show === 'unverified' ? ['found', 'evidence', 'note', 'who'] : ['found', 'evidence', 'why'];
    const sorted: Sort<Col> = own.includes(sort.col) ? { col: 'result', dir: 'asc' } : sort;
    const shown = sortProblems(show === 'settled' ? settled : show === 'unverified' ? unverified : byKind ? fix.filter((d) => d.found !== null && kinds.has(d.found.by)) : fix, sorted);
    // Only what's on the page is reviewed: ticks the filter or the search hides are kept for later.
    const ticked = show === 'fix' ? [...allFix, ...allExtra].filter(ticks.has) : [];
    const picked = byKind ? shown.filter(ticks.has) : show === 'fix' ? [...shown, ...extra].filter(ticks.has) : [];
    const hidden = ticked.length - picked.length;
    const onSort = (col: Col) => setSort({ col, dir: sorted.col === col && sorted.dir === 'asc' ? 'desc' : 'asc' });
    const boxes = isAdmin && show === 'fix' ? ticks : null;
    // The side panel shows the evidence too, and leaves less room.
    const evidence = show === 'fix' && rows.selected === null;

    return (
        <div className="flex flex-col gap-3">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2.5">
                    <Segments
                        label="Show"
                        value={show}
                        onChange={setShow}
                        options={[{ value: 'fix', label: `${LISTS.fix} ${count(fixable, allFixable)}` }, { value: 'unverified', label: `${LISTS.unverified} ${count(unverified.length, allUnverified.length)}` }, { value: 'settled', label: `${LISTS.settled} ${count(settled.length, allSettled.length)}` }]}
                    />
                    {show === 'fix' && (fix.length > 0 || byKind) && <EvidenceFilter devices={fix} value={kinds} onChange={setKinds} />}
                </div>
                {boxes && (allFix.some(canAccept) || allExtra.some(canAccept)) && (
                    <div className="flex flex-wrap items-center gap-2.5">
                        <span className="text-xs text-white/60" aria-live="polite">{picked.length} selected.{hidden > 0 ? ` ${hidden} more ticked, hidden by the ${byKind && search ? 'search and filter' : search ? 'search' : 'filter'}.` : suggest && ' Strong evidence is ticked for you.'}</span>
                        {picked.length > 0 && (
                            <button
                                type="button"
                                onClick={() => {
                                    if (filtered) return ticks.set(picked, false);
                                    setSuggest(false);
                                    setFlipped(new Set());
                                }}
                                className={quietBtn}
                            >
                                Clear
                            </button>
                        )}
                        <button type="button" disabled={picked.length === 0 || accept.busy} onClick={() => accept.review(picked)} className={primaryBtn}>
                            Review {deviceCount(picked.length)}
                        </button>
                    </div>
                )}
            </div>
            {shown.length === 0 && show === 'fix' && fixable > 0 && !byKind ? null : shown.length === 0 && search ? (
                <NoMatch search={search} devices={devices} byKind={byKind && fixable > 0} show={show} others={([['fix', fixable], ['unverified', unverified.length], ['settled', settled.length]] as const).filter(([s, n]) => s !== show && n > 0)} onShow={setShow} onTree={onTree} />
            ) : shown.length === 0 ? (
                <p className="rounded-2xl bg-white/[0.02] p-5 text-sm text-white/70 ring-1 ring-white/[0.06]">
                    {byKind && fixable > 0 ? 'Nothing left with this evidence.' : show === 'fix' ? 'Nothing to fix: everything that could be checked matches.' 
                        : show === 'unverified' ? 'Everything here could be checked.' : 'Nothing has been settled by hand yet. Under the other two lists you can confirm a record the network can\'t show, mark a difference as intended, or dismiss one for now.'}
                </p>
            ) : show === 'unverified' ? (
                <Unverified devices={shown} all={allUnverified} sort={sorted} onSort={onSort} settle={isAdmin ? settle : null} {...rows} />
            ) : show === 'settled' ? (
                <SettledTable devices={shown} sort={sorted} onSort={onSort} settle={isAdmin ? settle : null} {...rows} />
            ) : (
                <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
                    <table className={`w-full table-fixed border-collapse ${evidence ? 'min-w-[960px]' : 'min-w-[800px]'}`}>
                        <thead>
                            <tr className="border-b border-white/10">
                                {boxes && <TickAll devices={shown} ticks={boxes} label="Select all devices" />}
                                <SortTh col="name" width="w-[22%]" sort={sorted} onSort={onSort}>Device</SortTh>
                                <SortTh col="result" width="w-[185px]" sort={sorted} onSort={onSort}>Result</SortTh>
                                <SortTh col="parent" width="w-[17%]" sort={sorted} onSort={onSort}>Recorded parent</SortTh>
                                <SortTh col="link" width="w-[22%]" sort={sorted} onSort={onSort}>Recorded link</SortTh>
                                <SortTh col="found" width="w-[23%]" sort={sorted} onSort={onSort}>Found</SortTh>
                                {evidence && <SortTh col="evidence" width="w-[16%]" sort={sorted} onSort={onSort}>Evidence</SortTh>}
                                <th scope="col" className="w-11"><span className="sr-only">Menu</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            {shown.map((d) => (
                                <Row key={d.id} device={d} ticks={boxes} {...rows}>
                                    <td className={td}><ResultPill device={d} /><Back device={d} /></td>
                                    <td className={td}><Places places={[recordedParent(d)]} /></td>
                                    <td className={td}><Places places={recordedLinks(d)} /></td>
                                    <td className={`${td} break-words`}><Places places={foundPlaces(d)} /></td>
                                    {evidence && <td className={td}>{d.found && <span className={d.found.strong ? undefined : 'text-amber-300'}>{strengthText(d.found)}</span>}</td>}
                                </Row>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            {show === 'fix' && !byKind && vms.length > 0 && <VmTable vms={vms} accept={isAdmin ? accept : null} />}
            {show === 'fix' && !byKind && extra.length > 0 && <ExtraTable devices={extra} ticks={boxes} {...rows} />}
        </div>
    );
}

/** Who settled it before, for one that's back. */
function Back({ device: d }: { device: CheckedDevice }) {
    const { data: me } = useCurrentUser();
    return d.mark && !d.mark.stands ? <p className="mt-1 text-xs text-white/60">{backText(d.mark, me?.id)}.</p> : null;
}

interface Sorting {
    sort: Sort<Col>;
    onSort: (col: Col) => void;
}

const frame = 'overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]';
const menuTh = <th scope="col" className="w-11"><span className="sr-only">Menu</span></th>;

/** What the network can't show: the ones with a record to confirm, the ones without, and the ones that don't answer. */
function Unverified({ devices, all, sort, onSort, settle, ...rows }: Rows & Sorting & { devices: CheckedDevice[]; all: CheckedDevice[]; settle: Settling | null }) {
    const [ticked, setTicked] = useHistoryState<ReadonlySet<number>>('known', new Set());
    const [idleOpen, setIdleOpen] = useHistoryState('idle', false);
    const idle = devices.filter(isIdle);
    const recorded = devices.filter((d) => !isIdle(d) && isRecorded(d));
    const bare = devices.filter((d) => !isIdle(d) && !isRecorded(d));
    const ticks: Ticks | null = settle && {
        can: () => true,
        has: (d) => ticked.has(d.id),
        set: (list, on) => setTicked((s) => {
            const next = new Set(s);
            for (const d of list) if (on) next.add(d.id); else next.delete(d.id);
            return next;
        }),
    };
    const picked = recorded.filter((d) => ticked.has(d.id));
    const hidden = all.filter((d) => ticked.has(d.id)).length - picked.length;
    // One that's settled loses its tick, so it isn't still there if it comes back.
    useEffect(() => {
        const here = new Set(all.map((d) => d.id));
        if ([...ticked].some((id) => !here.has(id))) setTicked((s) => new Set([...s].filter((id) => here.has(id))));
    }, [all, ticked, setTicked]);
    const open = idleOpen || rows.search !== '';
    const Caret = open ? CaretDown : CaretRight;
    const columns = (
        <>
            <SortTh col="name" width="w-[22%]" sort={sort} onSort={onSort}>Device</SortTh>
            <SortTh col="parent" width="w-[17%]" sort={sort} onSort={onSort}>Recorded parent</SortTh>
            <SortTh col="link" width="w-[21%]" sort={sort} onSort={onSort}>Recorded link</SortTh>
            <SortTh col="why" width="" sort={sort} onSort={onSort}>Why it can't be verified</SortTh>
            {menuTh}
        </>
    );
    const cells = (d: CheckedDevice) => (
        <>
            <td className={td}><Places places={[recordedParent(d)]} /></td>
            <td className={td}><Places places={recordedLinks(d)} /></td>
            <td className={`${td} break-words`}>{d.reason}<Back device={d} /></td>
        </>
    );

    return (
        <div className="flex flex-col gap-5">
            {recorded.length > 0 && (
                <section className="flex flex-col gap-3">
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h2 className="text-sm font-bold text-white">Recorded, but the network can't show it</h2>
                            <p className="text-sm text-white/70">{settle ? 'Tick the ones you know are right.' : 'An admin can confirm the ones that are right.'}</p>
                        </div>
                        {settle && (
                            <div className="flex flex-wrap items-center gap-2.5">
                                <span className="text-xs text-white/60" aria-live="polite">{picked.length} selected{hidden > 0 && `. ${hidden} more ticked, hidden by the search.`}</span>
                                <button type="button" disabled={picked.length === 0 || settle.busy} onClick={() => settle.save('dismissed', picked.map(settleItem))} className={quietBtn}>Dismiss</button>
                                <button type="button" disabled={picked.length === 0 || settle.busy} onClick={() => settle.confirm(picked)} className={primaryBtn}>Confirm {picked.length > 0 ? `${picked.length} ` : ''}as recorded</button>
                            </div>
                        )}
                    </div>
                    <div className={frame}>
                        <table className="w-full min-w-[800px] table-fixed border-collapse">
                            <thead><tr className="border-b border-white/10">{ticks && <TickAll devices={recorded} ticks={ticks} label="Select all recorded devices" />}{columns}</tr></thead>
                            <tbody>{recorded.map((d) => <Row key={d.id} device={d} ticks={ticks} {...rows}>{cells(d)}</Row>)}</tbody>
                        </table>
                    </div>
                </section>
            )}
            {bare.length > 0 && (
                <section className="flex flex-col gap-3">
                    <div>
                        <h2 className="text-sm font-bold text-white">Nothing recorded</h2>
                        <p className="text-sm text-white/70">Only you can say where these are.</p>
                    </div>
                    <div className={frame}>
                        <table className="w-full min-w-[720px] table-fixed border-collapse">
                            <thead>
                                <tr className="border-b border-white/10">
                                    <SortTh col="name" width="w-[28%]" sort={sort} onSort={onSort}>Device</SortTh>
                                    <SortTh col="why" width="" sort={sort} onSort={onSort}>Why it can't be verified</SortTh>
                                    {settle && <th scope="col" className="w-[230px]"><span className="sr-only">Settle</span></th>}
                                    {menuTh}
                                </tr>
                            </thead>
                            <tbody>
                                {bare.map((d) => (
                                    <Row key={d.id} device={d} ticks={null} {...rows}>
                                        <td className={`${td} break-words`}>{d.reason}<Back device={d} /></td>
                                        {settle && (
                                            <td className="px-3 py-2 text-right align-top">
                                                <span className="inline-flex items-center gap-3">
                                                    <button type="button" disabled={settle.busy} onClick={() => settle.save('dismissed', [settleItem(d)])} aria-label={`Dismiss ${d.name}`} className="rounded text-xs font-semibold text-emerald-300 hover:text-emerald-200 disabled:opacity-40">Dismiss</button>
                                                    <button type="button" disabled={settle.busy} onClick={() => settle.sayWhere(d)} aria-label={`Say where ${d.name} is`} className={`${quietBtn} whitespace-nowrap`}>Say where it is</button>
                                                </span>
                                            </td>
                                        )}
                                    </Row>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
            {idle.length > 0 && (
                <section className={frame}>
                    <button type="button" aria-expanded={open} onClick={() => setIdleOpen(!idleOpen)} className="flex w-full flex-wrap items-center gap-x-2.5 gap-y-1 px-4 py-3 text-left text-sm">
                        <Caret weight="bold" className="h-3.5 w-3.5 shrink-0 text-white/60" aria-hidden="true" />
                        <span className="font-semibold text-white">Down or paused {idle.length}</span>
                        <span className="text-white/60">My Mate checks these again once they answer, so there's usually nothing to do.</span>
                    </button>
                    {open && (
                        <table className="w-full min-w-[800px] table-fixed border-collapse border-t border-white/10">
                            <thead><tr className="border-b border-white/10">{columns}</tr></thead>
                            <tbody>{idle.map((d) => <Row key={d.id} device={d} ticks={null} {...rows}>{cells(d)}</Row>)}</tbody>
                        </table>
                    )}
                </section>
            )}
        </div>
    );
}

/** Everything decided by hand that still stands. */
function SettledTable({ devices, sort, onSort, settle, ...rows }: Rows & Sorting & { devices: CheckedDevice[]; settle: Settling | null }) {
    const { data: me } = useCurrentUser();
    // The side panel says who too, and leaves less room.
    const who = rows.selected === null;
    return (
        <section className="flex flex-col gap-3">
            <div>
                <h2 className="text-sm font-bold text-white">Settled by hand</h2>
                <p className="text-sm text-white/70">These stay out of the other two lists until the network or the record says something new. Reopen puts one back.</p>
            </div>
            <div className={frame}>
                <table className={`w-full table-fixed border-collapse ${who ? 'min-w-[1000px]' : 'min-w-[820px]'}`}>
                    <thead>
                        <tr className="border-b border-white/10">
                            <SortTh col="name" width="w-[18%]" sort={sort} onSort={onSort}>Device</SortTh>
                            <SortTh col="result" width="w-[130px]" sort={sort} onSort={onSort}>Settled as</SortTh>
                            <SortTh col="parent" width="w-[15%]" sort={sort} onSort={onSort}>Recorded parent</SortTh>
                            <SortTh col="link" width="w-[17%]" sort={sort} onSort={onSort}>Recorded link</SortTh>
                            <SortTh col="note" width="" sort={sort} onSort={onSort}>Note</SortTh>
                            {who && <SortTh col="who" width="w-[13%]" sort={sort} onSort={onSort}>Who</SortTh>}
                            {settle && <th scope="col" className="w-[104px]"><span className="sr-only">Reopen</span></th>}
                            {menuTh}
                        </tr>
                    </thead>
                    <tbody>
                        {devices.map((d) => {
                            const m = d.mark!;
                            const said = saidText(m);
                            return (
                                <Row key={d.id} device={d} ticks={null} {...rows}>
                                    <td className={td}><ResultPill device={d} /></td>
                                    <td className={td}><Places places={[recordedParent(d)]} /></td>
                                    <td className={td}><Places places={recordedLinks(d)} /></td>
                                    <td className={`${td} break-words`}>{m.note}{said && <p className="text-xs text-white/60">{said}</p>}</td>
                                    {who && <td className={`${td} text-xs text-white/65`} title={new Date(m.at).toLocaleString()}>{whoText(m.user, me?.id)}, {relativeTime(m.at)}</td>}
                                    {settle && <td className="px-3 py-2 text-right align-top"><button type="button" disabled={settle.busy} onClick={() => settle.reopen([d])} aria-label={`Reopen ${d.name}`} className={quietBtn}>Reopen</button></td>}
                                </Row>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

/** Nothing in this list matches the search: where it is instead. */
function NoMatch({ search, devices, byKind, show, others, onShow, onTree }: { search: string; devices: CheckedDevice[]; byKind: boolean; show: Show; others: (readonly [Show, number])[]; onShow: (s: Show) => void; onTree: () => void }) {
    const here = devices.filter((d) => isDevice(d, search));
    const button = (label: string, onClick: () => void) => <button type="button" onClick={onClick} className="rounded font-semibold text-emerald-300 hover:text-emerald-200">{label}</button>;
    return (
        <p className="rounded-2xl bg-white/[0.02] p-5 text-sm text-white/70 ring-1 ring-white/[0.06]" aria-live="polite">
            {byKind ? <>Nothing with this evidence matches “{search}”.</>
                : others.length > 0 ? <>Nothing {show === 'fix' ? 'that can be fixed' : show === 'unverified' ? "that can't be verified" : 'settled by hand'} matches “{search}”. {others.map(([s, n], i) => <span key={s}>{i > 0 && ', '}{button(`${n} ${n === 1 ? 'match' : 'matches'} under ${LISTS[s]}`, () => onShow(s))}</span>)}</>
                    : here.length === 0 ? <>No problems match “{search}”.</>
                        : <>No problems match “{search}”. {here.length === 1 ? `${here[0].name} is here, with nothing to fix.` : `${here.length} devices do, with nothing to fix.`} {button(`Show ${here.length === 1 ? 'it' : 'them'} in the tree`, onTree)}</>}
        </p>
    );
}

function Row({ device: d, ticks, search, selected, onSelect, menu, children }: Rows & { device: CheckedDevice; ticks: Ticks | null; children: React.ReactNode }) {
    return (
        <tr onContextMenu={rowMenu(menu, d)} onClick={rowClick(() => onSelect(d.id))} className={`group cursor-pointer border-b border-white/[0.05] last:border-0 ${selected === d.id || menu.openFor === d.id ? 'bg-white/[0.05]' : 'hover:bg-white/[0.02]'}`}>
            {ticks && (
                <td className="py-2 pl-3 align-top">
                    {ticks.can(d) && <input type="checkbox" checked={ticks.has(d)} onChange={(e) => ticks.set([d], e.target.checked)} aria-label={`Select ${d.name}`} className="mt-0.5 h-4 w-4 accent-emerald-500" />}
                </td>
            )}
            <th scope="row" className="px-3 py-2 text-left align-top text-sm font-normal">
                <DeviceName device={d} open={selected === d.id} onSelect={onSelect} mac={macHit(d, search)} />
            </th>
            {children}
            <RowMenuCell menu={menu} device={d} />
        </tr>
    );
}

function TickAll({ devices, ticks, label }: { devices: CheckedDevice[]; ticks: Ticks; label: string }) {
    const can = devices.filter(ticks.can);
    const n = can.filter(ticks.has).length;
    return (
        <th scope="col" className="w-9 py-2 pl-3 text-left">
            {can.length > 0 && (
                <input
                    type="checkbox"
                    ref={(el) => {
                        if (el) el.indeterminate = n > 0 && n < can.length;
                    }}
                    checked={n === can.length}
                    onChange={() => ticks.set(can, n < can.length)}
                    aria-label={label}
                    className="h-4 w-4 align-middle accent-emerald-500"
                />
            )}
        </th>
    );
}

/** Virtual machines without a host, by the port they were found on: one answer does for all of them. */
function VmTable({ vms, accept }: { vms: CheckedDevice[]; accept: Accept | null }) {
    const places = new Map<string, CheckedDevice[]>();
    for (const d of vms) places.set(d.needs_host!.place, [...(places.get(d.needs_host!.place) ?? []), d]);
    return (
        <section className="mt-2 flex flex-col gap-3">
            <div>
                <h2 className="text-sm font-bold text-white">Virtual machines</h2>
                <p className="text-sm text-white/70">The network shows the port they're behind, but not which host they run on.</p>
            </div>
            <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
                <table className="w-full min-w-[640px] table-fixed border-collapse">
                    <thead>
                        <tr className="border-b border-white/10">
                            <th scope="col" className={`${th} w-[32%]`}>Found on</th>
                            <th scope="col" className={th}>Virtual machines</th>
                            {accept && <th scope="col" className="w-[200px]"><span className="sr-only">Choose</span></th>}
                        </tr>
                    </thead>
                    <tbody>
                        {[...places].map(([place, list]) => (
                            <tr key={place} className="border-b border-white/[0.05] last:border-0">
                                <th scope="row" className={`${td} break-words text-left font-semibold text-white`}><Places places={foundPlaces(list[0])} /></th>
                                <td className={`${td} break-words`} title={list.map((d) => `${d.name} ${d.mgmt_ip ?? ''}`.trim()).join(', ')}>
                                    <div className="flex flex-wrap gap-x-5 gap-y-1">
                                        {list.slice(0, 4).map((d) => (
                                            <div key={d.id} className="flex min-w-0 flex-col items-start">
                                                <DeviceLink id={d.id} className="max-w-full truncate hover:text-white hover:underline"><Hits text={d.name} /></DeviceLink>
                                                <Ip ip={d.mgmt_ip} />
                                            </div>
                                        ))}
                                        {list.length > 4 && <span className="text-white/60">and {list.length - 4} more</span>}
                                    </div>
                                </td>
                                {accept && (
                                    <td className="px-3 py-2 text-right align-top">
                                        <button type="button" disabled={accept.busy} onClick={() => accept.chooseHost(list)} className={quietBtn}>Choose where {list.length === 1 ? 'it runs' : 'they run'}</button>
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}

/** Devices with a link that matches, and another to the same place that lacks its port. */
function ExtraTable({ devices, ticks, ...rows }: Rows & { devices: CheckedDevice[]; ticks: Ticks | null }) {
    return (
        <section className="mt-2 flex flex-col gap-3">
            <div>
                <h2 className="text-sm font-bold text-white">Extra links</h2>
                <p className="text-sm text-white/70">Each of these has a link that matches the network, and another to the same device with no port. That one is probably left over from an import.</p>
            </div>
            <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
                <table className="w-full min-w-[720px] table-fixed border-collapse">
                    <thead>
                        <tr className="border-b border-white/10">
                            {ticks && <TickAll devices={devices} ticks={ticks} label="Select all extra links" />}
                            <th scope="col" className={`${th} w-[30%]`}>Device</th>
                            <th scope="col" className={`${th} w-[27%]`}>Link that matches</th>
                            <th scope="col" className={`${th} w-[23%]`}>Extra</th>
                            <th scope="col" className={`${th} w-[20%]`}>See it on</th>
                            <th scope="col" className="w-11"><span className="sr-only">Menu</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        {devices.map((d) => (
                            <Row key={d.id} device={d} ticks={ticks} {...rows}>
                                <td className={td}><Places places={recordedLinks(d).slice(0, 1)} /></td>
                                <td className={td}><span className="text-amber-300">{extraText(d)}</span></td>
                                <td className={td}>{ticks && d.maps.length === 0 ? <span className="text-white/55">Not on a map</span> : <ViewOnMap device={d} />}</td>
                            </Row>
                        ))}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
