import type { MouseEvent } from 'react';
import { DeviceTypeBadge } from '../../../components/DeviceTypeBadge';
import { devicePath, openDevicePage } from '../../device-page/lib/location';
import type { DeviceRef } from '../api/topologies';
import { placeText, type Place } from '../lib/tree';
import { Hits } from './Hits';

/** A real link to a device's page, so Ctrl+click, a middle click and the browser's own menu open it in a new tab. */
export function DeviceLink({ id, className, children }: { id: number; className?: string; children: React.ReactNode }) {
    return (
        <a
            href={devicePath(id)}
            title="Open the device page (Ctrl-click for a new tab)"
            onClick={(e) => {
                if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
                e.preventDefault();
                openDevicePage(id);
            }}
            className={className}
        >
            {children}
        </a>
    );
}

/** A management IP. Clicking one leaves the row alone, so it can be selected and copied. */
export function Ip({ ip, className = '' }: { ip: string | null; className?: string }) {
    return <span data-ip className={`cursor-text break-all font-mono text-xs ${ip ? 'text-white/75' : 'text-white/50'} ${className}`}>{ip ? <Hits text={ip} /> : 'No IP'}</span>;
}

/** The device a row is about: its name opens its page, its badge the side panel (as the rest of the row does, for the keyboard too). `mac`: the one that was searched for. */
export function DeviceName({ device: d, open, onSelect, mac = null }: { device: DeviceRef; open: boolean; onSelect: (id: number) => void; mac?: string | null }) {
    return (
        <div className="flex min-w-0 items-center gap-2">
            <button type="button" aria-expanded={open} aria-label={`Evidence for ${d.name}`} title="Show the evidence" onClick={() => onSelect(d.id)} className="shrink-0 rounded-md">
                <DeviceTypeBadge type={d.device_type} className="h-5 w-8" />
            </button>
            <div data-device={d.id} className="flex min-w-0 flex-col items-start">
                <DeviceLink id={d.id} className="max-w-full break-words font-semibold text-white hover:underline"><Hits text={d.name} /></DeviceLink>
                <Ip ip={d.mgmt_ip} />
                {mac && <span data-ip className="cursor-text font-mono text-xs text-white"><mark className="rounded-[3px] bg-emerald-500/30 text-white">{mac}</mark></span>}
            </div>
        </div>
    );
}

const TONE = { bad: 'text-rose-300', missing: 'text-amber-300', none: 'text-white/50' };

/** Where something is recorded or found, a line each: the device as a link, its port, and its address. */
export function Places({ places, ip = true }: { places: Place[]; ip?: boolean }) {
    return (
        <div className="flex flex-col gap-1">
            {places.map((p, i) => (
                <div key={i} className="min-w-0 break-words">
                    <span className={p.tone && TONE[p.tone]}>
                        {p.before}
                        {p.device && <DeviceLink id={p.device.id} className="hover:text-white hover:underline"><Hits text={p.device.name} whole={placeText(p)} from={p.before.length} /></DeviceLink>}
                        {p.device ? <Hits text={p.after} whole={placeText(p)} from={p.before.length + p.device.name.length} /> : p.after}
                    </span>
                    {ip && p.device?.mgmt_ip && <div><Ip ip={p.device.mgmt_ip} /></div>}
                </div>
            ))}
        </div>
    );
}

/** A click on a row, unless it was on something in it with a click of its own, or was to select text. */
export function rowClick(onClick: () => void) {
    return (e: MouseEvent<HTMLElement>) => {
        if (e.ctrlKey || e.metaKey || e.shiftKey || (e.target as HTMLElement).closest('a, button, input, label, [data-ip]')) return;
        if (window.getSelection()?.isCollapsed === false) return;
        onClick();
    };
}
