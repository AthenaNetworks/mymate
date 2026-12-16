import { useEffect, useLayoutEffect, useRef, useState, type DragEvent, type ReactNode } from 'react';
import { Funnel, GearSix } from '@phosphor-icons/react';
import { useOutageHistogram, useOutageLaneDevices, useOutageLanes, useOutageLongDown, useOutages } from '../api/getOutages';
import { StatusDot } from '../../../components/StatusDot';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { DeviceGlyph } from '../../topology/nodes/DeviceGlyph';
import { displayName } from '../../../lib/deviceName';
import { relativeTime } from '../../../lib/relativeTime';
import { useMediaQuery } from '../../../lib/useMediaQuery';
import { useMaps } from '../../maps/api/maps';
import { Sheet } from '../../maps/components/MapAvailabilityView';
import { useShowOnMap } from '../../maps/lib/useShowOnMap';
import { setQuery } from '../../device-page/lib/location';
import { describeScope, toCombination, type FullScope } from '../../../lib/scope';
import { cleanScope, onlyType } from '../../availability/lib/availabilityPrefs';
import {
    ClearButton,
    FilterDialog,
    FilterRow,
    FiltersSheetBody,
    PhoneFilterLine,
    RebootsToggle,
    Segments,
    Toggle,
    ctl,
    sentence,
} from '../../availability/components/AvailabilityControls';
import {
    BUILT_IN_FILTERS,
    MIN_DURATION_OPTIONS,
    OUTAGE_RANGES,
    loadOutagePrefs,
    loadOutageSettings,
    moveColumn,
    rangeWords,
    readRange,
    sameFilters,
    saveOutagePrefs,
    saveOutageSettings,
    type OutageChartView,
    type OutageColourBy,
    type OutageColumnId,
    type OutageFilters,
    type OutageStateFilter,
    type OutageTimeFormat,
} from '../lib/outagePrefs';
import { OutageHistogram } from './OutageHistogram';
import type { LanePick } from './OutageLanes';
import { OutageSettingsPanel } from './OutageSettingsPanel';
import type { NetworkMap, Outage, OutageHistogramGroup, OutageRange } from '../../../types';

function fmtDuration(s: number | null): string {
    if (s === null) return '-';
    if (s < 60) return `${s}s`;
    const m = Math.floor(s / 60);
    if (m < 60) return `${m}m ${s % 60}s`;
    const h = Math.floor(m / 60);
    return `${h}h ${m % 60}m`;
}

const STATES: { value: OutageStateFilter; label: string; title: string }[] = [
    { value: 'all', label: 'All', title: 'Ongoing and resolved outages' },
    { value: 'open', label: 'Ongoing', title: 'Devices still down' },
    { value: 'closed', label: 'Resolved', title: 'Outages that have ended' },
];

const TIME_ZONE = Intl.DateTimeFormat().resolvedOptions().timeZone;

