/**
 * Read a latitude/longitude typed or pasted into the Geo page's "Go to" box.
 *
 * Accepts decimal pairs ("29.7604, -95.3698" or "29.7604 -95.3698"), hemisphere letters and
 * degree signs ("29.76°N 95.37°W", in either order), degrees-minutes-seconds
 * ("29°45'37"N 95°22'11"W") and a pasted map link with "@lat,lng" or "?q=lat,lng" in it.
 *
 * Returns the position, an `error` to show when it's clearly meant as coordinates but wrong, or
 * null when it isn't coordinates at all (so the caller looks it up as an address).
 */
export type ParsedCoords = { lat: number; lng: number } | { error: string } | null;

const NUM = '(-?\\d{1,3}(?:\\.\\d+)?)';

export function parseCoords(raw: string): ParsedCoords {
    const s = raw.trim();
    if (s === '') return null;

    const link = s.match(new RegExp(`@${NUM},\\s*${NUM}`)) ?? s.match(new RegExp(`[?&](?:q|ll|query)=${NUM},\\s*${NUM}`));
    if (link) return check(Number(link[1]), Number(link[2]));

    // Anything with letters other than N/S/E/W is an address.
    if (!/^[\s\d.,;°'′"″NSEWnsew+-]+$/.test(s)) return null;
    // An IP address (10.20.1.1) must not be read as 10.2, 1.1.
    if (/\d+\.\d+\.\d+/.test(s)) return { error: 'That looks like an IP address, not coordinates.' };

    const dms = [...s.matchAll(/(\d{1,3})\s*[°\s]\s*(\d{1,2})\s*['′\s]\s*(\d{1,2}(?:\.\d+)?)\s*["″]?\s*([NSEWnsew])/g)];
    if (dms.length === 2) {
        return fromHemispheres(dms.map((m) => ({ deg: Number(m[1]) + Number(m[2]) / 60 + Number(m[3]) / 3600, h: m[4].toUpperCase() })));
    }

    const parts = [...s.matchAll(/([+-]?\d{1,3}(?:\.\d+)?)\s*°?\s*([NSEWnsew])?/g)].map((m) => ({
        deg: Number(m[1]),
        h: m[2] ? m[2].toUpperCase() : null,
    }));
    if (parts.length !== 2) return { error: 'Coordinates need two numbers: latitude, then longitude.' };
    if (parts[0].h !== null || parts[1].h !== null) return fromHemispheres(parts);
    return check(parts[0].deg, parts[1].deg);
}

function fromHemispheres(parts: { deg: number; h: string | null }[]): ParsedCoords {
    let lat: number | null = null;
    let lng: number | null = null;
    for (const p of parts) {
        const sign = p.h === 'S' || p.h === 'W' ? -1 : 1;
        if (p.h === 'E' || p.h === 'W') lng = Math.abs(p.deg) * sign;
        else lat = Math.abs(p.deg) * sign;
    }
    if (lat === null || lng === null) return { error: 'Give one latitude (N or S) and one longitude (E or W).' };
    return check(lat, lng);
}

function check(lat: number, lng: number): ParsedCoords {
    if (Math.abs(lat) > 90 && Math.abs(lng) <= 90) return { error: `${lat} isn't a latitude. Put latitude first: ${lng}, ${lat}.` };
    if (Math.abs(lat) > 90) return { error: 'Latitude must be between -90 and 90.' };
    if (Math.abs(lng) > 180) return { error: 'Longitude must be between -180 and 180.' };
    return { lat, lng };
}
