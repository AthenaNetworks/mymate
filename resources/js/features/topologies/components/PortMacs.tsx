import { useState } from 'react';
import { CaretDown, CaretUp, Copy } from '@phosphor-icons/react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { copyText } from '../../../lib/copyText';
import { pushToast } from '../../../lib/toast';
import { field } from '../../sites/lib/ui';
import { usePortMacs, type CheckedDevice, type PortMac } from '../api/topologies';
import { asText, CARD_MAX, macCount, matches, PANEL_FIRST, PANEL_MAX, rowIp, rowKey, sharedPlace } from '../lib/portMacs';
import { DeviceLink } from './DeviceLink';

const link = 'inline-flex items-center gap-1.5 self-start rounded text-xs font-semibold text-emerald-300 hover:text-emerald-200';

/** The first few devices sharing a port, for a hover card. `rows` is undefined until they're loaded. */
export function CardMacs({ device: d, rows, failed }: { device: CheckedDevice; rows: PortMac[] | undefined; failed: boolean }) {
    const more = (rows?.length ?? 0) - CARD_MAX;
    return (
        <div className="flex flex-col gap-1">
            <span className="font-semibold text-white">{macCount(d.port_macs)} on {sharedPlace(d)}</span>
            {rows ? (
                <ul className="flex flex-col gap-1">
                    {rows.slice(0, CARD_MAX).map((r) => {
                        const ip = rowIp(r);
                        return (
                            <li key={rowKey(r)} className="flex items-baseline gap-2">
                                <span className={`min-w-0 flex-1 truncate ${r.device ? 'text-white/90' : 'text-white/60'}`}>{r.device?.name ?? 'Not in My Mate'}</span>
                                {ip && <span className="shrink-0 font-mono text-[11px] text-white/75">{ip}</span>}
                                <span className="shrink-0 font-mono text-[11px] text-white/75">{r.macs[0]}</span>
                            </li>
                        );
                    })}
                </ul>
            ) : (
                <span className="text-xs text-white/55">{failed ? "Couldn't load them." : 'Loading…'}</span>
            )}
            {more > 0 && <span className="text-xs text-white/55">And {more} more. Click for the full list.</span>}
        </div>
    );
}

async function copy(text: string, what: string, detail?: string) {
    pushToast((await copyText(text)) ? { title: `Copied ${what}`, tone: 'info' } : { title: "Couldn't copy it", detail, tone: 'down' });
}

/** Everything else on the port a device was found on, for the side panel. */
export function PanelMacs({ device: d }: { device: CheckedDevice }) {
    const { data, isError } = usePortMacs(d);
    const [all, setAll] = useState(false);
    const [text, setText] = useState('');
    if (d.port_macs === 0) return null;
    const rows = data?.rows ?? [];
    const long = rows.length > PANEL_MAX;
    const shown = !long ? rows : all ? rows.filter((r) => matches(r, text)) : rows.slice(0, PANEL_FIRST);
    const groups = [
        { name: 'In My Mate', rows: shown.filter((r) => r.device), total: rows.filter((r) => r.device).length },
        { name: 'Not in My Mate', rows: shown.filter((r) => !r.device), total: rows.filter((r) => !r.device).length },
    ].filter((g) => g.rows.length > 0);
    return (
        <section className="flex flex-col gap-2">
            <div className="flex items-center justify-between gap-2">
                <h3 className="text-xs font-semibold uppercase tracking-wider text-white/55">Also on {sharedPlace(d)}</h3>
                {rows.length > 1 && (
                    <button type="button" title="Copy the names, IPs and MACs, ready for a spreadsheet" onClick={() => void copy(asText(rows), `all ${rows.length}`)} className={link}>
                        <Copy className="h-3.5 w-3.5" /> Copy all {rows.length}
                    </button>
                )}
            </div>
            {!data && <p className="text-sm text-white/60">{isError || data === null ? "Couldn't load the other MACs." : 'Loading…'}</p>}
            {long && all && <input type="search" value={text} onChange={(e) => setText(e.target.value)} placeholder="Name, IP or MAC" aria-label="Find a device on this port" className={field} />}
            <div className={long && all ? 'max-h-[430px] overflow-y-auto pr-1.5' : ''}>
                {long && all && shown.length === 0 && <p className="text-sm text-white/60">Nothing on this port matches.</p>}
                {groups.map((g) => (
                    <div key={g.name}>
                        <div className="flex justify-between pt-1 text-xs text-white/55"><span>{g.name}</span><span>{long && all && text.trim() ? `${g.rows.length} of ${g.total}` : g.total}</span></div>
                        <ul className="divide-y divide-white/[0.07]">
                            {g.rows.map((r) => <MacRow key={rowKey(r)} row={r} />)}
                        </ul>
                    </div>
                ))}
            </div>
            {long && (
                <button type="button" aria-expanded={all} onClick={() => { setAll(!all); setText(''); }} className={link}>
                    {all ? <>Show fewer <CaretUp weight="bold" className="h-3 w-3" /></> : <>Show all {rows.length} <CaretDown weight="bold" className="h-3 w-3" /></>}
                </button>
            )}
            {data && data.behind > 0 && <p className="text-xs text-white/55">{data.behind} more {data.behind === 1 ? 'is' : 'are'} there only because {data.behind === 1 ? "it's" : "they're"} behind {d.name}.</p>}
        </section>
    );
}

/** A device's own MACs, each with a copy button. */
export function OwnMacs({ macs }: { macs: string[] }) {
    if (macs.length === 0) return <span className="text-white/55">Not known</span>;
    return macs.map((m) => (
        <span key={m} className="flex items-center gap-1 font-mono text-xs text-white/85">
            {m}
            <button type="button" aria-label={`Copy ${m}`} title="Copy the MAC" onClick={() => void copy(m, m, m)} className="-my-1 rounded-lg p-1.5 text-white/55 hover:bg-white/[0.06] hover:text-white">
                <Copy className="h-3.5 w-3.5" />
            </button>
        </span>
    ));
}

function MacRow({ row: r }: { row: PortMac }) {
    const ips = r.device ? [r.device.mgmt_ip ?? 'No IP'] : r.ips.length > 0 ? r.ips : ['No address known'];
    const macs = r.macs.join('\n');
    const what = r.macs.length === 1 ? r.macs[0] : `${r.macs.length} MACs`;
    return (
        <li className="flex items-center gap-2 py-1.5">
            {r.device && <DeviceTypeBadge type={r.device.device_type} className="h-5 w-8 shrink-0" />}
            <div className="min-w-0 flex-1 text-sm">
                {r.device && <DeviceLink id={r.device.id} className="break-words font-semibold text-white hover:underline">{r.device.name}</DeviceLink>}
                <div className={`flex flex-wrap gap-x-3 font-mono text-xs ${r.device ? 'text-white/70' : 'text-white/90'}`}>
                    {ips.slice(0, 2).map((ip) => <span key={ip}>{ip}</span>)}
                    {ips.length > 2 && <span title={ips.slice(2).join(', ')}>+{ips.length - 2} IPs</span>}
                    {r.macs.map((m) => <span key={m}>{m}</span>)}
                </div>
                {r.made_up && <div className="text-xs text-white/55">Random MAC, as phones often use</div>}
            </div>
            <button type="button" aria-label={`Copy ${what}`} title={r.macs.length === 1 ? 'Copy the MAC' : 'Copy the MACs'} onClick={() => void copy(macs, what, macs)} className="shrink-0 rounded-lg p-1.5 text-white/55 hover:bg-white/[0.06] hover:text-white">
                <Copy className="h-3.5 w-3.5" />
            </button>
        </li>
    );
}
