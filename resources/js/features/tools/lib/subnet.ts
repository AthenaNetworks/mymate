/**
 * Subnet maths and the split/join plan behind the subnet calculator. Pure (no React, no DOM) so
 * it can be checked on its own. Both families keep addresses as bigint: IPv4 fits a number, but
 * one code path for both is simpler than two and IPv6 needs 128 bits anyway.
 *
 * Host counts, IPv4: /0-/30 leave out the network and broadcast addresses; /31 is a point-to-point
 * link with two usable addresses and no broadcast (RFC 3021); /32 is a single host. IPv6 has no
 * broadcast, so every address in the prefix counts (the subnet-router anycast address isn't
 * subtracted).
 */

export type Family = 4 | 6;

/** A network: its family, network address and prefix length. */
export interface Net {
    family: Family;
    addr: bigint;
    prefix: number;
}

export const familyBits = (family: Family): number => (family === 4 ? 32 : 128);

/** Plan limits: how deep a network can be split below where it started, and how many rows. */
export const MAX_DEPTH = 32;
export const MAX_ROWS = 512;

// ---- Addresses ----

function parseV4(ip: string): bigint | null {
    const parts = ip.split('.');
    if (parts.length !== 4) return null;
    let n = 0n;
    for (const p of parts) {
        if (!/^\d{1,3}$/.test(p)) return null;
        const o = Number(p);
        if (o > 255) return null;
        n = (n << 8n) | BigInt(o);
    }
    return n;
}

function parseV6(ip: string): bigint | null {
    if (ip.includes('.')) return null; // embedded-IPv4 form isn't handled, keep it simple
    let groups: string[];
    if (ip.includes('::')) {
        if (ip.indexOf('::') !== ip.lastIndexOf('::')) return null; // only one '::' allowed
        const [l, r] = ip.split('::');
        const head = l === '' ? [] : l.split(':');
        const tail = r === '' ? [] : r.split(':');
        const fill = 8 - head.length - tail.length;
        if (fill < 1) return null; // '::' stands for at least one zero group
        groups = [...head, ...Array<string>(fill).fill('0'), ...tail];
    } else {
        groups = ip.split(':');
        if (groups.length !== 8) return null;
    }
    let n = 0n;
    for (const g of groups) {
        if (!/^[0-9a-fA-F]{1,4}$/.test(g)) return null;
        n = (n << 16n) | BigInt(parseInt(g, 16));
    }
    return n;
}

/** An address in its usual text form: dotted quad, or RFC 5952 IPv6 (lower case, longest zero run as '::'). */
export function formatAddr(family: Family, n: bigint): string {
    if (family === 4) return [24n, 16n, 8n, 0n].map((s) => ((n >> s) & 0xffn).toString()).join('.');

    const groups: string[] = [];
    for (let i = 7; i >= 0; i--) groups.push(((n >> BigInt(i * 16)) & 0xffffn).toString(16));

    let bestStart = -1;
    let bestLen = 0;
    let curStart = -1;
    let curLen = 0;
    groups.forEach((g, i) => {
        if (g === '0') {
            if (curStart === -1) curStart = i;
            curLen++;
            if (curLen > bestLen) {
                bestLen = curLen;
                bestStart = curStart;
            }
        } else {
            curStart = -1;
            curLen = 0;
        }
    });

    if (bestLen < 2) return groups.join(':');
    return `${groups.slice(0, bestStart).join(':')}::${groups.slice(bestStart + bestLen).join(':')}`;
}

export const formatCidr = (net: Net): string => `${formatAddr(net.family, net.addr)}/${net.prefix}`;

/** The prefix's mask as a bigint (all ones over the network bits). */
export function maskOf(family: Family, prefix: number): bigint {
    const bits = familyBits(family);
    const all = (1n << BigInt(bits)) - 1n;
    return all ^ ((1n << BigInt(bits - prefix)) - 1n);
}

// ---- Parsing ----

export type ParseResult =
    | { ok: true; net: Net; hostBitsSet: boolean }
    | { ok: false; error: string };

/**
 * Parse "address/prefix". `net` is always the network address; `hostBitsSet` says the input
 * named an address inside it (eg 192.168.1.77/24), so the caller can offer to normalise.
 */
