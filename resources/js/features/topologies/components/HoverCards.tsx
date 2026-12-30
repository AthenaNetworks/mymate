import { useEffect, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { StatusDot } from '../../../components/StatusDot';
import { formatMbps, formatRate } from '../../../lib/formatRate';
import { pausedSince } from '../../../lib/paused';
import { relativeTime } from '../../../lib/relativeTime';
import { fmtDuration } from '../../device-page/lib/format';
import { usePortMacs, type CheckedDevice, type PortInfo } from '../api/topologies';
import { extraLinks, extraText, foundText, nodeName, placesText, portText, recordedLinks, recordedParent, trunkText, type TreeNode } from '../lib/tree';
import { CardMacs } from './PortMacs';
import { ResultPill, ResultPills } from './ResultPill';

const GAP = 10;
const MARGIN = 8;
/** A folded run lists this many of its devices. */
const LIST_MAX = 12;

/** What the card is beside, and how far right it may reach, which keeps it off the side panel. */
interface Place {
    at: DOMRect;
    limit: number;
}

/**
 * A card beside something on the diagram: to its right, or its left when there's no room. The
 * pointer goes through it, so it never gets in the way of what's under it.
 */
function Card({ at, limit, wide = false, children }: Place & { wide?: boolean; children: ReactNode }) {
    const ref = useRef<HTMLDivElement>(null);
    const [pos, setPos] = useState<{ x: number; y: number } | null>(null);
    useLayoutEffect(() => {
        const box = ref.current!.getBoundingClientRect();
        const right = at.right + GAP;
        const left = at.left - GAP - box.width;
        const fits = (max: number) => right + box.width + MARGIN <= max;
        const x = fits(limit) || (left < MARGIN && fits(window.innerWidth)) ? right : left;
        const next = { x: Math.max(MARGIN, x), y: Math.max(MARGIN, Math.min(at.top - 10, window.innerHeight - box.height - MARGIN)) };
        setPos((p) => (p && p.x === next.x && p.y === next.y ? p : next));
    }, [at, limit, children]);
    return createPortal(
        <div
            ref={ref}
            role="tooltip"
            style={{ left: pos?.x ?? 0, top: pos?.y ?? 0, visibility: pos ? 'visible' : 'hidden' }}
            className={`pointer-events-none fixed z-40 flex max-w-[calc(100vw-16px)] flex-col gap-2 rounded-2xl bg-surface-2 px-3.5 py-3 text-[13px] leading-[18px] text-white/85 shadow-[0_18px_44px_-10px_rgba(0,0,0,0.9)] ring-1 ring-white/15 ${wide ? 'w-[360px]' : 'w-[320px]'}`}
        >
            {children}
        </div>,
        document.body,
    );
}

/** The rest of a port's devices, once the pointer has stayed a moment: sweeping across a diagram asks for nothing. */
function useCardMacs(d: CheckedDevice | null) {
    const id = d?.id ?? null;
    const [settled, setSettled] = useState<number | null>(null);
    useEffect(() => {
        const t = window.setTimeout(() => setSettled(id), 200);
        return () => window.clearTimeout(t);
    }, [id]);
    const { data, isError } = usePortMacs(d, settled === id);
    return d !== null && d.port_macs > 0 ? <><Line /><CardMacs device={d} rows={data?.rows} failed={isError} /></> : null;
}

function Row({ name, children }: { name: string; children: ReactNode }) {
    return (
        <div className="flex gap-2.5">
            <span className="w-[76px] shrink-0 text-white/55">{name}</span>
            <span className="min-w-0 break-words text-white/90">{children}</span>
        </div>
    );
}

function OwnMac({ device: d }: { device: CheckedDevice }) {
    if (d.macs.length === 0) return null;
    return <Row name={d.macs.length > 1 ? 'MACs' : 'MAC'}><span className="font-mono text-xs">{d.macs.map((m) => <span key={m} className="block">{m}</span>)}</span></Row>;
}

function Extra({ device: d }: { device: CheckedDevice }) {
    if (extraLinks(d).length === 0) return null;
    return (
        <div className="flex gap-2.5">
            <span className="w-[76px] shrink-0 text-amber-300">Extra link</span>
            <span className="min-w-0 break-words text-white/90">{extraText(d)}, to {d.found?.device.name}. Probably left over.</span>
        </div>
    );
}

const Line = () => <div className="h-px bg-white/10" />;
const known = (...parts: (string | null | false | undefined)[]) => parts.filter(Boolean).join(', ');

function statusText(d: CheckedDevice): string {
    if (d.paused) {
        const since = pausedSince(d.facts.paused_at);
        return `Paused${since ? ` since ${since}` : ''}, last seen ${d.status}`;
    }
    const since = d.facts.last_change ? ` for ${relativeTime(d.facts.last_change).replace(' ago', '')}` : '';
    return d.status === 'up' ? `Up${since}` : d.status === 'down' ? `Down${since}` : 'Status unknown';
}

/** Why it got its result, in a line. */
function why(d: CheckedDevice): string | null {
    if (d.reason) return d.reason;
    const first = d.evidence[0]?.title;
    const reads = d.found && d.found.reads > 1 ? `The last ${d.found.reads} reads agree.` : '';
    return first ? `${first}. ${reads}`.trim() : reads || null;
}

function Name({ type, name }: { type: CheckedDevice['device_type']; name: string }) {
    return (
        <div className="flex items-center gap-2">
            <DeviceTypeBadge type={type} className="h-5 w-8" />
            <span className="min-w-0 break-words text-sm font-semibold text-white">{name}</span>
        </div>
    );
}

/** Everything worth knowing about the device under the pointer, readable at any zoom. */
export function DeviceCard({ node, behind, ...place }: { node: TreeNode; behind: number } & Place) {
    const macs = useCardMacs(node.group ? null : node.device);
    if (node.group) return <RunCard node={node} {...place} />;
    const d = node.device;
    const f = d.facts;
    const because = why(d);
    const live = !d.paused;
    const health = live && known(f.cpu_pct !== null && `CPU ${Math.round(f.cpu_pct)}%`, f.mem_used_pct !== null && `memory ${Math.round(f.mem_used_pct)}%`, f.temp_c !== null && `${Math.round(f.temp_c)}°C`);
    const up = f.uptime_seconds !== null ? f.uptime_seconds + (f.uptime_at ? Math.max(0, (Date.now() - Date.parse(f.uptime_at)) / 1000) : 0) : null;
    const model = [f.vendor, f.model].filter(Boolean).join(' ');
    return (
        <Card {...place} wide={macs !== null}>
            <Name type={d.device_type} name={d.name} />
            <div className="flex flex-wrap items-center gap-x-2">
                <StatusDot status={d.status} paused={d.paused} pausedAt={f.paused_at} />
                <span>{statusText(d)}</span>
                <span className="font-mono text-xs text-white">{d.mgmt_ip ?? 'No IP'}</span>
            </div>
            <ResultPills device={d} />
            <OwnMac device={d} />
            <Row name="Parent">{placesText([recordedParent(d)])}</Row>
            <Row name="Link">{placesText(recordedLinks(d))}</Row>
            <Row name="Found">{foundText(d)}</Row>
            <Extra device={d} />
            {because && <Row name="Why">{because}</Row>}
            {macs}
            <Line />
            {live && f.rtt_ms !== null && <Row name="Latency">{known(`${f.rtt_ms < 10 ? f.rtt_ms.toFixed(1) : Math.round(f.rtt_ms)} ms`, f.loss_pct !== null && `${Math.round(f.loss_pct)}% loss`)}</Row>}
            {health && <Row name="Health">{health}</Row>}
            {model && <Row name="Model">{model}</Row>}
            {f.os_version && <Row name="Software">{f.os_version}</Row>}
            {live && d.status !== 'down' && up !== null && <Row name="Uptime">{fmtDuration(up)}</Row>}
            <Row name="Behind it">{behind === 0 ? 'Nothing' : `${behind} ${behind === 1 ? 'device' : 'devices'}`}</Row>
        </Card>
    );
}

/** A folded run ("7 access points"): which devices it stands for. */
function RunCard({ node, ...place }: { node: TreeNode } & Place) {
    const all = node.group!;
    return (
        <Card {...place} wide>
            <Name type={node.device.device_type} name={nodeName(node)} />
            <div><ResultPill device={node.device} /></div>
            <Line />
            <ul className="flex flex-col gap-1">
                {all.slice(0, LIST_MAX).map((d) => (
                    <li key={d.id} className="flex items-center gap-2">
                        <StatusDot status={d.status} paused={d.paused} pausedAt={d.facts.paused_at} />
                        <span className="min-w-0 flex-1 truncate">{d.name}</span>
                        {d.found?.port && <span className="max-w-[90px] shrink-0 truncate font-mono text-[11px] text-white/60">{d.found.port}</span>}
                        <span className="shrink-0 font-mono text-[11px] text-white/75">{d.mgmt_ip ?? 'No IP'}</span>
                    </li>
                ))}
            </ul>
            <p className="text-xs text-white/55">{all.length > LIST_MAX ? `And ${all.length - LIST_MAX} more. ` : ''}Click to show each one.</p>
        </Card>
    );
}

/** A trunk's member ports, the ones that are down in amber. */
function Members({ info }: { info: PortInfo | null }) {
    if (!info?.trunk) return null;
    return (
        <div className="break-words text-xs text-white/65">
            Trunk{trunkText(info) ? `, ${trunkText(info)}` : ''}:{' '}
            {info.trunk.members.map((m, i) => (
                <span key={m.port}>
                    {i > 0 && ', '}
                    <span className={`font-mono ${m.status === 'down' ? 'text-amber-300' : 'text-white/85'}`}>{m.port}{m.status === 'down' ? ' down' : ''}</span>
                </span>
            ))}
        </div>
    );
}

/** One end of a line: the device, its port, and what the port is doing. */
function End({ name, port, info, toward }: { name: string; port: string | null; info: PortInfo | null; toward: string }) {
    const state = info && known(info.status && `Port ${info.status}`, info.speed_mbps !== null && formatMbps(info.speed_mbps));
    return (
        <div className="min-w-0">
            <div className="break-words font-semibold text-white">{name}</div>
            <div className="break-words font-mono text-xs text-white/85">{port ?? 'Port not known'}{info?.description && info.description !== port ? ` (${info.description})` : ''}</div>
            {state && <div className="text-xs text-white/65">{state}</div>}
            <Members info={info} />
            {info && info.status !== 'down' && (info.bps_in !== null || info.bps_out !== null) && (
                <div className="text-xs text-white/65">{formatRate(info.bps_out)} to {toward}, {formatRate(info.bps_in)} from it</div>
            )}
        </div>
    );
}

/** The line to a device: both ends, their ports, and why it's drawn there. */
export function LineCard({ node, up, ...place }: { node: TreeNode; up: CheckedDevice } & Place) {
    const macs = useCardMacs(node.group || node.device.found?.device.id !== up.id ? null : node.device);
    if (node.group) return <RunCard node={node} {...place} />;
    const d = node.device;
    // The device may be drawn under a switch the evidence doesn't name: then the ports aren't this line's.
    const f = d.found?.device.id === up.id ? d.found : null;
    const other = f?.legs.find((l) => l.device.id !== up.id);
    return (
        <Card {...place} wide>
            <End name={up.name} port={f?.port ?? null} info={f?.port_info ?? null} toward={d.name} />
            {other && (
                <>
                    <p className="text-xs text-white/55">MLAG: the other half is on {other.device.name}{other.in_use ? '' : `, ${portText(other.port)}, not in use`}</p>
                    {other.in_use && <End name={other.device.name} port={other.port} info={other.info} toward={d.name} />}
                </>
            )}
            <Line />
            <End name={d.name} port={f?.own_port ?? null} info={f?.own_port_info ?? null} toward={up.name} />
            <Line />
            <ResultPills device={d} />
            <OwnMac device={d} />
            <Row name="Parent">{placesText([recordedParent(d)])}</Row>
            <Row name="Link">{placesText(recordedLinks(d))}</Row>
            <Row name="Found">{foundText(d)}</Row>
            <Extra device={d} />
            {d.reason && <Row name="Why">{d.reason}</Row>}
            {d.evidence.slice(0, 3).map((e, i) => (
                <Row key={i} name={i === 0 ? 'Evidence' : ''}>
                    {e.title}
                    {e.at && <span className="text-white/55"> (read {relativeTime(e.at)})</span>}
                </Row>
            ))}
            {d.found && d.found.reads > 1 && <Row name="">The last {d.found.reads} reads agree.</Row>}
            {macs}
        </Card>
    );
}
