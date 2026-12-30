import type { CheckedDevice, PortMac } from '../api/topologies';
import { portText } from './tree';

/** A hover card names this many of the devices on a port. */
export const CARD_MAX = 5;
/** The side panel shows them all up to here, and otherwise the first few until asked. */
export const PANEL_MAX = 10;
export const PANEL_FIRST = 8;

export const macCount = (n: number) => `${n} other ${n === 1 ? 'MAC' : 'MACs'}`;

/** "port 14", "Trk5", or both halves of an MLAG trunk as one. */
export function sharedPlace(d: CheckedDevice): string {
    if (d.found && d.found.legs.length > 1) return 'this trunk';
    return d.found?.port ? portText(d.found.port) : 'this port';
}

export const rowKey = (r: PortMac) => (r.device ? `d${r.device.id}` : r.macs[0]);

export const rowIp = (r: PortMac): string | null => r.device?.mgmt_ip ?? r.ips[0] ?? null;

const plain = (mac: string) => mac.replace(/[^0-9a-f]/gi, '').toLowerCase();

/** Whether a row has this in its name, address or MAC, however the MAC is written. */
export function matches(r: PortMac, text: string): boolean {
    const t = text.trim().toLowerCase();
    if (t === '') return true;
    const hex = /^[0-9a-f:.-]+$/.test(t) ? plain(t) : '';
    return (r.device?.name.toLowerCase().includes(t) ?? false)
        || [r.device?.mgmt_ip, ...r.ips].some((ip) => ip?.includes(t))
        || (hex !== '' && r.macs.some((m) => plain(m).includes(hex)));
}

/** Name, IP and MAC with tabs between, a line per MAC, so it pastes into a spreadsheet's columns. */
export function asText(rows: PortMac[]): string {
    return rows
        .flatMap((r) => r.macs.map((mac) => [r.device?.name.replace(/\s+/g, ' ') ?? 'Not in My Mate', r.device ? (r.device.mgmt_ip ?? '') : r.ips.join(', '), mac].join('\t')))
        .join('\n');
}