export function parseCidr(input: string): ParseResult {
    const value = input.trim();
    const slash = value.indexOf('/');
    if (slash === -1) return { ok: false, error: 'Add a prefix length, e.g. 10.0.0.0/24 or 2001:db8::/48.' };

    const addrStr = value.slice(0, slash);
    const prefixStr = value.slice(slash + 1);
    const family: Family = addrStr.includes(':') ? 6 : 4;
    const bits = familyBits(family);

    const addr = family === 4 ? parseV4(addrStr) : parseV6(addrStr);
    if (addr === null) return { ok: false, error: `${addrStr || 'That'} isn't a valid IPv${family} address.` };

    if (!/^\d{1,3}$/.test(prefixStr) || Number(prefixStr) > bits) {
        return { ok: false, error: `The prefix length must be a number from 0 to ${bits} for IPv${family}.` };
    }
    const prefix = Number(prefixStr);
    const network = addr & maskOf(family, prefix);
    return { ok: true, net: { family, addr: network, prefix }, hostBitsSet: network !== addr };
}

// ---- One subnet's figures ----

export interface SubnetInfo {
    cidr: string;
    mask: string | null; // IPv4 only
    wildcard: string | null; // IPv4 only
    network: string;
    broadcast: string | null; // IPv4 /0-/30 only
    first: string;
    last: string;
    addresses: bigint;
    hosts: bigint;
}

export function subnetInfo(net: Net): SubnetInfo {
    const { family, addr, prefix } = net;
    const bits = familyBits(family);
    const size = 1n << BigInt(bits - prefix);
    const end = addr + size - 1n;
    const fmt = (n: bigint) => formatAddr(family, n);

    if (family === 6) {
        return { cidr: formatCidr(net), mask: null, wildcard: null, network: fmt(addr), broadcast: null, first: fmt(addr), last: fmt(end), addresses: size, hosts: size };
    }

    const mask = maskOf(4, prefix);
    // /31 (RFC 3021) and /32 have no broadcast and every address is usable.
    const small = prefix >= 31;
    return {
        cidr: formatCidr(net),
        mask: fmt(mask),
        wildcard: fmt(mask ^ 0xffffffffn),
        network: fmt(addr),
        broadcast: small ? null : fmt(end),
        first: fmt(small ? addr : addr + 1n),
        last: fmt(small ? end : end - 1n),
        addresses: size,
        hosts: small ? size : size - 2n,
    };
}

/** A count for display: grouped digits, or 2^n once it's too long to read (IPv6). */
export function formatCount(n: bigint): string {
    if (n >= 1n << 50n && (n & (n - 1n)) === 0n) return `2^${n.toString(2).length - 1}`;
    return n.toLocaleString('en-US');
}

// ---- The plan: a binary tree of splits under the starting network ----

/** A leaf is a subnet row (with its note); an inner node was split into two halves. */
export type PlanNode = { note: string; kids?: undefined } | { kids: [PlanNode, PlanNode]; note?: undefined };

export const LEAF: PlanNode = { note: '' };

/** A node's position: '' is the starting network, then '0' / '1' per lower / upper half. */
export type Path = string;

export interface JoinCell {
    path: Path;
    prefix: number;
    rowspan: number;
}

export interface PlanRow {
    path: Path;
    depth: number;
    net: Net;
    note: string;
    /** Split nodes whose first row is this one (shallowest first): drawn as rowspanned join cells. */
    joins: JoinCell[];
}

export function leafCount(node: PlanNode): number {
    return node.kids ? leafCount(node.kids[0]) + leafCount(node.kids[1]) : 1;
}

export function treeDepth(node: PlanNode): number {
    return node.kids ? 1 + Math.max(treeDepth(node.kids[0]), treeDepth(node.kids[1])) : 0;
}

/** The subnet a path names under `root`. */
export function netAt(root: Net, path: Path): Net {
    const bits = familyBits(root.family);
    let addr = root.addr;
    for (let i = 0; i < path.length; i++) {
        if (path[i] === '1') addr |= 1n << BigInt(bits - root.prefix - i - 1);
    }
    return { family: root.family, addr, prefix: root.prefix + path.length };
}

