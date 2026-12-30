import { Fragment, useCallback, useLayoutEffect, useRef, useState } from 'react';
import { ArrowsClockwise, CaretRight, WarningCircle } from '@phosphor-icons/react';
import { navigateTo } from '../../../lib/shellStore';
import { relativeTime } from '../../../lib/relativeTime';
import { setQuery } from '../../device-page/lib/location';
import { quietBtn } from '../../sites/lib/ui';
import { useTopologyCheck, type CheckedDevice, type Scope, type TopologyCheck } from '../api/topologies';
import { keepInHistory, keptInHistory, useHistoryState } from '../lib/historyState';
import { scopeUrl, trailText, type Step } from '../lib/scope';
import { cleaned } from '../lib/search';
import { isProblem } from '../lib/settled';
import { extraLinks } from '../lib/tree';
import { ChangesList } from './ChangesList';
import { useDeviceMenu } from './DeviceMenu';
import { EvidencePanel } from './EvidencePanel';
import { SearchText } from './Hits';
import { ProblemsTable } from './ProblemsTable';
import { CountPills } from './ResultPill';
import { SearchBox } from './SearchBox';
import { Segments } from './Segments';
import { TopologyDiagram } from './TopologyDiagram';
import { TreeTable } from './TreeTable';
import { useAccept } from './useAccept';
import { useSettling } from './useSettling';

const NONE: CheckedDevice[] = [];

type Tab = 'tree' | 'diagram' | 'problems' | 'changes';

const isTab = (v: string | null): v is Tab => v === 'diagram' || v === 'problems' || v === 'changes';

