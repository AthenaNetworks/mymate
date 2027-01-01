import { useEffect, useMemo, useState } from 'react';
import { Funnel } from '@phosphor-icons/react';
import { viewedKey, viewedParams, type ViewedPlace } from '../../../lib/place';
import { useMediaQuery } from '../../../lib/useMediaQuery';
import { describeScope } from '../../../lib/scope';
import { setQuery } from '../../device-page/lib/location';
import { PlaceHeading, PlaceMissing, UsualFilterNote, useViewedPlace } from '../../places/components/PlaceHeading';
import { useMaps } from '../../maps/api/maps';
import { usePlaceReport, type MapAvailabilityDevice } from '../../maps/api/mapAvailability';
import { Cards, DeviceSheet, Sheet, Summary, Table } from '../../maps/components/MapAvailabilityView';
import { SORTS, hideFullDevices, isFull, sortDevices } from '../../maps/lib/availabilityList';
import { scopeParam } from '../api/availability';
import { REPORT_SUBMAPS, changed, cleared, readPrefs, reportQuery, sharedPrefs, writePrefs, type AvailabilityPagePrefs } from '../lib/availabilityPrefs';
import {
    ClearButton,
    FilterDialog,
    FilterRow,
    FiltersSheetBody,
    HideFullToggle,
    LegendNotes,
    PhoneFilterLine,
    RangePills,
    RebootsToggle,
    Segments,
    SortSelect,
    ctl,
} from './AvailabilityControls';

/**
 * The Availability page looking at one site, map or device (/availability?view=site:12): every
 * device there (a map's sub-maps too, unless they're off; a device's everything below it, unless
 * it's that one only), each with its availability strip on one shared time axis, its uptime,
 * downtime and outage count. The device page's Events tab strip, for a whole place at once.
 *
 * Its controls are the whole-network view's, laid out the same way, and the choices they share
 * (range, Reboots, Hide 100% uptime) carry between the two. The device filter doesn't: it starts
 * off here, so a link shows the whole place, and what's set here isn't kept. The range, sub-maps
 * and filter are in the URL, so a copied link opens the same report. A phone gets cards instead of
 * the table, tapping a card opens its outages in a sheet, and the controls move into a sheet too.
 */

/** The choices kept only per browser (the rest are in the URL). */
const pickLocal = (p: AvailabilityPagePrefs) => ({ hideFull: p.hideFull, showReboots: p.showReboots, reportSort: p.reportSort });