/** The plan's rows (leaves) in address order. */
export function planRows(root: Net, tree: PlanNode): PlanRow[] {
    const rows: PlanRow[] = [];
    const walk = (node: PlanNode, path: Path, pending: JoinCell[]) => {
        if (node.kids) {
            const cell: JoinCell = { path, prefix: root.prefix + path.length, rowspan: leafCount(node) };
            walk(node.kids[0], path + '0', [...pending, cell]);
            walk(node.kids[1], path + '1', []);
        } else {
            rows.push({ path, depth: path.length, net: netAt(root, path), note: node.note, joins: pending });
        }
    };
    walk(tree, '', []);
    return rows;
}

function update(node: PlanNode, path: Path, fn: (n: PlanNode) => PlanNode): PlanNode {
    if (path === '') return fn(node);
    if (!node.kids) return node; // the path runs past a leaf: nothing there to change
    const i = path[0] === '1' ? 1 : 0;
    const kids: [PlanNode, PlanNode] = [node.kids[0], node.kids[1]];
    kids[i] = update(kids[i], path.slice(1), fn);
    return { kids };
}

/** Whether the row at `path` can be split again, and if not why. */
export function splitBlock(root: Net, tree: PlanNode, path: Path): string | null {
    const prefix = root.prefix + path.length;
    if (prefix >= familyBits(root.family)) return `A /${prefix} can't be split further.`;
    if (path.length >= MAX_DEPTH) return `Splits stop ${MAX_DEPTH} levels below the starting network.`;
    if (leafCount(tree) >= MAX_ROWS) return `The plan is capped at ${MAX_ROWS} rows.`;
    return null;
}

/** Split a row into its two halves. The note stays with the lower half. */
export function splitAt(root: Net, tree: PlanNode, path: Path): PlanNode {
    if (splitBlock(root, tree, path)) return tree;
    return update(tree, path, (n) => (n.kids ? n : { kids: [{ note: n.note }, { note: '' }] }));
}

function notesOf(node: PlanNode): string[] {
    return node.kids ? [...notesOf(node.kids[0]), ...notesOf(node.kids[1])] : node.note ? [node.note] : [];
}

/** Join everything under `path` back into one row, keeping the notes it had (joined with "; "). */
export function joinAt(tree: PlanNode, path: Path): PlanNode {
    return update(tree, path, (n) => (n.kids ? { note: notesOf(n).join('; ') } : n));
}

export function setNote(tree: PlanNode, path: Path, note: string): PlanNode {
    return update(tree, path, (n) => (n.kids ? n : { note }));
}

// ---- URL encoding ----
// The tree's shape goes in `s` as pre-order bits (1 = split, 0 = row), six to a base64url
// character; notes go in repeated `n` params as "<row index>:<text>". A plain network with no
// splits is just ?net=.

const B64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';

export function encodeShape(tree: PlanNode): string {
    if (!tree.kids) return '';
    let bits = '';
    const walk = (n: PlanNode) => {
        if (n.kids) {
            bits += '1';
            walk(n.kids[0]);
            walk(n.kids[1]);
        } else bits += '0';
    };
    walk(tree);
    let out = '';
    for (let i = 0; i < bits.length; i += 6) out += B64[parseInt(bits.slice(i, i + 6).padEnd(6, '0'), 2)];
    return out;
}

/** The tree an `s` value describes, or null when it's malformed or breaks the limits for `root`. */
export function decodeShape(root: Net, s: string): PlanNode | null {
    if (s === '') return { note: '' };
    let bits = '';
    for (const ch of s) {
        const v = B64.indexOf(ch);
        if (v === -1) return null;
        bits += v.toString(2).padStart(6, '0');
    }
    const maxDepth = Math.min(MAX_DEPTH, familyBits(root.family) - root.prefix);
    let pos = 0;
    let leaves = 0;
    let bad = false;
    const read = (depth: number): PlanNode => {
        if (bad || pos >= bits.length) {
            bad = true;
            return { note: '' };
        }
        if (bits[pos++] === '1') {
            if (depth >= maxDepth) {
                bad = true;
                return { note: '' };
            }
            return { kids: [read(depth + 1), read(depth + 1)] };
        }
        if (++leaves > MAX_ROWS) bad = true;
        return { note: '' };
    };
    const tree = read(0);
    // Only padding may follow the tree.
    if (bad || bits.slice(pos).includes('1') || bits.length - pos >= 6) return null;
    return tree;
}

