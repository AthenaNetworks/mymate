import { useEffect, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { X } from '@phosphor-icons/react';
import { displayName } from '../../../lib/deviceName';
import { pausedSince } from '../../../lib/paused';
import { Axis, useScale, useTicks, useWidth } from '../../device-page/components/eventsChart';
import { fmtDuration, fmtStamp } from '../../device-page/lib/format';
import { openDevicePage } from '../../device-page/lib/location';
import { HoverTip, Sheet, type Hover } from '../../maps/components/MapAvailabilityView';
import { RebootDot, RebootLane, UptimeStrip } from '../../maps/components/UptimeStrip';
import { REBOOT_HINTS, uptimeText, uptimeTone } from '../../maps/lib/availabilityList';
import type { MapAvailabilityOutage, MapAvailabilityReboot } from '../../maps/api/mapAvailability';
import { DEVICE_TYPE_OPTIONS, rangeWords } from '../lib/outagePrefs';
import { useOutageDevice } from '../api/outageInsights';
import type { OutageRange } from '../../../types';
import { FlapBadge, asStripDevice } from './OutageDeviceTable';
import { eventRangeFor, openEvents } from './OutageLanes';
import { fmtSpan } from './OutageTiles';

/**
 * One device up close, from a row of any list view: its uptime and outages over the page's range,
 * its strip, every outage and reboot (newest first), its parent, and the ways on: Show on map,
 * its Events tab, its device page. The page's filters don't apply here: it's the whole device.
 * A side panel on a computer (Esc or the backdrop closes it), a sheet on a phone.
 */
export function OutageDevicePanel({
    deviceId,
    range,
    flap,
    showReboots,
    phone,
    onClose,
    onShowOnMap,
}: {
    deviceId: number;
    range: OutageRange;
    flap: number;
    showReboots: boolean;
    phone: boolean;
    onClose: () => void;
    onShowOnMap: (deviceId: number, name: string, maps: { id: number; name: string }[], at: { x: number; y: number }) => void;
}) {
    const { data, isLoading, isError } = useOutageDevice(deviceId, range, flap);
    const d = data?.devices[0];
    const name = d ? displayName(d) : '';

    const body = isError ? (
        <p className="py-8 text-center text-sm text-white/50">This device couldn't be loaded.</p>
    ) : isLoading || !data ? (
        <p className="py-8 text-center text-sm text-white/45">Loading...</p>
    ) : !d ? (
        <p className="py-8 text-center text-sm text-white/45">No outages for this device in the {rangeWords(range)}.</p>
    ) : (
        <Body data={data} d={d} range={range} showReboots={showReboots} phone={phone} onShowOnMap={onShowOnMap} />
    );

    const title = d ? (
        <span className="flex min-w-0 items-center gap-2">
            <span className="truncate">{name}</span>
            {d.flapping && <FlapBadge />}
        </span>
    ) : (
        'Device'
    );

    if (phone) {
        return (
            <Sheet title={title} onClose={onClose}>
                {body}
            </Sheet>
        );
    }
    return <SidePanel title={title} onClose={onClose}>{body}</SidePanel>;
}

function SidePanel({ title, onClose, children }: { title: ReactNode; onClose: () => void; children: ReactNode }) {
    const ref = useRef<HTMLDivElement>(null);
    useEffect(() => {
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') onClose();
        };
        window.addEventListener('keydown', onKey);
        ref.current?.focus();
        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);
    return createPortal(
        <div className="fixed inset-0 z-40">
            <div className="absolute inset-0 bg-black/40" onClick={onClose} />
            <aside
                ref={ref}
                tabIndex={-1}
                role="dialog"
                aria-modal
                className="animate-rise absolute inset-y-0 right-0 flex w-[min(30rem,100vw)] flex-col overflow-y-auto bg-surface px-5 py-4 shadow-[-30px_0_60px_-20px_rgba(0,0,0,0.9)] outline-none ring-1 ring-white/10"
            >
                <div className="mb-1 flex items-start justify-between gap-3">
                    <div className="min-w-0 text-base font-semibold text-white">{title}</div>
                    <button type="button" onClick={onClose} aria-label="Close" className="rounded-lg p-1.5 text-white/50 hover:text-white/85">
                        <X className="h-4 w-4" />
                    </button>
                </div>
                {children}
            </aside>
        </div>,
        document.body,
    );
}

function Body({
    data,
    d,
    range,
    showReboots,
    phone,
    onShowOnMap,
}: {
    data: NonNullable<ReturnType<typeof useOutageDevice>['data']>;
    d: NonNullable<ReturnType<typeof useOutageDevice>['data']>['devices'][number];
    range: OutageRange;
    showReboots: boolean;
    phone: boolean;
    onShowOnMap: (deviceId: number, name: string, maps: { id: number; name: string }[], at: { x: number; y: number }) => void;
}) {
    const from = Date.parse(data.from);
    const to = Date.parse(data.to);
    const axisRef = useRef<HTMLDivElement>(null);
    const width = useWidth(axisRef, [data.range]);
    const scale = useScale(data.from, data.to);
    const ticks = useTicks(eventRangeFor(data.range), scale.from, scale.to, width);
    const [hover, setHover] = useState<Hover | null>(null);
    const name = displayName(d);
    const type = DEVICE_TYPE_OPTIONS.find((o) => o.value === (d.device_type ?? 'unknown'))?.label ?? 'Unknown';

    const items = [
        ...d.outages.map((o) => ({ t: Date.parse(o.started_at), key: `o${o.id}`, outage: o, reboot: null })),
        ...(showReboots ? d.reboots.map((r) => ({ t: Date.parse(r.at), key: `r${r.at}${r.estimated}`, outage: null, reboot: r })) : []),
    ].sort((a, b) => b.t - a.t);

    const onHover = (o: MapAvailabilityOutage | null, e: MouseEvent) => setHover(o ? { kind: 'outage', outage: o, name, x: e.clientX, y: e.clientY } : null);
    const onReboot = (r: MapAvailabilityReboot | null, e: MouseEvent) => setHover(r ? { kind: 'reboot', reboot: r, name, x: e.clientX, y: e.clientY } : null);
    const btn = 'flex-1 rounded-full px-3 py-2 text-xs font-medium text-white/80 ring-1 ring-white/15 hover:bg-white/[0.06] hover:text-white';

    return (
        <div className="flex flex-col gap-3.5">
            <p className="text-xs text-white/45">
                <span className="font-mono">{d.mgmt_ip ?? 'no address'}</span> · {type}
                {d.maps.length > 0 && ` · ${d.maps.map((m) => m.name).join(', ')}`}
            </p>
            <div className="grid grid-cols-2 gap-2">
                <div className="rounded-xl bg-white/[0.03] px-3 py-2 ring-1 ring-white/[0.06]">
                    <p className="text-[10px] uppercase tracking-wider text-white/45">Uptime</p>
                    <p className={`text-lg font-semibold tabular-nums ${uptimeTone(d.uptime_pct)}`}>{uptimeText(d)}</p>
                    <p className="text-[11px] text-white/45">{rangeWords(range)}</p>
                </div>
                <div className="rounded-xl bg-white/[0.03] px-3 py-2 ring-1 ring-white/[0.06]">
                    <p className="text-[10px] uppercase tracking-wider text-white/45">Outages</p>
                    <p className="text-lg font-semibold tabular-nums text-white">{d.outage_count}</p>
                    <p className="text-[11px] text-white/45">{d.down_s > 0 ? `${fmtDuration(d.down_s)} down` : 'under a minute down'}{d.down_now ? ' · down now' : ''}
                        {d.paused ? ` · paused${pausedSince(d.paused_at) ? ` since ${pausedSince(d.paused_at)}` : ''}` : ''}
                    </p>
                </div>
            </div>
            <div>
                <button type="button" onClick={() => openEvents(d.id, range)} aria-label={`${name}'s strip. Open its events`} className="relative block w-full">
                    <UptimeStrip device={asStripDevice(d)} from={from} to={to} buckets={data.bucket_count} height={20} onHover={phone ? undefined : onHover} />
                    {showReboots && d.reboots.length > 0 && <RebootLane device={asStripDevice(d)} from={from} to={to} onHover={phone ? undefined : onReboot} />}
                </button>
                <div ref={axisRef}>
                    <Axis list={ticks} pct={scale.pct} />
                </div>
            </div>
            {d.parent && (
                <p className="text-xs text-white/55">
                    Parent:{' '}
                    <button type="button" onClick={() => openDevicePage(d.parent!.id)} className="text-white/80 hover:text-white hover:underline">
                        {d.parent.name}
                    </button>
                    {d.parent_count > 0 ? <span className="text-amber-200/85"> · down too for {d.parent_count} of these outages</span> : ' · up through these outages'}
                </p>
            )}
            <div>
                <p className="mb-1 text-[11px] uppercase tracking-wider text-white/45">{showReboots ? 'Its outages and reboots' : 'Its outages'}</p>
                {items.length === 0 ? (
                    <p className="text-xs text-white/45">None in the {rangeWords(range)}.</p>
                ) : (
                    <ul className="divide-y divide-white/[0.06]">
                        {items.map((it) =>
                            it.outage ? (
                                <li key={it.key} className="flex items-center gap-2.5 py-2 text-xs">
                                    <span aria-hidden className={`h-2.5 w-2.5 shrink-0 rounded-[2px] ${it.outage.parent ? 'bg-amber-400' : 'bg-rose-500'}`} />
                                    <span className="flex-1 text-white/80">
                                        {fmtStamp(Date.parse(it.outage.started_at))}
                                        {it.outage.until_paused ? ' · until paused' : it.outage.ended_at ? ` – ${fmtStamp(Date.parse(it.outage.ended_at))}` : ' · still down'}
                                    </span>
                                    <span className="shrink-0 text-right text-white/55">
                                        {fmtSpan(it.outage.duration_s)}
                                        {it.outage.parent ? ' · parent down' : ''}
                                        {it.outage.cause && it.outage.cause !== 'unreachable' ? ` · ${it.outage.cause}` : ''}
                                    </span>
                                </li>
                            ) : it.reboot ? (
                                <li key={it.key} className="flex items-start gap-2.5 py-2 text-xs">
                                    <RebootDot estimated={it.reboot.estimated} className="mt-1 shrink-0" />
                                    <span className="flex-1">
                                        <span className="block text-white/80">{it.reboot.estimated ? `About ${fmtStamp(it.t)} last booted` : `${fmtStamp(it.t)} rebooted`}</span>
                                        <span className={`block text-[11px] ${!it.reboot.estimated && it.reboot.hint === 'silent' ? 'text-amber-200/90' : 'text-white/45'}`}>
                                            {it.reboot.estimated ? 'Worked out from its uptime' : REBOOT_HINTS[it.reboot.hint]}
                                        </span>
                                    </span>
                                </li>
                            ) : null,
                        )}
                    </ul>
                )}
                {d.outage_count > d.outages.length && <p className="mt-1 text-[11px] text-white/40">The newest {d.outages.length} of {d.outage_count}; its Events tab has them all.</p>}
            </div>
            <div className="mt-1 flex gap-2">
                {d.maps.length > 0 && (
                    <button type="button" className={btn} onClick={(e) => onShowOnMap(d.id, name, d.maps, { x: e.clientX, y: e.clientY })}>
                        Show on map
                    </button>
                )}
                <button type="button" className={btn} onClick={() => openEvents(d.id, range)}>
                    Events tab
                </button>
                <button type="button" className={btn} onClick={() => openDevicePage(d.id)}>
                    Device page
                </button>
            </div>
            {hover && <HoverTip hover={hover} />}
        </div>
    );
}
