import { useState } from 'react';
import { DNS_TYPES, lookupError, useDnsLookup, type DnsQueryResult, type DnsRecord, type DnsType } from '../api/tools';
import { ToolCard, primaryBtn, inputCls, ErrorStrip, th, td } from './shared';

const labelCls = 'mb-1 block text-[10px] uppercase tracking-[0.16em] text-white/35';

/** Response codes that mean "the name has a problem", shown in amber; anything else not NOERROR in rose. */
function rcodeTone(rcode?: string): string {
    if (rcode === 'NOERROR') return 'bg-emerald-500/10 text-emerald-300 ring-emerald-400/25';
    if (rcode === 'NXDOMAIN') return 'bg-amber-500/10 text-amber-300 ring-amber-400/25';
    return 'bg-rose-500/10 text-rose-300 ring-rose-400/25';
}

function Flag({ on, label, title }: { on: boolean; label: string; title: string }) {
    return (
        <span title={title} className={`rounded px-1.5 py-0.5 font-mono text-[10px] ring-1 ${on ? 'text-white/75 ring-white/20' : 'text-white/25 ring-white/[0.06] line-through'}`}>
            {label}
        </span>
    );
}

function Records({ rows }: { rows: DnsRecord[] }) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full">
                <thead>
                    <tr>
                        <th className={th}>Name</th>
                        <th className={th}>TTL</th>
                        <th className={th}>Type</th>
                        <th className={th}>Data</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((r, i) => (
                        <tr key={i} className="border-t border-white/[0.04]">
                            <td className={`${td} text-white/55`}>{r.name}</td>
                            <td className={`${td} text-white/45`}>{r.ttl}</td>
                            <td className={`${td} text-emerald-300/80`}>{r.type}</td>
                            <td className={`${td} whitespace-pre-wrap break-all text-white/85`}>{r.data}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function QueryBlock({ q }: { q: DnsQueryResult }) {
    return (
        <section className="rounded-xl bg-white/[0.02] p-3 ring-1 ring-white/[0.06]">
            <div className="mb-2 flex flex-wrap items-center gap-2">
                <span className="font-mono text-sm font-semibold text-white">{q.type}</span>
                {q.ok ? (
                    <>
                        <span className={`rounded-full px-2 py-0.5 font-mono text-[10px] ring-1 ${rcodeTone(q.rcode)}`}>{q.rcode}</span>
                        {q.flags && (
                            <span className="flex gap-1">
                                <Flag on={q.flags.aa} label="aa" title="Authoritative answer: the server owns this zone" />
                                <Flag on={q.flags.ra} label="ra" title="Recursion available: the server resolves names for others" />
                                <Flag on={q.flags.ad} label="ad" title="Authenticated data: the resolver validated the answer with DNSSEC" />
                            </span>
                        )}
                        {q.tcp && <span className="text-[10px] text-white/35">over TCP (answer too big for UDP)</span>}
                    </>
                ) : (
                    <span className="text-xs text-rose-300">{q.error}</span>
                )}
                <span className="ml-auto font-mono text-[11px] tabular-nums text-white/35">{q.time_ms} ms</span>
            </div>
            {q.ok && (q.answers?.length ?? 0) > 0 && <Records rows={q.answers ?? []} />}
            {q.ok && (q.answers?.length ?? 0) === 0 && (
                <>
                    <p className="px-1 text-xs text-white/40">{q.rcode === 'NOERROR' ? 'No records of this type.' : 'No answer.'}</p>
                    {(q.authority?.length ?? 0) > 0 && (
                        <div className="mt-2">
                            <p className="mb-1 px-1 text-[10px] uppercase tracking-[0.16em] text-white/30">Authority</p>
                            <Records rows={q.authority ?? []} />
                        </div>
                    )}
                </>
            )}
        </section>
    );
}

/**
 * DNS lookup (FR-44): ask this server's resolver, or one named by IP (a customer's, 1.1.1.1), for
 * a record type. An IP is looked up as PTR. Results read like `dig`: answers with TTLs, the
 * response code and flags, and the authority section when there's no answer.
 */
export function DnsTool() {
    const [name, setName] = useState('');
    const [type, setType] = useState<DnsType>('A');
    const [server, setServer] = useState('');
    const lookup = useDnsLookup();
    const r = lookup.data;

    function onGo(): void {
        const n = name.trim();
        if (n !== '') lookup.mutate({ name: n, type, server: server.trim() || undefined });
    }

    return (
        <ToolCard title="DNS lookup" description="Look a name up on this server's resolver or one you name. An IP address is looked up in reverse (PTR).">
            <div className="flex flex-wrap items-end gap-3">
                <div className="min-w-[14rem] flex-1">
                    <label className={labelCls}>Name or IP</label>
                    <input
                        className={inputCls}
                        placeholder="example.com"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && onGo()}
                        spellCheck={false}
                        autoComplete="off"
                    />
                </div>
                <div>
                    <label className={labelCls}>Type</label>
                    <select className={inputCls} value={type} onChange={(e) => setType(e.target.value as DnsType)}>
                        {DNS_TYPES.map((t) => (
                            <option key={t} value={t}>
                                {t}
                            </option>
                        ))}
                        <option value="ALL">All common</option>
                    </select>
                </div>
                <div className="w-44">
                    <label className={labelCls}>Resolver</label>
                    <input
                        className={inputCls}
                        placeholder="This server's"
                        value={server}
                        onChange={(e) => setServer(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && onGo()}
                        spellCheck={false}
                        autoComplete="off"
                    />
                </div>
                <button onClick={onGo} className={primaryBtn} disabled={lookup.isPending || name.trim() === ''}>
                    {lookup.isPending ? 'Looking up...' : 'Look up'}
                </button>
            </div>

            {lookup.isError && (
                <div className="mt-3">
                    <ErrorStrip>{lookupError(lookup.error, 'Lookup failed. Check the name and resolver and try again.')}</ErrorStrip>
                </div>
            )}

            {r && (
                <div className="mt-4 space-y-2">
                    <p className="px-1 text-[11px] text-white/35">
                        <span className="font-mono text-white/60">{r.name}</span> asked of <span className="font-mono text-white/60">{r.server}</span>
                    </p>
                    {r.queries.map((q) => (
                        <QueryBlock key={q.type} q={q} />
                    ))}
                </div>
            )}
        </ToolCard>
    );
}
