import { useEffect, useState } from 'react';
import { useIsAdmin } from '../../auth/api/auth';
import { pushToast } from '../../../lib/toast';
import {
    lookupError,
    useLookingGlassRouters,
    useSetLookingGlassRouter,
    useToolRunner,
    type LgBgpResult,
    type LgPingResult,
    type LgRouteResult,
    type LgTraceResult,
    type LookingGlassCommand,
    type LookingGlassResult,
    type LookingGlassRouter,
} from '../api/tools';
import { ToolCard, primaryBtn, inputCls, ErrorStrip, Stat, th, td, fmtMs } from './shared';

const labelCls = 'mb-1 block text-[10px] uppercase tracking-[0.16em] text-white/35';

const COMMANDS: { value: LookingGlassCommand; label: string; placeholder?: string; v7?: boolean }[] = [
    { value: 'ping', label: 'Ping', placeholder: '1.1.1.1  or  example.com' },
    { value: 'traceroute', label: 'Traceroute', placeholder: '1.1.1.1  or  example.com' },
    { value: 'route', label: 'Route lookup', placeholder: '1.1.1.1  or  1.1.1.0/24', v7: true },
    { value: 'bgp', label: 'BGP summary', v7: true },
];

function ms(v: number | null): string {
    return v === null ? '-' : `${fmtMs(v)} ms`;
}