/** "Thu 27 Nov, 14:32:07" in the browser's time zone; the year only when it isn't this one. */
function fmtDateTime(iso: string): string {
    const d = new Date(iso);
    return d.toLocaleString([], {
        weekday: 'short',
        day: 'numeric',
        month: 'short',
        ...(d.getFullYear() !== new Date().getFullYear() ? { year: 'numeric' } : {}),
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

/** A time in the chosen format, with the other format on hover. */
function TimeText({ iso, format }: { iso: string; format: OutageTimeFormat }) {
    return format === 'datetime' ? (
        <span title={relativeTime(iso)}>{fmtDateTime(iso)}</span>
    ) : (
        <span title={`${fmtDateTime(iso)} (${TIME_ZONE})`}>{relativeTime(iso)}</span>
    );
}

/** My Mate records "unreachable"; anything else came from a Dude import (its service or status). */
function causeLabel(cause: string | null): { text: string; title?: string } {
    if (cause === null || cause === '') return { text: '–' };
    if (cause === 'unreachable') return { text: 'Unreachable', title: "Stopped answering My Mate's pings" };
    return { text: cause, title: 'Imported from The Dude' };
}

/** "last 24 hours, all devices, short outages shown, all outages" - for Clear's tooltip. */
function describeFilters(f: OutageFilters, maps: NetworkMap[] | undefined): string {
    return [
        rangeWords(f.range),
        f.scope ? describeScope(f.scope, maps) : 'all devices',
        f.minDuration > 0 ? `hide under ${f.minDuration / 60} min` : 'short outages shown',
        f.hideLongDown ? 'long-term down hidden' : 'long-term down shown',
        f.state === 'all' ? 'all outages' : f.state === 'open' ? 'ongoing outages' : 'resolved outages',
    ].join(', ');
}

/** "24 hours", "3 days", "a week". */
function fmtHours(h: number): string {
    if (h === 168) return 'a week';
    if (h >= 48 && h % 24 === 0) return `${h / 24} days`;
    return `${h} hour${h === 1 ? '' : 's'}`;
}

/** The name the rest of the app shows for the device: its alias when set, else the hostname. */
function outageDeviceName(o: Outage): string {
    return o.device_name !== null ? displayName({ name: o.device_name, alias: o.device_alias }) : `device ${o.device_id}`;
}

/** The range, state and device filter a URL names (each undefined when it names none). */
function fromUrl(params: URLSearchParams): { range?: OutageRange; state?: OutageStateFilter; scope?: FullScope | null } {
    const out: { range?: OutageRange; state?: OutageStateFilter; scope?: FullScope | null } = {};
    const range = readRange(params.get('range'));
    if (range) out.range = range;
    const state = params.get('state');
    if (state === 'all' || state === 'open' || state === 'closed') out.state = state;
    if (params.has('scope')) {
        try {
            out.scope = cleanScope(JSON.parse(params.get('scope') ?? ''));
        } catch {
            out.scope = null;
        }
    }
    return out;
}

/** The query string for the range, state and device filter (My Mate's defaults left out). */
function urlQuery(range: OutageRange, state: OutageStateFilter, scope: FullScope | null): Record<string, string | null> {
    return {
        range: range === BUILT_IN_FILTERS.range ? null : range,
        state: state === BUILT_IN_FILTERS.state ? null : state,
        scope: scope ? JSON.stringify(scope) : null,
    };
}

/** "14:00 - 15:00" style label for the bar the list is narrowed to. */
function windowLabel(w: { start: string; end: string }): string {
    const s = new Date(w.start);
    const e = new Date(w.end);
    const day = (d: Date) => d.toLocaleDateString([], { month: 'short', day: 'numeric' });
    const time = (d: Date) => d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    const midnight = (d: Date) => d.getHours() === 0 && d.getMinutes() === 0;
    if (midnight(s) && midnight(e)) {
        const last = new Date(e.getTime() - 1);
        return s.toDateString() === last.toDateString() ? day(s) : `${day(s)} – ${day(last)}`;
    }
    return s.toDateString() === e.toDateString() ? `${day(s)} ${time(s)} – ${time(e)}` : `${day(s)} ${time(s)} – ${day(e)} ${time(e)}`;
}

export function OutagesView() {
    // Filters, the range and the histogram's layout are remembered in this browser, like the
    // Devices page filters. The bar the list is narrowed to isn't - it belongs to this visit.
    // The gear's settings (what Clear resets to, the columns) - also kept in this browser. A first
    // visit, with no filters saved yet, starts from the Clear defaults.
    const [settings, setSettings] = useState(loadOutageSettings);
    const [settingsOpen, setSettingsOpen] = useState(false);
    const gearRef = useRef<HTMLButtonElement>(null);
    // Where the open panel sits: under the gear on a wide screen, kept there as the page scrolls or
    // the window resizes; null on a phone, where it's a full-width sheet.
    const [anchor, setAnchor] = useState<{ top: number; right: number } | null>(null);
    useLayoutEffect(() => {
        if (!settingsOpen) return;
        const place = () => {
            const r = gearRef.current?.getBoundingClientRect();
            setAnchor(r && window.matchMedia('(min-width: 640px)').matches ? { top: r.bottom + 8, right: Math.max(12, window.innerWidth - r.right) } : null);
        };
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setSettingsOpen(false);
        };
        place();
        window.addEventListener('resize', place);
        window.addEventListener('scroll', place, true);
        window.addEventListener('keydown', onKey);
        return () => {
            window.removeEventListener('resize', place);
            window.removeEventListener('scroll', place, true);
            window.removeEventListener('keydown', onKey);
        };
    }, [settingsOpen]);
    // The range, state and device filter are in the URL too, so a copied link opens the same page
    // (the URL wins over what this browser remembers). The device filter and Reboots are shared
    // with the Availability pages.
    const [arrival] = useState(() => fromUrl(new URLSearchParams(window.location.search)));
    const [saved] = useState(() => ({ ...loadOutagePrefs(settings.clearDefaults), ...arrival }));
    const [filter, setFilter] = useState<OutageStateFilter>(saved.state);
    const [scope, setScope] = useState<FullScope | null>(saved.scope);
    const [minDuration, setMinDuration] = useState(saved.minDuration);
    const [range, setRange] = useState<OutageRange>(saved.range);
    const [hideLongDown, setHideLongDown] = useState(saved.hideLongDown);
    // "Show them" on the hidden-devices chip: the list and chart show only those, for this visit.
    const [longDownOnly, setLongDownOnly] = useState(false);
    const [colourBy, setColourBy] = useState<OutageColourBy>(saved.colourBy);
    const [chartView, setChartView] = useState<OutageChartView>(saved.chartView);
    const [showReboots, setShowReboots] = useState<boolean>(saved.showReboots);
    const [collapsed, setCollapsed] = useState(saved.histogramCollapsed);
    const [bar, setBar] = useState<{ start: string; end: string } | null>(null);
    // A stretch picked on a lane: the list shows that group's outages down at any point in it.
    const [lanePick, setLanePick] = useState<LanePick | null>(null);
    // The lane opened into its devices (one at a time).
    const [openLane, setOpenLane] = useState<string | null>(null);
    const { data: maps } = useMaps();
    const phone = useMediaQuery('(max-width: 639px)');
    const [editing, setEditing] = useState(false); // the device filter's dialog
    const [filtersOpen, setFiltersOpen] = useState(false); // the phone's Filters sheet
    // The map the filter is narrowed to, when it includes exactly one (the chart groups by its sub-maps).
    const selectedMapId = scope && scope.include.map_ids.length === 1 ? scope.include.map_ids[0] : null;

    const state = filter === 'all' ? undefined : filter;
    const longDownAfter = settings.longDownHours * 3600;
    const longDown = longDownOnly ? ('only' as const) : hideLongDown ? ('hide' as const) : undefined;
    const shared = {
        scope,
        minDuration,
        range,
        ...(longDown ? { longDown, longDownAfter } : {}),
    };
    // A lane's group narrows the list too, where it can: its device type, or its map branch (the
    // chosen map's own lane is that map without its sub-maps). "Other" and "Not on a map" can't.
    const laneGroup = !lanePick
        ? {}
        : lanePick.type !== null
          ? { deviceTypes: [lanePick.type] }
          : lanePick.map_id !== null
            ? { mapId: lanePick.map_id, submaps: lanePick.map_id !== selectedMapId }
            : {};
    const listWindow = lanePick ? { from: lanePick.from, to: lanePick.to, overlap: true } : bar ? { from: bar.start, to: bar.end } : undefined;
    const { data: outages, isLoading } = useOutages(state, { ...shared, ...laneGroup, window: listWindow });
    // Kind is a Lanes grouping only; the histogram shows maps meanwhile, and Kind comes back with Lanes.
    const histogram = useOutageHistogram({ state, ...shared }, colourBy === 'kind' ? 'map' : colourBy, !collapsed && chartView === 'histogram');
    const lanes = useOutageLanes({ state, ...shared }, colourBy, !collapsed && chartView === 'lanes');
    const laneDevices = useOutageLaneDevices({ state, ...shared }, colourBy, openLane, !collapsed && chartView === 'lanes');
    // How many devices hiding long-term down leaves out (for the chip), within the other filters.
    const { data: longDownCount } = useOutageLongDown({ state, ...shared, longDownAfter }, hideLongDown || longDownOnly);
    const { go, menu } = useShowOnMap();

    useEffect(
        () => saveOutagePrefs({ state: filter, scope, minDuration, range, hideLongDown, colourBy, chartView, showReboots, histogramCollapsed: collapsed }),
        [filter, scope, minDuration, range, hideLongDown, colourBy, chartView, showReboots, collapsed],
    );
    useEffect(() => saveOutageSettings(settings), [settings]);
    // The URL follows the range, state and device filter. Opened from the menu (no query string),
    // this puts the remembered ones in, so a copied link opens the same page.
    useEffect(() => setQuery(urlQuery(range, filter, scope)), [range, filter, scope]);
    useEffect(() => {
        document.title = 'Outages';
    }, []);

    // A narrowed-to bar belongs to the chart it was picked from: any filter change redraws the
    // chart, so it lets the bar go rather than leave the list on a slice that's moved.
    const filterKey = JSON.stringify([filter, scope, minDuration, range, hideLongDown, longDownOnly, longDownAfter]);
    useEffect(() => setBar(null), [filterKey]);
    // Likewise a lane's stretch, and both when the chart is redrawn another way.
    useEffect(() => setLanePick(null), [filterKey, colourBy, chartView]);
    useEffect(() => setOpenLane(null), [colourBy, chartView]);
    // Hiding reboots hides the Kind view's rebooted lane: let go of it if it was open or picked.
    useEffect(() => {
        if (showReboots) return;
        setOpenLane((o) => (o === 'kind:rebooted' ? null : o));
        setLanePick((pk) => (pk?.key === 'kind:rebooted' ? null : pk));
    }, [showReboots]);
    useEffect(() => setBar(null), [chartView]);
    // Showing only the long-term down belongs to hiding them: turning hiding off lets it go.
    useEffect(() => {
        if (!hideLongDown) setLongDownOnly(false);
    }, [hideLongDown]);

    const rangeLabel = sentence(rangeWords(range));
    // A legend entry narrows the filter to that map branch (with its sub-maps) or that type,
    // keeping the rest of it.
    const pickGroup = (g: OutageHistogramGroup) => {
        if (g.map_id !== null) {
            const s = toCombination(scope);
            setScope(cleanScope({ ...s, include: { ...s.include, map_ids: [g.map_id], submaps: true } }));
        } else if (g.type !== null) {
            setScope(onlyType(scope, g.type));
        }
    };

    // Clear: back to the Clear defaults - the user's own (settings gear), else My Mate's (last 24
    // hours, any map, any type, short outages shown, all outages) - like the Devices page's Clear.
    // The histogram's colour and collapse are layout, not filters, so they stay. Only offered
    // while something differs from those defaults.
    const current: OutageFilters = { state: filter, scope, minDuration, range, hideLongDown };
    const defaults = settings.clearDefaults;
    const filtersActive = !sameFilters(current, defaults) || bar !== null || lanePick !== null || longDownOnly;
    const clearFilters = () => {
        setRange(defaults.range);
        setScope(defaults.scope);
        setMinDuration(defaults.minDuration);
        setFilter(defaults.state);
        setHideLongDown(defaults.hideLongDown);
        setLongDownOnly(false);
        setBar(null);
        setLanePick(null);
    };

    // The list's columns, in the chosen order (Device is always among them).
    // State as "Dot only" is a narrow column: no header text on screen (still read out), the word on hover.
    const stateDotOnly = settings.stateFormat === 'dot';
    const columns: Record<OutageColumnId, { header: ReactNode; thClass?: string; cell: (o: Outage, name: string) => ReactNode }> = {
        device: {
            header: 'Device',
            cell: (o, name) => (
                <td key="device" className="px-4 py-2.5 font-medium text-white/85">
                    {/* Beside the name (a setting): nothing, the type badge as on the Devices page, or the
                        device's icon drawn as on the map - custom icon, product photo, vendor mark or type. */}
                    <span className="flex items-center gap-2.5">
                        {settings.deviceFormat === 'icon' && (
                            <DeviceGlyph
                                deviceId={o.device_id}
                                vendor={o.device_vendor}
                                model={o.device_model}
                                type={o.device_type}
                                icon={o.device_icon}
                                iconColor={o.device_icon_color}
                                className="h-5 w-5 shrink-0"
                            />
                        )}
                        {settings.deviceFormat === 'label' && <DeviceTypeBadge type={o.device_type ?? 'unknown'} className="h-6 w-7" />}
                        <span className="min-w-0">{name}</span>
                    </span>
                </td>
            ),
        },
        ip: { header: 'IP address', cell: (o) => <td key="ip" className="px-4 py-2.5 font-mono text-xs tabular-nums text-white/55">{o.device_ip ?? '–'}</td> },
        started: {
            header: 'Started',
            cell: (o) => (
                <td key="started" className="whitespace-nowrap px-4 py-2.5 tabular-nums text-white/55">
                    <TimeText iso={o.started_at} format={settings.startedFormat} />
                </td>
            ),
        },
        ended: {
            header: 'Ended',
            cell: (o) => (
                <td key="ended" className="whitespace-nowrap px-4 py-2.5 tabular-nums text-white/55">
                    {o.ended_at ? <TimeText iso={o.ended_at} format={settings.endedFormat} /> : <span className="text-white/30" title="Still down">–</span>}
                </td>
            ),
        },
        duration: {
            header: 'Duration',
            cell: (o) => <td key="duration" className="px-4 py-2.5 tabular-nums text-white/70">{o.ongoing ? 'ongoing' : fmtDuration(o.duration_s)}</td>,
        },
        state: stateDotOnly
            ? {
                  header: <span className="sr-only">State</span>,
                  thClass: 'w-px px-3 py-2.5',
                  cell: (o) => {
                      const word = o.ongoing ? 'Down' : 'Recovered';
                      return (
                          <td key="state" className="w-px px-3 py-2.5 text-center">
                              <span role="img" aria-label={word} title={word} className="inline-flex align-middle">
                                  <StatusDot status={o.ongoing ? 'down' : 'up'} />
                              </span>
                          </td>
                      );
                  },
              }
            : {
                  header: 'State',
                  cell: (o) => (
                      <td key="state" className="px-4 py-2.5">
                          <span className="flex items-center gap-1.5 text-white/60">
                              <StatusDot status={o.ongoing ? 'down' : 'up'} />
                              {o.ongoing ? 'Down' : 'Recovered'}
                          </span>
                      </td>
                  ),
              },
        cause: {
            header: 'Cause',
            cell: (o) => {
                const c = causeLabel(o.cause);
                return (
                    <td key="cause" className="px-4 py-2.5 text-white/55" title={c.title}>
                        {c.text}
                    </td>
                );
            },
        },
        maps: {
            header: 'Maps',
            cell: (o) => {
                const names = o.device_maps.map((m) => m.name).join(', ');
                return (
                    <td key="maps" className="max-w-[16rem] truncate px-4 py-2.5 text-white/55" title={names || undefined}>
                        {names || '–'}
                    </td>
                );
            },
        },
    };
    const shown = settings.columns.filter((c) => c.visible);

    // Dragging a header moves its column (desktop: a mouse or trackpad). While dragging, `drop` is
    // where it would land, drawn as a line at that header's left or right edge.
    const canDragColumns = useMediaQuery('(pointer: fine)');
    const [dragging, setDragging] = useState<OutageColumnId | null>(null);
    const [drop, setDrop] = useState<{ id: OutageColumnId; side: 'before' | 'after'; x: number } | null>(null);
    // Where letting go would actually change the order (not on itself, or right beside where it is).
    const dropMoves =
        dragging !== null &&
        drop !== null &&
        moveColumn(settings.columns, dragging, drop.id, drop.side)
            .filter((c) => c.visible)
            .some((c, i) => c.id !== shown[i].id);
    const endDrag = () => {
        setDragging(null);
        setDrop(null);
    };
    const dragProps = (id: OutageColumnId) =>
        canDragColumns
            ? {
                  draggable: true,
                  onDragStart: (e: DragEvent<HTMLTableCellElement>) => {
                      e.dataTransfer.effectAllowed = 'move';
                      e.dataTransfer.setData('text/plain', id); // Firefox won't start a drag without data
                      setDragging(id);
                  },
                  onDragOver: (e: DragEvent<HTMLTableCellElement>) => {
                      if (dragging === null) return; // something else being dragged over the page
                      e.preventDefault();
                      e.dataTransfer.dropEffect = 'move';
                      const th = e.currentTarget;
                      const r = th.getBoundingClientRect();
                      const side = e.clientX < r.left + r.width / 2 ? 'before' : 'after';
                      const x = th.offsetLeft + (side === 'after' ? th.offsetWidth : 0);
                      if (drop?.id !== id || drop.side !== side || drop.x !== x) setDrop({ id, side, x });
                  },
                  onDrop: (e: DragEvent<HTMLTableCellElement>) => {
                      e.preventDefault();
                      if (dragging !== null && drop && dropMoves) setSettings({ ...settings, columns: moveColumn(settings.columns, dragging, drop.id, drop.side) });
                      endDrag();
                  },
                  onDragEnd: endDrag,
              }
            : {};

    const filterText = scope ? describeScope(scope, maps) : null;
    const emptyNote = [
        filter !== 'all' ? (filter === 'open' ? 'ongoing' : 'resolved') : null,
        bar ? `started ${windowLabel(bar)}` : rangeWords(range),
        filterText,
        minDuration > 0 ? `${minDuration / 60} min or longer` : null,
        longDownOnly ? `down the whole range for over ${fmtHours(settings.longDownHours)}` : null,
    ]
        .filter(Boolean)
        .join(', ');

    const ranges = <Segments label="Range" options={OUTAGE_RANGES} value={range} onChange={setRange} />;
    const shortSelect = (
        <select
            value={minDuration}
            onChange={(e) => setMinDuration(Number(e.target.value))}
            aria-label="Hide short outages"
            title="Hide resolved outages shorter than this (ongoing ones always show)"
            className={`${ctl} pr-2`}
        >
            <option value={0}>Show short outages</option>
            {MIN_DURATION_OPTIONS.map((m) => (
                <option key={m} value={m * 60}>
                    Hide under {m} min
                </option>
            ))}
        </select>
    );
    const longDownToggle = (
        <Toggle
            on={hideLongDown}
            onChange={setHideLongDown}
            label="Hide long-term down"
            title={`Hide devices that were down for the whole range and went down more than ${fmtHours(settings.longDownHours)} ago (the gear sets how long)`}
        />
    );

    return (
        <div className="h-full overflow-y-auto">
            <div className="flex flex-col gap-4 px-4 py-5 sm:px-6">
                <header className="flex flex-wrap items-end justify-between gap-3">
                    <h1 className="text-xl font-semibold tracking-tight text-white">
                        Outages
                        <span className="ml-2 text-sm font-normal text-white/45">{rangeWords(range)}</span>
                    </h1>
                    <div className="flex flex-wrap items-center gap-2.5">
                        {phone ? (
                            <button type="button" onClick={() => setFiltersOpen(true)} className={`${ctl} flex min-h-[40px] items-center gap-1.5`}>
                                <Funnel className="h-4 w-4" /> Filters{scope ? ' · 1' : ''}
                            </button>
                        ) : (
                            <>
                                {filtersActive && <ClearButton onClick={clearFilters} title={`Back to ${describeFilters(defaults, maps)}`} />}
                                {ranges}
                            </>
                        )}
                        <div>
                            <button
                                ref={gearRef}
                                type="button"
                                onClick={() => setSettingsOpen((o) => !o)}
                                aria-label="Outages page settings"
                                aria-expanded={settingsOpen}
                                title="Settings: what Clear resets to, long-term down and the list's columns"
                                className={`grid h-8 w-8 place-items-center rounded-full ring-1 transition-colors ${
                                    settingsOpen ? 'bg-emerald-500/15 text-emerald-300 ring-emerald-400/35' : 'text-white/55 ring-white/10 hover:bg-white/[0.06] hover:text-white/85'
                                }`}
                            >
                                <GearSix className="h-4 w-4" />
                            </button>
                            {settingsOpen && (
                                <OutageSettingsPanel
                                    settings={settings}
                                    onChange={setSettings}
                                    current={current}
                                    maps={maps ?? []}
                                    anchor={anchor}
                                    onClose={() => setSettingsOpen(false)}
                                />
                            )}
                        </div>
                    </div>
                </header>

                {phone ? (
                    <div className="flex flex-col gap-2.5">
                        <div className="-mx-4 flex justify-center overflow-x-auto px-4">{ranges}</div>
                        {filterText && <PhoneFilterLine filterText={filterText} onClear={() => setScope(null)} />}
                    </div>
                ) : (
                    <FilterRow scope={scope} onScope={setScope} onMore={() => setEditing(true)} filterText={filterText}>
                        <Segments label="Outages" options={STATES} value={filter} onChange={setFilter} />
                        {shortSelect}
                        {longDownToggle}
                        <RebootsToggle on={showReboots} onChange={setShowReboots} />
                    </FilterRow>
                )}

                <OutageHistogram
                    data={histogram.data}
                    isLoading={histogram.isLoading}
                    rangeLabel={rangeLabel}
                    colourBy={colourBy}
                    onColourBy={setColourBy}
                    collapsed={collapsed}
                    onToggleCollapsed={() => setCollapsed((c) => !c)}
                    selectedStart={bar?.start ?? null}
                    onSelectBar={setBar}
                    onPickGroup={pickGroup}
                    view={chartView}
                    onView={setChartView}
                    lanes={lanes.data}
                    lanesLoading={lanes.isLoading}
                    lanePick={lanePick}
                    onPickLane={setLanePick}
                    openLane={openLane}
                    onOpenLane={setOpenLane}
                    laneDevices={laneDevices.data?.lane === openLane ? laneDevices.data : undefined}
                    laneDevicesLoading={laneDevices.isLoading}
                    showReboots={showReboots}
                />

                {(bar || lanePick || longDownOnly || (hideLongDown && (longDownCount ?? 0) > 0) || (outages && outages.length >= 500)) && (
                    <div className="mb-2 flex flex-wrap items-center gap-2 px-1 text-xs text-white/50">
                        {bar && (
                            <span className="flex items-center gap-1.5 rounded-full bg-white/[0.05] py-0.5 pl-2.5 pr-1 ring-1 ring-white/10">
                                Started {windowLabel(bar)}
                                <button type="button" onClick={() => setBar(null)} className="rounded-full px-1.5 text-white/45 hover:bg-white/10 hover:text-white" aria-label="Show the whole range">
                                    ×
                                </button>
                            </span>
                        )}
                        {lanePick && (
                            <span className="flex items-center gap-1.5 rounded-full bg-white/[0.05] py-0.5 pl-2.5 pr-1 ring-1 ring-white/10">
                                {lanePick.map_id !== null || lanePick.type !== null ? `${lanePick.label.replace(/ \(this map\)$/, '')}, down` : 'Down'} {windowLabel({ start: lanePick.from, end: lanePick.to })}
                                <button type="button" onClick={() => setLanePick(null)} className="rounded-full px-1.5 text-white/45 hover:bg-white/10 hover:text-white" aria-label="Show the whole range">
                                    ×
                                </button>
                            </span>
                        )}
                        {longDownOnly ? (
                            <span className="flex items-center gap-1.5 rounded-full bg-white/[0.05] py-0.5 pl-2.5 pr-1 ring-1 ring-white/10">
                                Only devices down the whole range, for over {fmtHours(settings.longDownHours)}
                                <button type="button" onClick={() => setLongDownOnly(false)} className="rounded-full px-1.5 text-white/45 hover:bg-white/10 hover:text-white" aria-label="Hide them again">
                                    ×
                                </button>
                            </span>
                        ) : (
                            hideLongDown &&
                            (longDownCount ?? 0) > 0 && (
                                <span className="text-white/45">
                                    {longDownCount} device{longDownCount === 1 ? '' : 's'} down the whole range hidden ·{' '}
                                    <button type="button" onClick={() => setLongDownOnly(true)} className="text-emerald-300/85 hover:text-emerald-200 hover:underline">
                                        show {longDownCount === 1 ? 'it' : 'them'}
                                    </button>
                                </span>
                            )
                        )}
                        {outages && outages.length >= 500 && <span>Showing 500: everything still down, then the newest - narrow the range or filters to see the rest.</span>}
                    </div>
                )}

                {isLoading ? (
                    <p className="px-1 text-sm text-white/40">Loading...</p>
                ) : !outages || outages.length === 0 ? (
                    <div className="grid place-items-center rounded-2xl bg-white/[0.02] py-16 text-center ring-1 ring-white/[0.06]">
                        <p className="text-sm text-white/45">No outages recorded{emptyNote ? ` (${emptyNote})` : ''}.</p>
                    </div>
                ) : (
                    <div
                        className="relative overflow-x-auto rounded-2xl ring-1 ring-white/[0.06]"
                        onDragLeave={(e) => {
                            if (!e.currentTarget.contains(e.relatedTarget as Node | null)) setDrop(null);
                        }}
                    >
                        {drop && dropMoves && (
                            <div aria-hidden="true" className="pointer-events-none absolute inset-y-0 z-10 w-0.5 -translate-x-1/2 bg-emerald-400" style={{ left: drop.x }} />
                        )}
                        <table className="w-full min-w-[42rem] text-left text-sm">
                            <thead className="bg-white/[0.03] text-[11px] uppercase tracking-wide text-white/40">
                                <tr>
                                    {shown.map((c) => (
                                        <th
                                            key={c.id}
                                            title={c.id === 'state' && stateDotOnly ? 'State' : canDragColumns ? 'Drag to move this column' : undefined}
                                            {...dragProps(c.id)}
                                            className={`${columns[c.id].thClass ?? 'px-4 py-2.5'} font-medium ${canDragColumns ? 'cursor-grab select-none active:cursor-grabbing' : ''} ${
                                                dragging === c.id ? 'opacity-40' : ''
                                            }`}
                                        >
                                            {columns[c.id].header}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-white/[0.04]">
                                {outages.map((o) => {
                                    const name = outageDeviceName(o);
                                    return (
                                        <tr
                                            key={o.id}
                                            tabIndex={0}
                                            onClick={(e) => go(o.device_id, name, o.device_maps, { x: e.clientX, y: e.clientY })}
                                            onKeyDown={(e) => {
                                                if (e.key !== 'Enter' && e.key !== ' ') return;
                                                e.preventDefault();
                                                const r = e.currentTarget.getBoundingClientRect(); // a map menu opens under the row
                                                go(o.device_id, name, o.device_maps, { x: r.left + 24, y: r.bottom });
                                            }}
                                            title={o.device_maps.length === 0 ? 'Not on any map - opens the device' : 'Show on the map'}
                                            className="cursor-pointer outline-none transition-colors duration-200 hover:bg-white/[0.03] focus-visible:bg-white/[0.05] focus-visible:ring-1 focus-visible:ring-inset focus-visible:ring-emerald-400/50"
                                        >
                                            {shown.map((c) => columns[c.id].cell(o, name))}
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
            {menu}

            {editing && (
                <FilterDialog
                    scope={scope}
                    onClose={() => setEditing(false)}
                    onApply={(next) => {
                        setScope(next);
                        setEditing(false);
                    }}
                />
            )}

            {phone && filtersOpen && (
                <Sheet title="Filters" onClose={() => setFiltersOpen(false)}>
                    <FiltersSheetBody
                        scope={scope}
                        onScope={setScope}
                        onMore={() => setEditing(true)}
                        showReboots={showReboots}
                        onReboots={setShowReboots}
                        onReset={clearFilters}
                        onDone={() => setFiltersOpen(false)}
                        doneLabel="Show outages"
                    >
                        <p className="mb-1.5 mt-4 text-[11px] uppercase tracking-wider text-white/45">Outages</p>
                        <Segments label="Outages" options={STATES} value={filter} onChange={setFilter} />
                        <p className="mb-1.5 mt-4 text-[11px] uppercase tracking-wider text-white/45">Short outages</p>
                        {shortSelect}
                        <label className="mt-3 flex min-h-[46px] items-center justify-between text-sm text-white/80">
                            Hide long-term down
                            <input type="checkbox" checked={hideLongDown} onChange={(e) => setHideLongDown(e.target.checked)} className="h-5 w-5 accent-emerald-500" />
                        </label>
                    </FiltersSheetBody>
                </Sheet>
            )}
        </div>
    );
}
