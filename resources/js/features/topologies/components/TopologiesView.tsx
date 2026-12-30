import { TreeStructure } from '@phosphor-icons/react';
import { useEffect, useState } from 'react';
import { DevicePicker } from '../../../components/DevicePicker';
import { navigateTo } from '../../../lib/shellStore';
import { relativeTime } from '../../../lib/relativeTime';
import { setQuery, useLocationHref } from '../../device-page/lib/location';
import { SortTh, type Sort } from '../../sites/components/SortTh';
import { field, td, th } from '../../sites/lib/ui';
import { useTopologies, type Counts, type Scope, type TopologyRow } from '../api/topologies';
import { forgetPlaces, parseTrail } from '../lib/scope';
import { ExtraIcon } from './ResultPill';
import { Segments } from './Segments';
import { TopologyCheckPage } from './TopologyCheckPage';

/**
 * The Topologies page: do the recorded parents and links match what the network shows?
 * /topologies lists the sites or maps (?by=maps), and /topologies/{site|map|device}/{id} checks one.
 */
export function TopologiesView() {
    const href = useLocationHref();
    const url = new URL(href, window.location.origin);
    const m = url.pathname.match(/^\/topologies\/(site|map|device)\/(\d+)\/?$/i);
    if (m) {
        const scope = { kind: m[1].toLowerCase(), id: Number(m[2]) } as Scope;
        return <TopologyCheckPage key={`${scope.kind}${scope.id}`} scope={scope} view={url.searchParams.get('view')} trail={parseTrail(url.searchParams.get('trail'))} />;
    }
    return <TopologyList by={url.searchParams.get('by') === 'maps' ? 'maps' : 'sites'} />;
}

type Col = 'name' | 'device_count' | 'verified' | 'wrong' | 'incomplete' | 'unverified' | 'settled' | 'extra_links';