function PingView({ r }: { r: LgPingResult }) {
    return (
        <>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                <Stat label="Received" value={`${r.received} / ${r.sent}`} />
                <Stat label="Loss" value={`${r.loss_pct}%`} tone={r.loss_pct === 0 ? 'text-emerald-300' : r.loss_pct === 100 ? 'text-rose-300' : 'text-amber-300'} />
                <Stat label="Average" value={ms(r.avg_ms)} />
                <Stat label="Min / max" value={r.min_ms === null ? '-' : `${fmtMs(r.min_ms)} / ${fmtMs(r.max_ms)}`} />
            </div>
            <div className="mt-3 overflow-x-auto">
                <table className="w-full">
                    <thead>
                        <tr>
                            <th className={th}>Seq</th>
                            <th className={th}>From</th>
                            <th className={th}>Time</th>
                            <th className={th}>TTL</th>
                            <th className={th}>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        {r.replies.map((p) => (
                            <tr key={p.seq} className="border-t border-white/[0.04]">
                                <td className={`${td} text-white/45`}>{p.seq}</td>
                                <td className={`${td} text-white/70`}>{p.host ?? '-'}</td>
                                <td className={`${td} text-white/85`}>{ms(p.time_ms)}</td>
                                <td className={`${td} text-white/55`}>{p.ttl ?? '-'}</td>
                                <td className={`${td} ${p.status ? 'text-rose-300' : 'text-white/35'}`}>{p.status ?? 'ok'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
}

function TraceView({ r }: { r: LgTraceResult }) {
    return (
        <>
            <div className="overflow-x-auto">
                <table className="w-full">
                    <thead>
                        <tr>
                            <th className={th}>#</th>
                            <th className={th}>Address</th>
                            <th className={th}>Loss</th>
                            <th className={th}>Time</th>
                            <th className={th}>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        {r.hops.map((h) => (
                            <tr key={h.hop} className="border-t border-white/[0.04]">
                                <td className={`${td} text-white/45`}>{h.hop}</td>
                                <td className={`${td} ${h.address ? 'text-white/85' : 'text-white/25'}`}>{h.address ?? '* no reply'}</td>
                                <td className={`${td} ${h.loss_pct === 0 ? 'text-white/55' : 'text-amber-300'}`}>{h.loss_pct}%</td>
                                <td className={`${td} text-white/75`}>{ms(h.last_ms)}</td>
                                <td className={`${td} text-white/45`}>{h.status ?? ''}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {!r.reached && <p className="mt-2 px-1 text-xs text-white/40">The target didn't answer within {r.hops.length} hops.</p>}
        </>
    );
}

function RouteView({ r }: { r: LgRouteResult }) {
    if (r.paths.length === 0) {
        return <p className="px-1 text-sm text-white/55">No route to {r.target} in the router's table.</p>;
    }
    return (
        <>
            <p className="mb-2 px-1 text-xs text-white/45">
                Best match <span className="font-mono text-white/80">{r.prefix}</span>, {r.paths.length} path{r.paths.length === 1 ? '' : 's'}
            </p>
            <div className="space-y-2">
                {r.paths.map((p, i) => (
                    <section key={i} className={`rounded-xl p-3 ring-1 ${p.active ? 'bg-emerald-500/[0.04] ring-emerald-400/20' : 'bg-white/[0.02] ring-white/[0.06]'}`}>
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                            <span className={`rounded-full px-2 py-0.5 text-[10px] ring-1 ${p.active ? 'text-emerald-300 ring-emerald-400/30' : 'text-white/45 ring-white/10'}`}>
                                {p.active ? 'Active' : 'Not active'}
                            </span>
                            {p.protocol && <span className="text-white/70">{p.protocol}</span>}
                            {p.blackhole ? (
                                <span className="font-mono text-amber-300">blackhole</span>
                            ) : (
                                <span className="font-mono text-white/85">via {p.gateway ?? '-'}</span>
                            )}
                            {p.immediate_gw && p.immediate_gw !== p.gateway && <span className="font-mono text-xs text-white/40">({p.immediate_gw})</span>}
                            <span className="ml-auto text-[11px] text-white/35">
                                distance {p.distance ?? '-'}
                                {p.table && p.table !== 'main' ? ` · table ${p.table}` : ''}
                            </span>
                        </div>
                        {p.bgp.length > 0 && (
                            <dl className="mt-2 grid grid-cols-1 gap-x-6 gap-y-1 text-xs sm:grid-cols-2">
                                {p.from && (
                                    <div className="flex justify-between gap-3">
                                        <dt className="text-white/40">Learned from</dt>
                                        <dd className="break-all text-right font-mono text-white/75">{p.from}</dd>
                                    </div>
                                )}
                                {p.bgp.map((a) => (
                                    <div key={a.key} className="flex justify-between gap-3">
                                        <dt className="text-white/40">{a.label}</dt>
                                        <dd className="break-all text-right font-mono text-white/75">{a.value}</dd>
                                    </div>
                                ))}
                            </dl>
                        )}
                    </section>
                ))}
            </div>
        </>
    );
}

const STATE_TONE: Record<string, string> = {
    established: 'text-emerald-300 ring-emerald-400/30',
    down: 'text-rose-300 ring-rose-400/30',
    idle: 'text-amber-300 ring-amber-400/30',
    disabled: 'text-white/40 ring-white/10',
};

function BgpView({ r }: { r: LgBgpResult }) {
    if (r.peers.length === 0) return <p className="px-1 text-sm text-white/55">This router has no BGP peers.</p>;
    const up = r.peers.filter((p) => p.state === 'established').length;
    return (
        <>
            <p className="mb-2 px-1 text-xs text-white/45">
                {up} of {r.peers.length} peers established
            </p>
            <div className="overflow-x-auto">
                <table className="w-full">
                    <thead>
                        <tr>
                            <th className={th}>Peer</th>
                            <th className={th}>Address</th>
                            <th className={th}>AS</th>
                            <th className={th}>State</th>
                            <th className={th}>Up for / down since</th>
                            <th className={th}>Prefixes</th>
                        </tr>
                    </thead>
                    <tbody>
                        {r.peers.map((p) => (
                            <tr key={p.name} className="border-t border-white/[0.04]">
                                <td className={`${td} text-white/85`}>
                                    {p.name}
                                    {p.role && <span className="ml-1.5 text-[10px] text-white/35">{p.role}</span>}
                                </td>
                                <td className={`${td} text-white/60`}>{p.remote_address ?? '-'}</td>
                                <td className={`${td} text-white/60`}>{p.remote_as ? `AS${p.remote_as}` : '-'}</td>
                                <td className={td}>
                                    <span className={`rounded-full px-2 py-0.5 text-[10px] ring-1 ${STATE_TONE[p.state]}`}>{p.state}</span>
                                </td>
                                <td className={`${td} text-white/55`}>{p.uptime ?? p.last_down ?? '-'}</td>
                                <td className={`${td} text-white/75`}>{p.prefixes ?? '-'}</td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
}

/** Admin: which routers the looking glass may use. Only routers My Mate can log into are listed. */
function ManageRouters({ routers }: { routers: LookingGlassRouter[] }) {
    const set = useSetLookingGlassRouter();
    return (
        <details className="mt-4 rounded-xl bg-white/[0.02] p-3 ring-1 ring-white/[0.06]">
            <summary className="cursor-pointer select-none text-xs text-white/55 hover:text-white/80">Choose routers (admin)</summary>
            <p className="mt-2 px-1 text-[11px] text-white/35">
                Routers with a RouterOS API login, not behind a remote agent. Operators can run read-only commands on the
                ones switched on here. A read-only RouterOS login is enough.
            </p>
            {routers.length === 0 && <p className="mt-2 px-1 text-xs text-white/40">No router has a RouterOS API login yet.</p>}
            <ul className="mt-2 space-y-1">
                {routers.map((r) => (
                    <li key={r.id} className="flex items-center justify-between gap-3 rounded-lg px-2 py-1.5 hover:bg-white/[0.02]">
                        <span className="min-w-0 text-sm text-white/80">
                            {r.name} <span className="font-mono text-xs text-white/35">{r.mgmt_ip}</span>
                            {r.enabled && r.reason && <span className="block text-[11px] text-amber-300/80">{r.reason}</span>}
                        </span>
                        <input
                            type="checkbox"
                            aria-label={`Use ${r.name} as a looking glass`}
                            className="h-4 w-4 shrink-0 accent-emerald-500"
                            checked={r.enabled}
                            disabled={set.isPending}
                            onChange={(e) =>
                                set.mutate(
                                    { id: r.id, enabled: e.target.checked },
                                    { onError: () => pushToast({ title: "Couldn't change that router", tone: 'down' }) },
                                )
                            }
                        />
                    </li>
                ))}
            </ul>
        </details>
    );
}

/**
 * Router looking glass (FR-45): ping, traceroute, route lookup or a BGP summary run on one of the
 * routers an admin opened to it, over the RouterOS API. The run is polled like the other tools.
 */
export function LookingGlassTool() {
    const isAdmin = useIsAdmin();
    const routers = useLookingGlassRouters();
    const enabled = (routers.data ?? []).filter((r) => r.enabled);
    const [routerId, setRouterId] = useState<number | null>(null);
    const [command, setCommand] = useState<LookingGlassCommand>('ping');
    const [target, setTarget] = useState('');
    const [count, setCount] = useState(5);
    const { run, running, begin, startFailed, startError, expired } = useToolRunner<LookingGlassResult>('looking-glass');

    useEffect(() => {
        if (routerId === null || !enabled.some((r) => r.id === routerId)) {
            const first = enabled.find((r) => r.ready) ?? enabled[0];
            if (first && first.id !== routerId) setRouterId(first.id);
        }
    }, [enabled, routerId]);

    const router = enabled.find((r) => r.id === routerId) ?? null;
    const spec = COMMANDS.find((c) => c.value === command)!;
    const needsTarget = command !== 'bgp';
    const canRun = router !== null && router.ready && !running && (!needsTarget || target.trim() !== '');

    function onGo(): void {
        if (!canRun || router === null) return;
        begin({ device_id: router.id, command, target: needsTarget ? target.trim() : undefined, count: command === 'ping' ? count : undefined });
    }

    const result = run?.status === 'done' ? (run.result as LookingGlassResult) : null;

    return (
        <ToolCard title="Looking glass" description="Run ping, traceroute, a route lookup or a BGP summary from one of your routers.">
            {routers.isLoading && <p className="text-sm text-white/40">Loading routers...</p>}
            {!routers.isLoading && enabled.length === 0 && (
                <p className="text-sm text-white/50">
                    No router is set up as a looking glass yet.{' '}
                    {isAdmin ? 'Choose one below.' : 'Ask an admin to choose one.'}
                </p>
            )}

            {enabled.length > 0 && (
                <div className="flex flex-wrap items-end gap-3">
                    <div className="w-56">
                        <label className={labelCls}>Router</label>
                        <select className={inputCls} value={routerId ?? ''} onChange={(e) => setRouterId(Number(e.target.value))}>
                            {enabled.map((r) => (
                                <option key={r.id} value={r.id}>
                                    {r.name}
                                    {r.ready ? '' : ' (not reachable)'}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className={labelCls}>Command</label>
                        <select className={inputCls} value={command} onChange={(e) => setCommand(e.target.value as LookingGlassCommand)}>
                            {COMMANDS.map((c) => (
                                <option key={c.value} value={c.value}>
                                    {c.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    {needsTarget && (
                        <div className="min-w-[12rem] flex-1">
                            <label className={labelCls}>{command === 'route' ? 'IP or prefix' : 'Target'}</label>
                            <input
                                className={inputCls}
                                placeholder={spec.placeholder}
                                value={target}
                                onChange={(e) => setTarget(e.target.value)}
                                onKeyDown={(e) => e.key === 'Enter' && onGo()}
                                spellCheck={false}
                                autoComplete="off"
                            />
                        </div>
                    )}
                    {command === 'ping' && (
                        <div className="w-20">
                            <label className={labelCls}>Count</label>
                            <input type="number" min={1} max={10} className={inputCls} value={count} onChange={(e) => setCount(Math.max(1, Math.min(10, Number(e.target.value))))} />
                        </div>
                    )}
                    <button onClick={onGo} className={primaryBtn} disabled={!canRun}>
                        {running ? 'Running...' : 'Run'}
                    </button>
                </div>
            )}

            {router && !router.ready && router.reason && (
                <div className="mt-3">
                    <ErrorStrip>{router.reason}</ErrorStrip>
                </div>
            )}
            {spec.v7 && router?.os_version?.startsWith('6.') && (
                <p className="mt-2 px-1 text-[11px] text-amber-300/80">{spec.label} needs RouterOS 7; this router runs {router.os_version}.</p>
            )}
            {command === 'traceroute' && running && <p className="mt-3 px-1 text-xs text-white/40">A traceroute can take up to half a minute when hops don't answer.</p>}

            {startFailed && (
                <div className="mt-3">
                    <ErrorStrip>{lookupError(startError, "Couldn't start that command.")}</ErrorStrip>
                </div>
            )}
            {run?.status === 'failed' && (
                <div className="mt-3">
                    <ErrorStrip>{run.error ?? 'The command failed.'}</ErrorStrip>
                </div>
            )}
            {expired && (
                <div className="mt-3">
                    <ErrorStrip>That result has expired. Run it again.</ErrorStrip>
                </div>
            )}

            {result && (
                <div className="mt-4">
                    {result.command === 'ping' && <PingView r={result as LgPingResult} />}
                    {result.command === 'traceroute' && <TraceView r={result as LgTraceResult} />}
                    {result.command === 'route' && <RouteView r={result as LgRouteResult} />}
                    {result.command === 'bgp' && <BgpView r={result as LgBgpResult} />}
                    {result.router && <p className="mt-3 text-[11px] text-white/30">Run on {result.router}</p>}
                </div>
            )}

            {isAdmin && routers.data && <ManageRouters routers={routers.data} />}
        </ToolCard>
    );
}
