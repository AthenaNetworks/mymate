// Sorting by IP address the numeric way, shared by the map's Arrange in a grid (by IP) and the map
// availability report, so 10.9.0.1 comes before 10.101.0.1 everywhere it's used.

/**
 * An IP address as numbers to compare, octet by octet (IPv4) or group by group (IPv6), so
 * 10.101.7.9 sorts before 10.101.7.11 and 10.9.0.1 before 10.101.0.1 - never as text.
 * Returns null for anything that isn't an address.
 */
export function ipKey(ip: string | null | undefined): { family: 4 | 6; parts: number[] } | null {
    if (!ip) return null;
    const s = ip.trim();
    const v4 = parseV4(s);
    if (v4) return { family: 4, parts: v4 };
    const v6 = parseV6(s);
    return v6 ? { family: 6, parts: v6 } : null;
}

function parseV4(s: string): number[] | null {
    const m = /^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})$/.exec(s);
    if (!m) return null;
    const parts = m.slice(1).map(Number);
    return parts.every((n) => n <= 255) ? parts : null;
}

/** Eight 16-bit groups. Handles "::" and a trailing dotted IPv4 (::ffff:10.0.0.1); drops a %zone. */
function parseV6(s: string): number[] | null {
    let addr = s.split('%')[0].toLowerCase();
    if (!addr.includes(':')) return null;
    // A dotted IPv4 tail is the last two groups: parse it, stand "0:0" in for it, swap it back after.
    let tail: number[] | null = null;
    const lastColon = addr.lastIndexOf(':');
    if (addr.slice(lastColon + 1).includes('.')) {
        const v4 = parseV4(addr.slice(lastColon + 1));
        if (!v4) return null;
        tail = [(v4[0] << 8) | v4[1], (v4[2] << 8) | v4[3]];
        addr = `${addr.slice(0, lastColon + 1)}0:0`;
    }
    const halves = addr.split('::');
    if (halves.length > 2) return null;
    const groups = (h: string) => (h === '' ? [] : h.split(':'));
    const head = groups(halves[0]);
    const rest = halves.length === 2 ? groups(halves[1]) : [];
    const missing = 8 - head.length - rest.length;
    if (halves.length === 1 ? missing !== 0 : missing < 1) return null;
    const hex = [...head, ...Array<string>(halves.length === 2 ? missing : 0).fill('0'), ...rest];
    if (!hex.every((g) => /^[0-9a-f]{1,4}$/.test(g))) return null;
    const parts = hex.map((g) => parseInt(g, 16));
    if (tail) parts.splice(6, 2, ...tail);
    return parts;
}

/** IPv4 first, then IPv6, then no address at all; numerically within each (never as text). */
export function compareIp(a: string | null | undefined, b: string | null | undefined): number {
    const ka = ipKey(a);
    const kb = ipKey(b);
    if (!ka || !kb) return ka ? -1 : kb ? 1 : 0;
    if (ka.family !== kb.family) return ka.family - kb.family;
    for (let i = 0; i < ka.parts.length; i++) {
        if (ka.parts[i] !== kb.parts[i]) return ka.parts[i] - kb.parts[i];
    }
    return 0;
}