/** Params for a plan (the caller adds the tab). `input` is kept as typed when it isn't valid. */
export function planToParams(input: string, root: Net | null, tree: PlanNode): URLSearchParams {
    const q = new URLSearchParams();
    if (input.trim() === '') return q;
    q.set('net', root ? formatCidr(root) : input.trim());
    if (root) {
        const shape = encodeShape(tree);
        if (shape) q.set('s', shape);
        planRows(root, tree).forEach((r, i) => {
            if (r.note) q.append('n', `${i}:${r.note}`);
        });
    }
    return q;
}

/**
 * The Tools page address for a plan. The plan goes in the fragment (#net=...&s=...&n=...), which
 * the browser never sends to the server, so a long plan with many notes can't hit the web
 * server's request-line limit when the link is opened.
 */
export function planUrl(input: string, root: Net | null, tree: PlanNode): string {
    const q = planToParams(input, root, tree).toString();
    return `/tools?tab=calc${q ? `#${q}` : ''}`;
}

/** A plan read from the address: the fragment, or the query string of links made before it moved there. */
export function planFromUrl(search: string, hash: string): { input: string; tree: PlanNode } {
    const h = new URLSearchParams(hash.replace(/^#/, ''));
    return planFromParams(h.has('net') ? h : new URLSearchParams(search));
}

/** A plan read back from query params; the shape and notes are dropped if they don't fit the network. */
export function planFromParams(q: URLSearchParams): { input: string; tree: PlanNode } {
    const input = q.get('net') ?? '';
    const parsed = parseCidr(input);
    if (!parsed.ok || parsed.hostBitsSet) return { input, tree: LEAF };
    let tree = decodeShape(parsed.net, q.get('s') ?? '') ?? LEAF;
    const rows = planRows(parsed.net, tree);
    for (const n of q.getAll('n')) {
        const m = n.match(/^(\d+):([\s\S]*)$/);
        const row = m ? rows[Number(m[1])] : undefined;
        if (row && m) tree = setNote(tree, row.path, m[2]);
    }
    return { input, tree };
}

// ---- Export ----

function exportTable(root: Net, tree: PlanNode): string[][] {
    const v4 = root.family === 4;
    const header = v4
        ? ['Subnet', 'Netmask', 'Network', 'Broadcast', 'First usable', 'Last usable', 'Addresses', 'Hosts', 'Note']
        : ['Subnet', 'Prefix', 'Network', 'First address', 'Last address', 'Addresses', 'Note'];
    const body = planRows(root, tree).map((r) => {
        const i = subnetInfo(r.net);
        return v4
            ? [i.cidr, i.mask ?? '', i.network, i.broadcast ?? '', i.first, i.last, i.addresses.toString(), i.hosts.toString(), r.note]
            : [i.cidr, `/${r.net.prefix}`, i.network, i.first, i.last, i.addresses.toString(), r.note];
    });
    return [header, ...body];
}

/**
 * RFC 4180 cell: quoted when it holds a comma, quote or newline. A cell starting with = + - @ tab
 * or CR gets a leading ' so a spreadsheet shows it as text instead of running it as a formula
 * (a shared plan's notes are someone else's text).
 */
function csvCell(v: string): string {
    const safe = /^[=+\-@\t\r]/.test(v) ? `'${v}` : v;
    return /[",\r\n]/.test(safe) ? `"${safe.replace(/"/g, '""')}"` : safe;
}

export function planCsv(root: Net, tree: PlanNode): string {
    return exportTable(root, tree).map((r) => r.map(csvCell).join(',')).join('\r\n') + '\r\n';
}

export function planMarkdown(root: Net, tree: PlanNode): string {
    const [header, ...body] = exportTable(root, tree);
    // Backslashes first, so a note's own \| can't turn the added escape back into a separator.
    const cell = (v: string) => v.replace(/\\/g, '\\\\').replace(/\|/g, '\\|').replace(/\r?\n/g, ' ');
    const line = (r: string[]) => `| ${r.map(cell).join(' | ')} |`;
    return [line(header), line(header.map(() => '---')), ...body.map(line)].join('\n') + '\n';
}