/** One site, map, or everything below a device: its tree, a diagram of it, its problems, and what was changed from here. */
export function TopologyCheckPage({ scope, view, trail }: { scope: Scope; view: string | null; trail: Step[] }) {
    const { data, isLoading, isError, isFetching, refetch } = useTopologyCheck(scope, trailText(trail));
    const [selected, setSelected] = useHistoryState<number | null>('selected', null);
    // One search for the tree, the problems and the changes. The diagram has its own.
    const [text, setText] = useHistoryState('search', '');
    const search = cleaned(text);
    const tab: Tab = isTab(view) ? view : 'tree';
    const device = data?.devices.find((d) => d.id === selected);
    const problems = data ? data.devices.filter(isProblem).length : 0;
    const extra = data?.devices.reduce((n, d) => n + extraLinks(d).length, 0) ?? 0;
    const { accept, element: acceptDialogs } = useAccept(data?.devices ?? NONE, setSelected);
    const { settle, element: settleDialogs } = useSettling(setSelected);
    const toggle = useCallback((id: number) => setSelected((s) => (s === id ? null : id)), [setSelected]);
    // Back from a device's page finds the same place in a long list.
    const page = useRef<HTMLDivElement>(null);
    const ready = !!data;
    useLayoutEffect(() => {
        if (ready && page.current) page.current.scrollTop = keptInHistory<number>('scroll') ?? 0;
    }, [ready]);
    // A device to open the diagram on, until the tab is changed by hand: after that it's left where it was.
    const [focus, setFocus] = useState<number | null>(null);
    const menu = useDeviceMenu({
        devices: data?.devices ?? NONE,
        scope,
        trail,
        view: tab === 'tree' ? null : tab,
        onDiagram: (id) => {
            setSelected(id);
            setFocus(id);
            setQuery({ view: 'diagram' }, { push: true }); // so Back returns to the table
        },
    });
    // The diagram takes the wheel, so it fills the window instead of the page scrolling under it.
    const fill = tab === 'diagram' && !!data && data.devices.length > 0;

    return (
        <div
            ref={page}
            onClickCapture={(e) => {
                if (!(e.target as HTMLElement).closest('a')) return;
                keepInHistory('scroll', page.current?.scrollTop ?? 0);
                keepInHistory('selected', selected); // changing tabs clears these
                keepInHistory('search', text);
            }}
            className="h-full overflow-y-auto p-6 lg:p-8"
        >
            <div className={`animate-rise flex flex-col gap-4 ${fill ? 'min-h-full lg:h-full lg:min-h-[640px]' : ''}`}>
                <Trail scope={scope} name={data?.name} steps={data?.trail ?? []} view={view} />
                <header className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-lg font-bold tracking-tight text-white">
                        {scope.kind === 'device' && data ? `${data.name} and what's behind it` : (data?.name ?? 'Topology')}
                    </h1>
                    <div className="flex flex-wrap items-center gap-3">
                        {data && <span className="text-xs text-white/60">{data.devices.length} {data.devices.length === 1 ? 'device' : 'devices'}{readTimes(data)}</span>}
                        <button type="button" onClick={() => void refetch()} disabled={isFetching} className={quietBtn}>
                            <ArrowsClockwise className={`h-3.5 w-3.5 ${isFetching ? 'animate-spin' : ''}`} /> Check again
                        </button>
                    </div>
                </header>
                {isLoading && <p className="text-sm text-white/60">Checking…</p>}
                {isError && <p className="text-sm text-rose-300">Couldn't check this. It may have been deleted.</p>}
                {data && (
                    <>
                        <CountPills counts={data.counts} extra={extra} />
                        <Limits limits={data.limits} />
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <Segments
                                label="View"
                                value={tab}
                                onChange={(v) => {
                                    setFocus(null);
                                    setQuery({ view: v === 'tree' ? null : v });
                                }}
                                options={[{ value: 'tree', label: 'Tree' }, { value: 'diagram', label: 'Diagram' }, { value: 'problems', label: `Problems ${problems}` }, { value: 'changes', label: 'Changes' }]}
                            />
                            {data.devices.length > 0 && (
                                <SearchBox value={text} onChange={setText} placeholder={tab === 'changes' ? 'Name, IP, MAC, port or who' : 'Name, IP, MAC or port'} off={tab === 'diagram' ? 'Use the search on the diagram (/)' : undefined} />
                            )}
                        </div>
                        {data.devices.length === 0 ? (
                            <p className="text-sm text-white/70">There are no devices here to check.</p>
                        ) : (
                            <div className={`flex flex-wrap items-start gap-5 lg:flex-nowrap ${fill ? 'lg:min-h-0 lg:flex-1' : ''}`}>
                                <div className={`min-w-0 flex-1 basis-full lg:basis-0 ${fill ? 'h-[70vh] lg:h-full' : ''}`}>
                                    {fill ? (
                                        <TopologyDiagram devices={data.devices} selected={selected} onSelect={setSelected} scope={scope} trail={trail} focus={focus} />
                                    ) : tab === 'changes' ? (
                                        <ChangesList scope={scope} search={search} devices={data.devices} selected={selected} onSelect={toggle} />
                                    ) : tab === 'problems' ? (
                                        <SearchText.Provider value={search}><ProblemsTable devices={data.devices} search={search} selected={selected} onSelect={toggle} menu={menu} accept={accept} settle={settle} onTree={() => setQuery({ view: null })} /></SearchText.Provider>
                                    ) : (
                                        <SearchText.Provider value={search}><TreeTable devices={data.devices} search={search} selected={selected} onSelect={toggle} menu={menu} /></SearchText.Provider>
                                    )}
                                </div>
                                {device && <EvidencePanel device={device} accept={accept} settle={settle} onClose={() => setSelected(null)} />}
                            </div>
                        )}
                        {menu.element}
                        {acceptDialogs}
                        {settleDialogs}
                    </>
                )}
            </div>
        </div>
    );
}

/** Topologies, the wider checks this one was narrowed from, and this one. Real links, so they open in a new tab too. */
function Trail({ scope, name, steps, view }: { scope: Scope; name: string | undefined; steps: TopologyCheck['trail']; view: string | null }) {
    const list = (steps[0] ?? scope).kind === 'map' ? '/topologies?by=maps' : '/topologies';
    const links = [{ url: list, name: 'Topologies' }, ...steps.map((s, i) => ({ url: scopeUrl(s, steps.slice(0, i), view), name: s.name }))];
    return (
        <nav aria-label="Where this is" className="flex flex-wrap items-center gap-1.5 text-xs text-white/60">
            {links.map((l) => (
                <Fragment key={l.url}>
                    <a
                        href={l.url}
                        onClick={(e) => {
                            if (e.ctrlKey || e.metaKey || e.shiftKey) return;
                            e.preventDefault();
                            navigateTo(l.url);
                        }}
                        className="rounded hover:text-white hover:underline"
                    >
                        {l.name}
                    </a>
                    <CaretRight className="h-3 w-3 text-white/35" aria-hidden="true" />
                </Fragment>
            ))}
            <span aria-current="page" className="text-white/85">{name ?? '…'}</span>
        </nav>
    );
}

function readTimes({ read_from: from, read_to: to }: TopologyCheck): string {
    if (!from || !to) return ', no MAC tables read lately';
    const [oldest, newest] = [relativeTime(from), relativeTime(to)];
    return oldest === newest ? `, MAC tables read ${newest}` : `, MAC tables read ${newest} to ${oldest}`;
}

/** What keeps the result from being complete. The first few, since a big site can have a dozen. */
function Limits({ limits }: { limits: TopologyCheck['limits'] }) {
    const [all, setAll] = useState(false);
    if (limits.length === 0) return null;
    const shown = all ? limits : limits.slice(0, 3);
    return (
        <section aria-label="What couldn't be checked" className="flex items-start gap-3 rounded-xl bg-amber-500/[0.07] px-4 py-3 ring-1 ring-amber-400/20">
            <WarningCircle weight="bold" className="mt-0.5 h-4 w-4 shrink-0 text-amber-300" aria-hidden="true" />
            <div className="flex min-w-0 flex-col items-start gap-1">
                <ul className="flex flex-col gap-1 text-sm text-white/80">
                    {shown.map((l) => (
                        <li key={l.title}><span className="font-semibold text-white">{l.title}</span> {l.detail}</li>
                    ))}
                </ul>
                {limits.length > 3 && (
                    <button type="button" onClick={() => setAll(!all)} className="text-xs text-sky-300 hover:text-sky-200">{all ? 'Show fewer' : `Show ${limits.length - 3} more`}</button>
                )}
            </div>
        </section>
    );
}
