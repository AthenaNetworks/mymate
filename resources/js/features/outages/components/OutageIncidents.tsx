import { useState } from 'react';
import { CaretDown, CaretRight } from '@phosphor-icons/react';
import { displayName } from '../../../lib/deviceName';
import { fmtStamp } from '../../device-page/lib/format';
import type { OutageIncident, OutageIncidentMember } from '../api/outageInsights';
import { fmtSpan } from './OutageTiles';

const memberName = (m: OutageIncidentMember) => (m.name !== null ? displayName({ name: m.name, alias: m.alias }) : `device ${m.device_id}`);
export const incidentName = (i: OutageIncident) => (i.device.name !== null ? displayName({ name: i.device.name, alias: i.device.alias }) : `device ${i.device.id}`);

/** "12 devices under it went down with it", "flapping: 7 outages", "on its own". */
function what(i: OutageIncident): string {
    if (i.kind === 'flapping') return `flapping: ${i.outages} outages, folded into one row`;
    if (i.kind === 'single') return 'on its own';
    const under = i.devices - 1;
    return `${under} device${under === 1 ? '' : 's'} under it went down with it`;
}

/**
 * Incidents: a device going down and everything under it (whose parent chain leads to it) that
 * went down while it was down, as one row headed by that device; a flapping device's lone outages
 * folded into one row. Ongoing first, then newest. Open a row
 * for its devices (or a flapping device's outages); a name opens the device panel.
 */
export function OutageIncidents({
    incidents,
    phone,
    onDevice,
    onShowOnMap,
}: {
    incidents: OutageIncident[];
    phone: boolean;
    onDevice: (deviceId: number) => void;
    onShowOnMap: (i: OutageIncident, at: { x: number; y: number }) => void;
}) {
    const [open, setOpen] = useState<Set<string>>(new Set());
    const toggle = (key: string) =>
        setOpen((s) => {
            const n = new Set(s);
            if (n.has(key)) n.delete(key);
            else n.add(key);
            return n;
        });

    if (incidents.length === 0) return <p className="rounded-2xl bg-white/[0.02] py-12 text-center text-sm text-white/45 ring-1 ring-white/[0.06]">No incidents match.</p>;

    const cols = phone ? '' : 'grid grid-cols-[1.5rem_minmax(0,2.4fr)_minmax(0,1fr)_minmax(0,0.8fr)_minmax(0,0.8fr)_7rem] items-center gap-x-3';
    return (
        <div className="overflow-hidden rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]">
            {!phone && (
                <div className={`${cols} border-b border-white/[0.06] bg-white/[0.03] px-3 py-2.5 text-[11px] font-medium uppercase tracking-wide text-white/40`}>
                    <span />
                    <span>Incident (first device down)</span>
                    <span>Devices</span>
                    <span>Duration</span>
                    <span>State</span>
                    <span />
                </div>
            )}
            {incidents.map((i) => {
                const isOpen = open.has(i.key);
                const canOpen = i.members.length > 0;
                const name = incidentName(i);
                const state = (
                    <span className={`flex items-center gap-1.5 ${i.ongoing ? 'text-rose-300' : 'text-white/60'}`}>
                        <span aria-hidden className={`h-2 w-2 rounded-full ${i.ongoing ? 'bg-rose-500' : 'bg-white/30'}`} />
                        {i.ongoing ? 'Ongoing' : 'Resolved'}
                    </span>
                );
                const toggleBtn = canOpen ? (
                    <button type="button" onClick={() => toggle(i.key)} aria-expanded={isOpen} aria-label={`${isOpen ? 'Close' : 'Open'} ${name}'s incident`} className="grid h-6 w-6 place-items-center rounded text-white/45 hover:text-white/85">
                        {isOpen ? <CaretDown className="h-3.5 w-3.5" /> : <CaretRight className="h-3.5 w-3.5" />}
                    </button>
                ) : (
                    <span />
                );
                const title = (
                    <span className="min-w-0">
                        <button type="button" onClick={() => onDevice(i.device.id)} title={`Open ${name}`} className="max-w-full truncate text-left text-[13px] font-medium text-white/90 hover:text-white hover:underline">
                            {name}
                            {i.maps.length > 0 && <span className="font-normal text-white/45"> · {i.maps[0].name}</span>}
                        </button>
                        <span className="block truncate text-[11px] text-white/45">
                            {fmtStamp(Date.parse(i.started_at))} · {what(i)}
                        </span>
                    </span>
                );
                const devices = i.kind === 'cascade' ? `${i.devices} (${i.devices - 1} parent down)` : i.kind === 'flapping' ? `1 · ${i.outages} outages` : '1';
                return (
                    <div key={i.key} className="border-b border-white/[0.04] last:border-b-0">
                        {phone ? (
                            <div className="flex items-start gap-2 px-3 py-3 text-xs">
                                {toggleBtn}
                                <div className="min-w-0 flex-1">
                                    {title}
                                    <span className="mt-1 flex items-center gap-3 text-white/60">
                                        {state}
                                        <span>{fmtSpan(i.duration_s)}</span>
                                        {i.kind === 'cascade' && <span>+{i.devices - 1} under it</span>}
                                    </span>
                                </div>
                            </div>
                        ) : (
                            <div className={`${cols} px-3 py-2.5 text-xs`}>
                                {toggleBtn}
                                {title}
                                <span className="text-white/70">{devices}</span>
                                <span className="tabular-nums text-white/70">
                                    {fmtSpan(i.duration_s)}
                                    {i.ongoing ? ' so far' : ''}
                                </span>
                                {state}
                                <button type="button" onClick={(e) => onShowOnMap(i, { x: e.clientX, y: e.clientY })} className="justify-self-end text-[11px] text-white/50 hover:text-white/85 hover:underline">
                                    {i.maps.length > 0 ? 'Show on map' : 'Open device'}
                                </button>
                            </div>
                        )}
                        {isOpen && (
                            <ul className="bg-white/[0.015] pb-1.5">
                                {i.members.map((m) => (
                                    <li key={m.outage_id} className={`${cols} px-3 py-1.5 text-xs ${phone ? 'flex justify-between gap-3 pl-11' : ''}`}>
                                        {!phone && <span />}
                                        <span className={`flex min-w-0 items-center gap-2 ${phone ? '' : 'pl-1'}`}>
                                            <span aria-hidden className={`h-1.5 w-1.5 shrink-0 rounded-full ${i.kind === 'cascade' ? 'bg-amber-400' : m.ended_at ? 'bg-white/30' : 'bg-rose-500'}`} />
                                            <button type="button" onClick={() => onDevice(m.device_id)} className="truncate text-left text-white/75 hover:text-white hover:underline">
                                                {i.kind === 'flapping' ? fmtStamp(Date.parse(m.started_at)) : memberName(m)}
                                            </button>
                                        </span>
                                        {!phone && <span className="text-white/45">{i.kind === 'cascade' ? `down ${fmtStamp(Date.parse(m.started_at))}` : m.ended_at ? '' : 'still down'}</span>}
                                        <span className="tabular-nums text-white/60">
                                            {fmtSpan(m.duration_s)}
                                            {m.ended_at ? '' : ' so far'}
                                        </span>
                                        {!phone && (
                                            <>
                                                <span />
                                                <span />
                                            </>
                                        )}
                                    </li>
                                ))}
                                {i.more_members > 0 && <li className="px-3 py-1.5 pl-11 text-[11px] text-white/40">and {i.more_members} more</li>}
                            </ul>
                        )}
                    </div>
                );
            })}
        </div>
    );
}
