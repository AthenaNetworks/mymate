/** An IPv4 address as a number, for sorting; anything else sorts last. */
export function ipKey(ip: string | null): number {
    const m = ip?.match(/^(\d+)\.(\d+)\.(\d+)\.(\d+)$/);
    return m ? ((+m[1] * 256 + +m[2]) * 256 + +m[3]) * 256 + +m[4] : Number.MAX_SAFE_INTEGER;
}
