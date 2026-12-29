import { useState, type ReactNode } from 'react';
import { CheckCircle, Warning } from '@phosphor-icons/react';
import { relativeTime } from '../../../lib/relativeTime';
import { pushToast } from '../../../lib/toast';
import { useIsAdmin } from '../../auth/api/auth';
import { useDeviceUnits, useForgetUnit, type DeviceUnit, type DeviceUnits, type UnitCable } from '../api/units';
import { fmtDuration } from '../lib/format';
import { openDevicePage } from '../lib/location';
import { Card, Detail, Empty, actionBtn } from './ui';
import type { Device } from '../../../types';

const banner = {
    ok: 'bg-emerald-500/[0.07] text-emerald-200 ring-emerald-400/25',
    warning: 'bg-amber-500/[0.07] text-amber-200 ring-amber-400/25',
    critical: 'bg-rose-500/[0.08] text-rose-200 ring-rose-400/30',
};
const th = 'px-3 py-2 text-left text-[10px] font-medium uppercase tracking-[0.16em] text-white/30';
const td = 'px-3 py-2.5 align-top text-sm text-white/75';
const linkBtn = 'text-left font-mono text-white/85 underline decoration-white/20 underline-offset-2 hover:text-white hover:decoration-white/60';

/** The boxes behind a device that is several: a firewall pair, or switch chassis run as one. */
export function UnitsTab({ device }: { device: Device }) {
    const { data, isError } = useDeviceUnits(device.id);
    if (isError) return <Empty>Couldn't load the units.</Empty>;
    if (data === undefined) return <Empty>Loading units...</Empty>;
    if (data === null) return <Empty>This device is one unit.</Empty>;
    const Icon = data.status.level === 'ok' ? CheckCircle : Warning;

    return (
        <div className="space-y-4">
            <div className={`flex items-start gap-3 rounded-2xl px-4 py-3 ring-1 ${banner[data.status.level]}`}>
                <Icon weight="fill" className="mt-0.5 h-5 w-5 shrink-0" />
                <div>
                    <p className="text-sm font-semibold">{data.status.title}</p>
                    <p className="text-sm text-white/65">{data.status.text}</p>
                </div>
            </div>
            <div className="grid gap-4 md:grid-cols-2">
                {data.units.map((u) => (
                    <UnitCard key={u.id} deviceId={device.id} unit={u} kind={data.kind} />
                ))}
            </div>
            {data.kind === 'ha' ? <Cables data={data} /> : <IfOneFails data={data} deviceId={device.id} />}
            <p className="px-1 text-xs text-white/40">
                {data.failover ? `Last failover: ${data.failover.from} to ${data.failover.to}, ${relativeTime(data.failover.at)}.` : 'No failovers recorded.'}
                {data.read_at && ` Units read ${relativeTime(data.read_at)}.`}
            </p>
        </div>
    );
}

function UnitCard({ deviceId, unit, kind }: { deviceId: number; unit: DeviceUnit; kind: DeviceUnits['kind'] }) {
    const isAdmin = useIsAdmin();
    const forget = useForgetUnit(deviceId);
    const [asking, setAsking] = useState(false);
    const down = unit.down_since !== null;
    const tone = down ? 'text-rose-300 ring-rose-400/30' : unit.ready ? 'text-emerald-300 ring-emerald-400/30' : 'text-amber-300 ring-amber-400/30';
    // HP calls the active chassis the commander.
    const role = unit.role === 'active' && kind === 'chassis' ? 'Commander' : unit.role ? unit.role[0].toUpperCase() + unit.role.slice(1) : null;

    return (
        <Card>
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <p className="text-sm font-semibold text-white">{unit.name}</p>
                {role && <span className="rounded px-1.5 py-0.5 text-[10px] text-white/60 ring-1 ring-white/10">{role}</span>}
                <span className={`ml-auto rounded px-1.5 py-0.5 text-[10px] ring-1 ${tone}`}>{unit.text}</span>
            </div>
            <div className="grid grid-cols-2 gap-3">
                {unit.synced !== null && <Detail label="Settings" value={unit.synced ? 'In sync' : 'Out of sync'} />}
                {unit.model && <Detail label="Model" value={unit.model} />}
                {unit.uptime_seconds !== null && <Detail label="Uptime" value={fmtDuration(unit.uptime_seconds)} mono />}
                {down && unit.seen_at && <Detail label="Last seen" value={relativeTime(unit.seen_at)} />}
                {unit.serial && <Detail label="Serial" value={unit.serial} mono title={unit.serial} />}
                {unit.trunks.map((t) => (
                    <Detail
                        key={t.id}
                        label="Plugged into"
                        title={`${t.name} on ${t.device_name ?? ''}`}
                        value={
                            <button type="button" className={linkBtn} onClick={() => openDevicePage(t.device_id, t.id)}>
                                {t.name}, {t.up} of {t.total} up
                            </button>
                        }
                    />
                ))}
            </div>
            {isAdmin && unit.state === 'missing' && (
                <div className="mt-3 flex flex-wrap items-center gap-2 border-t border-white/[0.06] pt-3 text-xs text-white/50">
                    <span className="flex-1">{asking ? `Remove ${unit.name} from My Mate? It comes back if the device lists it again.` : 'Taken out or replaced?'}</span>
                    {asking && (
                        <button type="button" className={actionBtn} onClick={() => setAsking(false)}>
                            Cancel
                        </button>
                    )}
                    <button
                        type="button"
                        className={actionBtn}
                        disabled={forget.isPending}
                        onClick={() => (asking ? forget.mutate(unit.id, { onError: () => pushToast({ title: "Couldn't remove the unit", tone: 'down' }) }) : setAsking(true))}
                    >
                        {asking ? 'Remove' : 'Remove unit'}
                    </button>
                </div>
            )}
        </Card>
    );
}

