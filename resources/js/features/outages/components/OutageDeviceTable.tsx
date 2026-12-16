import { useRef, useState, type MouseEvent } from 'react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { displayName } from '../../../lib/deviceName';
import { Axis, useScale, useTicks, useWidth } from '../../device-page/components/eventsChart';
import { fmtDuration, fmtStamp } from '../../device-page/lib/format';
import { HoverTip, type Hover } from '../../maps/components/MapAvailabilityView';
import { RebootLane, UptimeStrip } from '../../maps/components/UptimeStrip';
import { fmtUptime, uptimeTone } from '../../maps/lib/availabilityList';
import type { MapAvailabilityDevice, MapAvailabilityOutage, MapAvailabilityReboot } from '../../maps/api/mapAvailability';
import type { DeviceSort, OutageDeviceRow, OutageDevices, SortDir } from '../api/outageInsights';
import { eventRangeFor, openEvents } from './OutageLanes';
import { SortButton } from './OutageListBar';
import { fmtSpan } from './OutageTiles';

/** The strip component reads a map report row; a By device row is one, minus the map fields. */
export const asStripDevice = (d: OutageDeviceRow): MapAvailabilityDevice => ({ ...d, map_id: 0, branch_map_id: 0 });

/** "Flapping", as By device and the device panel mark it. */
export function FlapBadge() {
    return <span className="shrink-0 rounded-full px-1.5 text-[10px] font-medium text-amber-300 ring-1 ring-amber-400/35">flapping</span>;
}

const FIRST: Record<DeviceSort, SortDir> = { outages: 'desc', downtime: 'desc', longest: 'desc', last: 'desc', uptime: 'asc', name: 'asc' };

/**
 * By device: one row per device with outages in the view, most outages first (or any column):
 * its outages here, downtime, longest, when it last went down, uptime, and its strip for the range
 * (the map report's strip: down, parent down, maintenance; reboots on its top edge). Flapping ones
 * are marked. A row opens the device panel. A phone gets cards.
 */