export function PlaceReport({ place, params }: { place: ViewedPlace; params: URLSearchParams }) {
    const isMap = place.kind === 'map';
    const viewing = isMap ? 'map' : 'place';
    const fromUrl = readPrefs(params, true);
    const [local, setLocal] = useState(() => pickLocal(fromUrl));
    const prefs: AvailabilityPagePrefs = { ...fromUrl, ...local };

    const update = (patch: Partial<AvailabilityPagePrefs>) => {
        const next = { ...prefs, ...patch };
        writePrefs(next, { keepScope: true });
        setLocal(pickLocal(next));
        setQuery(reportQuery(next, isMap));
    };

    // Opened without them, put this browser's choices into the URL, so a copied link opens the same report.
    useEffect(() => {
        setQuery(reportQuery(prefs, isMap));
        // only on arrival
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const { info, missing } = useViewedPlace('availability', place);
    const submaps = isMap && prefs.reportSubmaps !== 'off';
    const { data, isLoading, isError, isFetching } = usePlaceReport(viewedKey(place), prefs.range, { submaps, only: place.only, scope: scopeParam(prefs.scope) });
    const { data: maps } = useMaps();
    const phone = useMediaQuery('(max-width: 639px)');
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [editing, setEditing] = useState(false);
    const [sheet, setSheet] = useState<MapAvailabilityDevice | null>(null);
    const [usual] = useState(() => sharedPrefs().scope);

    const shown = useMemo(() => (data ? sortDevices(hideFullDevices(data.devices, prefs.hideFull), prefs.reportSort) : []), [data, prefs.hideFull, prefs.reportSort]);
    const hiddenFull = data && prefs.hideFull ? data.devices.filter(isFull).length : 0;
    const filterText = prefs.scope ? describeScope(prefs.scope, maps) : null;
    const counting = data ? `${data.summary.devices} device${data.summary.devices === 1 ? '' : 's'}` : undefined;
    const where = place.kind === 'site' ? 'at this site' : isMap ? `on this map${submaps ? ' (sub-maps included)' : ''}` : place.only ? '' : 'here: this device and everything below it';

    const ranges = <RangePills value={prefs.range} onChange={(range) => update({ range })} />;
    const submapSwitch = isMap ? <Segments label="Sub-maps" options={REPORT_SUBMAPS} value={prefs.reportSubmaps} onChange={(reportSubmaps) => update({ reportSubmaps })} /> : undefined;
    const usualNote = usual && !prefs.scope && !missing && <UsualFilterNote place={place} scope={usual} onUse={() => update({ scope: usual })} />;

    return (
        <div className="h-full overflow-y-auto">
            <div className="flex flex-col gap-4 px-4 py-5 sm:px-6">
                <PlaceHeading page="availability" place={place} info={info} missing={missing} range={prefs.range}>
                    {phone ? (
                        <button type="button" onClick={() => setFiltersOpen(true)} className={`${ctl} flex min-h-[44px] items-center gap-1.5`}>
                            <Funnel className="h-4 w-4" /> Filters{prefs.scope ? ' · 1' : ''}
                        </button>
                    ) : (
                        <>
                            {changed(prefs, viewing) && <ClearButton onClick={() => update(cleared(prefs, viewing))} />}
                            {ranges}
                        </>
                    )}
                </PlaceHeading>

                {missing ? (
                    <PlaceMissing page="availability" place={place} />
                ) : (
                    <>
                        {phone ? (
                            <div className="flex flex-col gap-2.5">
                                <div className="flex justify-center">{ranges}</div>
                                {filterText && <PhoneFilterLine filterText={filterText} counting={counting} onClear={() => update({ scope: null })} />}
                                {usualNote}
                            </div>
                        ) : (
                            <div className="flex flex-col gap-2">
                                <FilterRow scope={prefs.scope} onScope={(scope) => update({ scope })} onMore={() => setEditing(true)} filterText={filterText} counting={counting}>
                                    {submapSwitch && <span className="flex items-center gap-2 text-xs text-white/50">Sub-maps {submapSwitch}</span>}
                                    <RebootsToggle on={prefs.showReboots} onChange={(showReboots) => update({ showReboots })} />
                                    <HideFullToggle on={prefs.hideFull} onChange={(hideFull) => update({ hideFull })} />
                                    <SortSelect options={SORTS} value={prefs.reportSort} onChange={(reportSort) => update({ reportSort })} />
                                    {isFetching && !isLoading && <span className="text-[11px] text-white/35">Updating...</span>}
                                </FilterRow>
                                {usualNote}
                            </div>
                        )}

                        {isError && !data ? (
                            <p className="py-10 text-center text-sm text-white/55">The report couldn't be loaded.</p>
                        ) : isLoading || !data ? (
                            <p className="py-10 text-center text-sm text-white/45">Loading the report...</p>
                        ) : (
                            <>
                                <Summary data={data} />
                                <LegendNotes reboots={prefs.showReboots} keptFrom={data.kept_from} retentionDays={data.retention_days} />
                                {shown.length === 0 ? (
                                    <p className="rounded-2xl bg-white/[0.02] py-10 text-center text-sm text-white/45 ring-1 ring-white/[0.06]">
                                        {data.devices.length > 0
                                            ? 'Every device is at 100%.'
                                            : prefs.scope
                                              ? 'No devices here match the filter.'
                                              : isMap
                                                ? `No devices on this map${submaps ? ' or its sub-maps' : ''}.`
                                                : 'No devices at this site.'}
                                    </p>
                                ) : phone ? (
                                    <Cards data={data} devices={shown} onOpen={setSheet} boots={prefs.showReboots} />
                                ) : (
                                    <Table data={data} devices={shown} grouped={isMap && prefs.reportSubmaps === 'grouped'} boots={prefs.showReboots} />
                                )}
                                <p className="text-[11px] text-white/40">
                                    Showing {shown.length} of {data.devices.length} device{data.devices.length === 1 ? '' : 's'}
                                    {where && ` ${where}`}.{hiddenFull > 0 && ` ${hiddenFull} at 100% ${hiddenFull === 1 ? 'is' : 'are'} hidden.`}
                                </p>
                            </>
                        )}
                    </>
                )}
            </div>

            {editing && (
                <FilterDialog
                    scope={prefs.scope}
                    within={{ ...viewedParams(place), submaps: submaps ? 1 : 0 }}
                    onClose={() => setEditing(false)}
                    onApply={(scope) => {
                        update({ scope });
                        setEditing(false);
                    }}
                />
            )}

            {phone && filtersOpen && (
                <Sheet title="Filters" onClose={() => setFiltersOpen(false)}>
                    <FiltersSheetBody
                        scope={prefs.scope}
                        onScope={(scope) => update({ scope })}
                        onMore={() => setEditing(true)}
                        submaps={submapSwitch}
                        sorts={SORTS}
                        sort={prefs.reportSort}
                        onSort={(reportSort) => update({ reportSort })}
                        showReboots={prefs.showReboots}
                        onReboots={(showReboots) => update({ showReboots })}
                        hideFull={prefs.hideFull}
                        onHideFull={(hideFull) => update({ hideFull })}
                        onReset={() => update(cleared(prefs, viewing))}
                        onDone={() => setFiltersOpen(false)}
                        doneLabel={`Show ${shown.length} device${shown.length === 1 ? '' : 's'}`}
                    />
                </Sheet>
            )}

            {phone && sheet && data && <DeviceSheet data={data} device={data.devices.find((d) => d.id === sheet.id) ?? sheet} onClose={() => setSheet(null)} />}
        </div>
    );
}