function TopologyList({ by }: { by: 'sites' | 'maps' }) {
    const { data, isLoading, isError } = useTopologies(by);
    useEffect(forgetPlaces, []);
    const [text, setText] = useState('');
    const [sort, setSort] = useState<Sort<Col>>({ col: 'wrong', dir: 'desc' });
    const value = (r: TopologyRow) => (sort.col === 'name' ? 0 : sort.col === 'device_count' || sort.col === 'extra_links' ? r[sort.col] : r.counts[sort.col]);
    const name = (a: TopologyRow, b: TopologyRow) => a.name.localeCompare(b.name, undefined, { numeric: true });
    const rows = (data ?? [])
        .filter((r) => r.name.toLowerCase().includes(text.trim().toLowerCase()))
        .sort((a, b) => {
            const c = sort.col === 'name' ? name(a, b) : value(a) - value(b);
            return (sort.dir === 'asc' ? c : -c) || name(a, b);
        });
    const onSort = (col: Col) => setSort((s) => ({ col, dir: s.col === col ? (s.dir === 'asc' ? 'desc' : 'asc') : col === 'name' ? 'asc' : 'desc' }));
    const one = by === 'maps' ? 'map' : 'site';

    return (
        <div className="h-full overflow-y-auto p-6 lg:p-8">
            <div className="animate-rise space-y-5">
                <header className="flex items-center gap-3">
                    <span className="grid h-9 w-9 shrink-0 place-items-center rounded-xl bg-emerald-500/15 text-emerald-300 ring-1 ring-emerald-400/20">
                        <TreeStructure weight="light" className="h-5 w-5" />
                    </span>
                    <div>
                        <h1 className="text-base font-bold tracking-tight text-white">Topologies</h1>
                        <p className="text-xs text-white/55">How well the recorded parents and links match what the network shows. Checking changes nothing.</p>
                    </div>
                </header>
                <div className="flex flex-wrap items-center gap-3">
                    <Segments label="List" value={by} onChange={(v) => setQuery({ by: v === 'maps' ? v : null })} options={[{ value: 'sites', label: 'Sites' }, { value: 'maps', label: 'Maps' }]} />
                    <input type="search" value={text} onChange={(e) => setText(e.target.value)} placeholder={`Search ${by}`} aria-label={`Search ${by}`} className={`${field} max-w-60`} />
                    <div className="w-72">
                        <DevicePicker value={null} onChange={(d) => d && navigateTo(`/topologies/device/${d.id}`)} placeholder="Check everything below a device" />
                    </div>
                </div>
                {isLoading ? (
                    <p className="text-sm text-white/60">Checking…</p>
                ) : isError ? (
                    <p className="text-sm text-rose-300">Couldn't load the results. Try again in a minute.</p>
                ) : rows.length === 0 ? (
                    <p className="text-sm text-white/70">{text.trim() ? `No ${one} matches.` : by === 'sites' ? 'No sites yet. Create them on the Sites page, or check a map instead.' : 'No maps yet.'}</p>
                ) : (
                    <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
                        <table className="w-full min-w-[1040px] table-fixed border-collapse">
                            <thead>
                                <tr className="border-b border-white/10">
                                    <SortTh col="name" width="w-[19%]" sort={sort} onSort={onSort}>{by === 'maps' ? 'Map' : 'Site'}</SortTh>
                                    <SortTh col="device_count" width="w-[8%]" right sort={sort} onSort={onSort}>Devices</SortTh>
                                    <th scope="col" className={`${th} w-[12%]`}><span className="sr-only">Share of each result</span></th>
                                    <SortTh col="verified" width="w-[8%]" right sort={sort} onSort={onSort}>Verified</SortTh>
                                    <SortTh col="wrong" width="w-[8%]" right sort={sort} onSort={onSort}>Wrong</SortTh>
                                    <SortTh col="incomplete" width="w-[10%]" right sort={sort} onSort={onSort}>Incomplete</SortTh>
                                    <SortTh col="unverified" width="w-[10%]" right sort={sort} onSort={onSort}>Can't verify</SortTh>
                                    <SortTh col="settled" width="w-[8%]" right sort={sort} onSort={onSort}>Settled</SortTh>
                                    <SortTh col="extra_links" width="w-[9%]" right sort={sort} onSort={onSort}>Extra links</SortTh>
                                    <th scope="col" className={`${th} w-[8%]`}>Last read</th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={r.id} className="border-b border-white/[0.05] last:border-0 hover:bg-white/[0.02]">
                                        <th scope="row" className="px-3 py-2 text-left text-sm font-normal">
                                            <button type="button" onClick={() => navigateTo(`/topologies/${one}/${r.id}`)} title={r.name} className="max-w-full truncate text-left font-semibold text-white hover:underline">
                                                {r.name}
                                            </button>
                                        </th>
                                        <td className={`${td} text-right tabular-nums`}>{r.device_count}</td>
                                        <td className={td}><Bar counts={r.counts} /></td>
                                        <td className={`${td} text-right tabular-nums`}>{r.counts.verified}</td>
                                        <td className={`${td} text-right tabular-nums`}><span className={r.counts.wrong ? 'font-semibold text-rose-300' : ''}>{r.counts.wrong}</span></td>
                                        <td className={`${td} text-right tabular-nums`}><span className={r.counts.incomplete ? 'font-semibold text-amber-300' : ''}>{r.counts.incomplete}</span></td>
                                        <td className={`${td} text-right tabular-nums`}>{r.counts.unverified}</td>
                                        <td className={`${td} text-right tabular-nums`}>{r.counts.settled}</td>
                                        <td className={`${td} text-right tabular-nums`}>
                                            {r.extra_links === 0 ? 0 : (
                                                <button
                                                    type="button"
                                                    onClick={() => navigateTo(`/topologies/${one}/${r.id}?view=problems`)}
                                                    title="Show them in the problems list"
                                                    aria-label={`${r.extra_links} extra ${r.extra_links === 1 ? 'link' : 'links'} in ${r.name}`}
                                                    className="inline-flex items-center gap-1.5 font-semibold text-amber-300 hover:underline"
                                                >
                                                    <ExtraIcon /> {r.extra_links}
                                                </button>
                                            )}
                                        </td>
                                        <td className={`${td} text-xs`}>{r.read_at ? relativeTime(r.read_at) : 'No data'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </div>
    );
}

/** The share of each result. The numbers are in the row, so it's only for the eye. */
function Bar({ counts }: { counts: Counts }) {
    const parts: [number, string][] = [
        [counts.verified, 'bg-emerald-500'],
        [counts.wrong, 'bg-rose-500'],
        [counts.incomplete, 'bg-amber-400'],
        [counts.settled, 'bg-sky-400'],
        [counts.unverified, 'bg-white/25'],
    ];
    return (
        <div aria-hidden="true" className="mt-1.5 flex h-2 gap-0.5 overflow-hidden rounded-full">
            {parts.filter(([n]) => n > 0).map(([n, c]) => <span key={c} className={c} style={{ flex: `${n} 0 0` }} />)}
        </div>
    );
}