function Table({ title, head, children }: { title: string; head: ReactNode[]; children: ReactNode }) {
    return (
        <Card title={title}>
            <div className="-mx-1 overflow-x-auto">
                <table className="w-full min-w-[34rem] border-collapse">
                    <thead>
                        <tr>
                            {head.map((h, i) => (
                                <th key={i} scope="col" className={th}>
                                    {h}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-white/[0.05]">{children}</tbody>
                </table>
            </div>
        </Card>
    );
}

const cableState: Record<UnitCable['units'][number]['state'], { label: string; tone: string }> = {
    up: { label: 'Up', tone: 'text-emerald-300' },
    down: { label: 'Down', tone: 'text-rose-300' },
    unused: { label: 'Never connected', tone: 'text-white/40' },
    unknown: { label: 'Unknown', tone: 'text-white/40' },
};

function Cables({ data }: { data: DeviceUnits }) {
    if (data.cables.length === 0) {
        return <Empty>The ports of each unit can't be read. That needs SNMP v1 or v2c, and the community has to be allowed to ask for a single unit.</Empty>;
    }
    return (
        <Table title="Cables per unit" head={['Port', ...data.units.map((u) => u.name)]}>
            {data.cables.map((c) => (
                <tr key={c.port}>
                    <th scope="row" className={`${td} text-left font-normal`}>
                        <span className="font-mono text-white/90">{c.port}</span>
                        {(c.label || c.to) && <span className="block text-xs text-white/40">{[c.label, c.to].filter(Boolean).join(' · ')}</span>}
                    </th>
                    {data.units.map((u) => {
                        const cell = c.units.find((x) => x.unit_id === u.id);
                        const s = cableState[cell?.state ?? 'unknown'];
                        return (
                            <td key={u.id} className={td}>
                                <span className={s.tone}>{s.label}</span>
                                {cell?.far && (
                                    <span className="block text-xs text-white/40">
                                        <button type="button" className={linkBtn} onClick={() => openDevicePage(cell.far!.device_id, cell.far!.port_id)}>
                                            {cell.far.port}
                                        </button>{' '}
                                        on {cell.far.device_name}
                                    </span>
                                )}
                            </td>
                        );
                    })}
                </tr>
            ))}
        </Table>
    );
}

function IfOneFails({ data, deviceId }: { data: DeviceUnits; deviceId: number }) {
    const chassis = data.chassis;
    if (chassis === null) return null;
    const of = (id: number) => chassis.units.find((u) => u.unit_id === id)!;
    const rows: [string, (id: number) => ReactNode][] = [
        ['Trunks with a port up here', (id) => `${of(id).here} of ${chassis.trunks}`],
        ['Keep running if this chassis fails', (id) => of(id).keep],
        [
            'Go down if this chassis fails',
            (id) =>
                of(id).lost.length === 0 ? (
                    'None'
                ) : (
                    <ul className="space-y-1">
                        {of(id).lost.map((t) => (
                            <li key={t.id}>
                                <button type="button" className={`${linkBtn} text-amber-200`} onClick={() => openDevicePage(deviceId, t.id)}>
                                    {t.name}
                                </button>
                                <span className="text-xs text-white/40">
                                    , only on {t.ports.join(', ')}
                                    {t.description && ` · ${t.description}`}
                                </span>
                            </li>
                        ))}
                    </ul>
                ),
        ],
        [
            'Chassis link',
            (id) => (
                <span className="flex flex-wrap gap-x-2 font-mono text-xs">
                    {of(id).link_ports.map((p) => (
                        <span key={p.name} className={p.up ? '' : 'text-rose-300'}>
                            {p.name}
                            {!p.up && ' down'}
                        </span>
                    ))}
                </span>
            ),
        ],
    ];

    return (
        <Table title="If one fails" head={['', ...data.units.map((u) => u.name)]}>
            {rows.map(([label, cell]) => (
                <tr key={label}>
                    <th scope="row" className={`${td} text-left font-normal text-white/55`}>
                        {label}
                    </th>
                    {data.units.map((u) => (
                        <td key={u.id} className={td}>
                            {cell(u.id)}
                        </td>
                    ))}
                </tr>
            ))}
        </Table>
    );
}
