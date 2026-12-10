import { useState } from 'react';
import { lookupError, useWhoisLookup, type WhoisResult } from '../api/tools';
import { ToolCard, primaryBtn, inputCls, ErrorStrip } from './shared';

/** Summary fields in display order, with their labels. Anything the registry didn't give is left out. */
const FIELDS: { key: string; label: string }[] = [
    { key: 'name', label: 'Name' },
    { key: 'registrar', label: 'Registrar' },
    { key: 'registrant', label: 'Registrant' },
    { key: 'organisation', label: 'Organisation' },
    { key: 'handle', label: 'Handle' },
    { key: 'range', label: 'Range' },
    { key: 'cidr', label: 'Prefix' },
    { key: 'type', label: 'Type' },
    { key: 'country', label: 'Country' },
    { key: 'registered', label: 'Registered' },
    { key: 'expires', label: 'Expires' },
    { key: 'changed', label: 'Last changed' },
    { key: 'nameservers', label: 'Name servers' },
    { key: 'dnssec', label: 'DNSSEC' },
    { key: 'abuse', label: 'Abuse contact' },
    { key: 'status', label: 'Status' },
];

const DATE_KEYS = new Set(['registered', 'expires', 'changed']);

function fmtDate(iso: string): string {
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? iso : d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
}

/** Days until a domain expires, when it's soon enough to mention. */
function expiryNote(iso: string): string | null {
    const days = Math.floor((new Date(iso).getTime() - Date.now()) / 86_400_000);
    if (Number.isNaN(days)) return null;
    if (days < 0) return 'expired';
    return days <= 60 ? `in ${days} day${days === 1 ? '' : 's'}` : null;
}

function value(key: string, v: string | string[] | boolean): string {
    if (typeof v === 'boolean') return v ? 'Signed' : 'Not signed';
    if (Array.isArray(v)) return v.join(key === 'nameservers' || key === 'cidr' ? '\n' : ', ');
    return DATE_KEYS.has(key) ? fmtDate(v) : v;
}

function Summary({ r }: { r: WhoisResult }) {
    const rows = FIELDS.filter((f) => r.summary[f.key] !== undefined);
    if (rows.length === 0) return null;
    return (
        <dl className="mt-4 grid grid-cols-1 gap-2 sm:grid-cols-2">
            {rows.map((f) => {
                const v = r.summary[f.key];
                const soon = f.key === 'expires' && typeof v === 'string' ? expiryNote(v) : null;
                return (
                    <div key={f.key} className="rounded-xl bg-white/[0.02] px-3 py-2.5 ring-1 ring-white/[0.06]">
                        <dt className="text-[10px] uppercase tracking-[0.16em] text-white/35">{f.label}</dt>
                        <dd className="mt-0.5 whitespace-pre-line break-words font-mono text-sm text-white/85">
                            {value(f.key, v)}
                            {soon && <span className="ml-2 rounded-full bg-amber-500/10 px-2 py-0.5 text-[10px] text-amber-300 ring-1 ring-amber-400/25">{soon}</span>}
                        </dd>
                    </div>
                );
            })}
        </dl>
    );
}

/**
 * WHOIS / RDAP (FR-44): a domain, IP, prefix or AS number, looked up at the right registry over
 * RDAP and summarised, with the raw record. Domains whose registry has no RDAP come back as
 * classic WHOIS text.
 */
export function WhoisTool() {
    const [query, setQuery] = useState('');
    const lookup = useWhoisLookup();
    const r = lookup.data;

    function onGo(): void {
        const q = query.trim();
        if (q !== '') lookup.mutate(q);
    }

    return (
        <ToolCard title="WHOIS / RDAP" description="Who holds a domain, IP address, prefix or AS number, from the registry that issued it.">
            <div className="flex flex-wrap items-end gap-3">
                <div className="min-w-[16rem] flex-1">
                    <label className="mb-1 block text-[10px] uppercase tracking-[0.16em] text-white/35">Domain, IP, prefix or ASN</label>
                    <input
                        className={inputCls}
                        placeholder="example.com.au  ·  203.0.113.7  ·  AS13335"
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && onGo()}
                        spellCheck={false}
                        autoComplete="off"
                    />
                </div>
                <button onClick={onGo} className={primaryBtn} disabled={lookup.isPending || query.trim() === ''}>
                    {lookup.isPending ? 'Looking up...' : 'Look up'}
                </button>
            </div>

            {lookup.isError && (
                <div className="mt-3">
                    <ErrorStrip>{lookupError(lookup.error, 'Lookup failed. Try again in a moment.')}</ErrorStrip>
                </div>
            )}

            {r && (
                <>
                    <Summary r={r} />
                    {r.source === 'whois' && (
                        <p className="mt-4 px-1 text-xs text-white/45">This registry has no RDAP, so here is its WHOIS record as it sent it.</p>
                    )}
                    <details className="mt-3 text-xs text-white/45" open={r.source === 'whois'}>
                        <summary className="cursor-pointer select-none text-white/40 hover:text-white/60">
                            {r.source === 'rdap' ? 'Raw RDAP record' : 'WHOIS record'}
                        </summary>
                        <pre className="mt-2 max-h-96 overflow-auto whitespace-pre-wrap break-all rounded-xl bg-black/20 p-3 font-mono text-[11px] leading-relaxed text-white/60 ring-1 ring-white/[0.06]">
                            {r.raw}
                        </pre>
                    </details>
                    <p className="mt-2 text-[11px] text-white/30">
                        From {r.server} over {r.source === 'rdap' ? 'RDAP' : 'WHOIS'}
                    </p>
                </>
            )}
        </ToolCard>
    );
}