export function OutageDeviceTable({
    data,
    rows,
    sort,
    dir,
    onSort,
    showReboots,
    phone,
    onOpen,
}: {
    data: OutageDevices;
    rows: OutageDeviceRow[];
    sort: DeviceSort;
    dir: SortDir;
    onSort: (s: DeviceSort, d: SortDir) => void;
    showReboots: boolean;
    phone: boolean;
    onOpen: (d: OutageDeviceRow) => void;
}) {
    const from = Date.parse(data.from);
    const to = Date.parse(data.to);
    const axisRef = useRef<HTMLTableCellElement>(null);
    const width = useWidth(axisRef, [data.range, phone]);
    const scale = useScale(data.from, data.to);
    const ticks = useTicks(eventRangeFor(data.range), scale.from, scale.to, width);
    const [hover, setHover] = useState<Hover | null>(null);
    const onHover = (d: OutageDeviceRow) => (o: MapAvailabilityOutage | null, e: MouseEvent) =>
        setHover(o ? { kind: 'outage', outage: o, name: displayName(d), x: e.clientX, y: e.clientY } : null);
    const onReboot = (d: OutageDeviceRow) => (r: MapAvailabilityReboot | null, e: MouseEvent) =>
        setHover(r ? { kind: 'reboot', reboot: r, name: displayName(d), x: e.clientX, y: e.clientY } : null);

    const strip = (d: OutageDeviceRow, height = 16) => (
        <span className="relative block">
            <UptimeStrip device={asStripDevice(d)} from={from} to={to} buckets={data.bucket_count} height={height} onHover={phone ? undefined : onHover(d)} />
            {showReboots && d.reboots.length > 0 && <RebootLane device={asStripDevice(d)} from={from} to={to} onHover={phone ? undefined : onReboot(d)} />}
        </span>
    );

    if (rows.length === 0) return <Empty />;

    if (phone) {
        return (
            <div className="flex flex-col gap-2">
                {rows.map((d) => (
                    <button key={d.id} type="button" onClick={() => onOpen(d)} className="rounded-2xl bg-white/[0.02] p-3 text-left ring-1 ring-white/[0.06]">
                        <span className="flex items-center justify-between gap-2">
                            <span className="flex min-w-0 items-center gap-1.5 text-sm font-medium text-white/90">
                                {d.down_now && <span aria-label="Down now" className="h-2 w-2 shrink-0 rounded-full bg-rose-500" />}
                                <span className="truncate">{displayName(d)}</span>
                                {d.flapping && <FlapBadge />}
                            </span>
                            <span className={`shrink-0 text-sm tabular-nums ${uptimeTone(d.uptime_pct)}`}>{fmtUptime(d.uptime_pct)}</span>
                        </span>
                        <span className="mb-2 mt-0.5 block text-xs text-white/50">
                            {d.view_outages} outage{d.view_outages === 1 ? '' : 's'} · {d.down_s > 0 ? `${fmtDuration(d.down_s)} down` : 'under a minute down'} · last {fmtStamp(Date.parse(d.last_started_at))}
                        </span>
                        {strip(d, 14)}
                    </button>
                ))}
            </div>
        );
    }

    const th = 'border-b border-white/[0.06] px-3 py-2.5 font-medium';
    const sortProps = { sort, dir, onSort };
    return (
        <div className="overflow-x-auto rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
            <table className="w-full min-w-[980px] table-fixed border-separate border-spacing-0 text-xs">
                <thead>
                    <tr className="text-left text-[10px] uppercase tracking-wider text-white/45">
                        <th scope="col" className={`${th} w-[15rem] pl-4`}>
                            <SortButton id="name" label="Device" firstDir={FIRST.name} {...sortProps} />
                        </th>
                        <th scope="col" className={`${th} w-[5.5rem] text-right`}>
                            <SortButton id="outages" label="Outages" firstDir={FIRST.outages} align="right" {...sortProps} />
                        </th>
                        <th scope="col" className={`${th} w-[6rem] text-right`}>
                            <SortButton id="downtime" label="Downtime" firstDir={FIRST.downtime} align="right" {...sortProps} />
                        </th>
                        <th scope="col" className={`${th} w-[6rem] text-right`}>
                            <SortButton id="longest" label="Longest" firstDir={FIRST.longest} align="right" {...sortProps} />
                        </th>
                        <th scope="col" className={`${th} w-[9.5rem]`}>
                            <SortButton id="last" label="Last down" firstDir={FIRST.last} {...sortProps} />
                        </th>
                        <th scope="col" className={`${th} w-[5.5rem] text-right`}>
                            <SortButton id="uptime" label="Uptime" firstDir={FIRST.uptime} align="right" {...sortProps} />
                        </th>
                        <th scope="col" ref={axisRef} className="border-b border-white/[0.06] px-3 py-1.5 font-normal normal-case tracking-normal">
                            <Axis list={ticks} pct={scale.pct} />
                        </th>
                        <th scope="col" className={`${th} w-[10rem] pr-4`}>
                            Maps
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((d) => {
                        const maps = d.maps.map((m) => m.name).join(', ');
                        return (
                            <tr
                                key={d.id}
                                tabIndex={0}
                                onClick={() => onOpen(d)}
                                onKeyDown={(e) => {
                                    if (e.key !== 'Enter' && e.key !== ' ') return;
                                    e.preventDefault();
                                    onOpen(d);
                                }}
                                title={`Open ${displayName(d)}`}
                                className="cursor-pointer outline-none hover:bg-white/[0.03] focus-visible:bg-white/[0.05] focus-visible:ring-1 focus-visible:ring-inset focus-visible:ring-emerald-400/50"
                            >
                                <td className="border-b border-white/[0.04] py-2 pl-4 pr-3">
                                    <span className="flex min-w-0 items-center gap-2">
                                        <DeviceTypeBadge type={d.device_type ?? 'unknown'} className="h-6 w-7 shrink-0" />
                                        <span className="min-w-0">
                                            <span className="flex items-center gap-1.5 text-[13px] text-white/85">
                                                {d.down_now && <span aria-label="Down now" className="h-2 w-2 shrink-0 rounded-full bg-rose-500" />}
                                                <span className="truncate">{displayName(d)}</span>
                                                {d.flapping && <FlapBadge />}
                                            </span>
                                            <span className="block truncate font-mono text-[10px] text-white/40">{d.mgmt_ip ?? 'no address'}</span>
                                        </span>
                                    </span>
                                </td>
                                <td className="border-b border-white/[0.04] px-3 py-2 text-right text-[13px] font-semibold tabular-nums text-white/85">{d.view_outages}</td>
                                <td className="border-b border-white/[0.04] px-3 py-2 text-right tabular-nums text-white/65">{d.down_s > 0 ? fmtDuration(d.down_s) : '-'}</td>
                                <td className="border-b border-white/[0.04] px-3 py-2 text-right tabular-nums text-white/65">{fmtSpan(d.longest_s)}</td>
                                <td className={`border-b border-white/[0.04] px-3 py-2 tabular-nums ${d.down_now ? 'text-rose-300' : 'text-white/65'}`}>
                                    {fmtStamp(Date.parse(d.last_started_at))}
                                    {d.down_now && ' · down now'}
                                </td>
                                <td className={`border-b border-white/[0.04] px-3 py-2 text-right font-medium tabular-nums ${uptimeTone(d.uptime_pct)}`}>{fmtUptime(d.uptime_pct)}</td>
                                {/* The strip opens the device's events (its hover card says so); the rest of the row, the panel. */}
                                <td
                                    className="border-b border-white/[0.04] px-3 py-2"
                                    onClick={(e) => {
                                        e.stopPropagation();
                                        openEvents(d.id, data.range);
                                    }}
                                >
                                    {strip(d)}
                                </td>
                                <td className="truncate border-b border-white/[0.04] py-2 pl-3 pr-4 text-white/55" title={maps || undefined}>
                                    {maps || '–'}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
            {hover && <HoverTip hover={hover} />}
        </div>
    );
}

function Empty() {
    return <p className="rounded-2xl bg-white/[0.02] py-12 text-center text-sm text-white/45 ring-1 ring-white/[0.06]">No devices had outages that match.</p>;
}
