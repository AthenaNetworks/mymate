import { ArrowsClockwise, Gauge } from '@phosphor-icons/react';
import { usePollingLoad, type PollingBatches, type PollingPool, type PollingRecommendation } from '../api/pollingLoad';

type Level = 'ok' | 'warn' | 'down';

const DOT: Record<Level, string> = { ok: 'bg-emerald-400', warn: 'bg-amber-400', down: 'bg-rose-400' };

const KIND_LABEL: Record<PollingBatches['kind'], string> = { ping: 'Ping sweeps', interfaces: 'Interface polls', metrics: 'Device metrics' };
const QUEUE_LABEL: Record<PollingPool['queue'], string> = { ping: 'Ping', poll: 'Polling', discover: 'Discovery', agent: 'Agent data' };
const QUEUE_NOTE: Partial<Record<PollingPool['queue'], string>> = {
    poll: 'Also checks for alerts and sends them',
    agent: 'One worker on purpose: results are stored in order',
};
const SKIPPED: Record<PollingBatches['kind'], string> = {
    ping: 'the last sweep was still running), so an outage can be noticed later.',
    interfaces: 'the shard was still busy), each one a missed poll.',
    metrics: 'the shard was still busy), each one a missed poll.',
};

const secs = (ms: number | null) => (ms === null ? '-' : `${(ms / 1000).toFixed(ms < 10_000 ? 1 : 0)}s`);

const memory = (bytes: number) => {
    const mb = bytes / 1024 ** 2;
    return mb < 1000 ? `${Math.round(mb)} MB` : `${(mb / 1024).toFixed(1)} GB`;
};

/**
 * A batch kind's health: red when more than 5% of the batches it should have run in the last
 * hour were skipped (its shard still busy), amber on any skip or when the slowest batch takes 80%
 * or more of the interval it has to fit in.
 */
function batchLevel(b: PollingBatches): Level {
    const expected = (b.shards * 3600) / b.interval_seconds;
    if (b.skipped_last_hour > expected * 0.05) return 'down';
    if (b.skipped_last_hour > 0 || (b.worst_ms ?? 0) >= b.interval_seconds * 800) return 'warn';
    return 'ok';
}

/** What to set, if anything: the server works the values out from the measured load. */
function Recommendation({ rec }: { rec: PollingRecommendation }) {
    if (rec.status === 'measuring') {
        const minutes = Math.max(1, Math.ceil((rec.ready_in_seconds ?? 0) / 60));
        return (
            <p className="rounded-xl bg-white/[0.04] px-3 py-2 text-xs leading-relaxed text-white/60">
                Still measuring since polling last restarted or its shards changed. A recommendation follows in about {minutes} {minutes === 1 ? 'minute' : 'minutes'}.
            </p>
        );
    }
    if (rec.status === 'no_data') {
        return <p className="rounded-xl bg-white/[0.04] px-3 py-2 text-xs leading-relaxed text-white/60">No recent polls to base a recommendation on.</p>;
    }

    const change = rec.status === 'change';
    const warn = change || rec.notes.length > 0;
    return (
        <div className={`space-y-2 rounded-xl px-3 py-2.5 text-xs leading-relaxed ${warn ? 'bg-amber-400/10 text-amber-200' : 'bg-emerald-400/10 text-emerald-200'}`}>
            {change ? (
                <>
                    <p className="font-semibold">Recommended</p>
                    <ul className="space-y-2">
                        {rec.changes.map((c) => (
                            <li key={c.env}>
                                <p>
                                    <code className="select-all font-mono text-amber-100">
                                        {c.env}={c.suggested}
                                    </code>{' '}
                                    <span className="text-white/45">now {c.current}</span>
                                </p>
                                <p className="text-white/60">
                                    {c.reason}
                                    {c.memory_bytes !== null && c.memory_bytes > 0 && ` That needs about ${memory(c.memory_bytes)} more memory than is in use now.`}
                                </p>
                            </li>
                        ))}
                    </ul>
                </>
            ) : (
                <p>
                    {warn ? 'No setting to change.' : 'Polling is keeping up. No change needed.'}
                    {rec.busy_percent !== null && ` The workers are about ${rec.busy_percent}% busy`}
                    {rec.busy_percent !== null && rec.slowest_percent !== null && `, and the slowest shard typically takes ${rec.slowest_percent}% of its interval`}
                    {rec.busy_percent !== null && '.'}
                </p>
            )}
            {rec.notes.map((n) => (
                <p key={n}>{n}</p>
            ))}
            {change && <p className="text-white/45">Set these in the server&apos;s environment, then recreate the app container (or restart Horizon and the poll loop).</p>}
        </div>
    );
}

/**
 * Read-only polling load for Settings > Engine: the ping, poll and discover worker pools (and
 * the agent one when there are agents), the shards and recent batch times, so an admin can see when the env settings need raising. Worker and
 * shard counts are set on the server (env), not here.
 */
export function PollingLoadSection() {
    const { data, isLoading, isError, refetch, isFetching } = usePollingLoad();

    return (
        <section className="min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]">
            <div className="mb-1 flex items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <Gauge weight="light" className="h-4 w-4 text-white/50" />
                    <h2 className="text-sm font-bold text-white">Polling load</h2>
                </div>
                <button
                    onClick={() => refetch()}
                    disabled={isFetching}
                    className="rounded-md p-1 text-white/40 transition hover:bg-white/5 hover:text-white/70 disabled:opacity-40"
                    title="Refresh"
                >
                    <ArrowsClockwise weight="bold" className={`h-3.5 w-3.5 ${isFetching ? 'animate-spin' : ''}`} />
                </button>
            </div>
            <p className="mb-4 text-xs text-white/40">
                Read-only. Worker and shard counts are set by environment variables on the server and apply when its workers restart.
            </p>

            {isLoading ? (
                <p className="text-xs text-white/40">Loading...</p>
            ) : isError || !data ? (
                <p className="text-xs text-rose-300">Couldn&apos;t load the polling load.</p>
            ) : (
                <div className="space-y-5">
                    <div>
                        <h3 className="mb-1.5 text-xs font-semibold text-white/60">Workers</h3>
                        <table className="w-full text-xs">
                            <thead>
                                <tr className="text-left text-white/35">
                                    <th className="pb-1 font-normal">Queue</th>
                                    <th className="pb-1 text-right font-normal">Running / limit</th>
                                    <th className="pb-1 pl-2 text-right font-normal">Waiting</th>
                                    <th className="pb-1 pl-2 text-right font-normal">Est. wait</th>
                                    {data.memory && <th className="pb-1 pl-2 text-right font-normal">Memory</th>}
                                </tr>
                            </thead>
                            <tbody>
                                {data.pools.map((p) => (
                                    <tr key={p.queue} className="border-t border-white/[0.05]">
                                        <td className="py-1.5 text-white/70">
                                            <span className="flex items-center gap-2">
                                                <span className={`h-2 w-2 shrink-0 rounded-full ${p.behind ? DOT.warn : DOT.ok}`} title={p.behind ? 'Falling behind' : 'Keeping up'} />
                                                {QUEUE_LABEL[p.queue]}
                                            </span>
                                            {QUEUE_NOTE[p.queue] && <span className="ml-4 block text-[11px] text-white/40">{QUEUE_NOTE[p.queue]}</span>}
                                            {p.env && <span className="ml-4 block font-mono text-[10px] text-white/30 [overflow-wrap:anywhere]">{p.env}</span>}
                                        </td>
                                        <td className="py-1.5 text-right font-mono tabular-nums text-white/80">
                                            {p.running ?? '-'} / {p.configured ?? '-'}
                                        </td>
                                        <td className="py-1.5 text-right font-mono tabular-nums text-white/80">{p.waiting ?? '-'}</td>
                                        <td className="py-1.5 text-right font-mono tabular-nums text-white/80">{p.wait_seconds === null ? '-' : `${p.wait_seconds}s`}</td>
                                        {data.memory && (
                                            <td className="whitespace-nowrap py-1.5 pl-2 text-right font-mono tabular-nums text-white/80">
                                                {p.memory ? memory(p.memory.total_bytes) : '-'}
                                                {p.memory && <span className="block text-[10px] text-white/40">{memory(p.memory.average_bytes)} each</span>}
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {data.pools.some((p) => p.running === null) && <p className="mt-1 text-[11px] text-white/35">Live figures are unavailable: Horizon couldn&apos;t be reached.</p>}
                        {data.memory && (
                            <p className="mt-2 text-[11px] leading-relaxed text-white/40">
                                All {data.memory.workers} queue workers, including queues not listed here, use{' '}
                                <span className="font-mono tabular-nums text-white/70">{memory(data.memory.total_bytes)}</span>.
                                {data.memory.available_bytes !== null && (
                                    <>
                                        {' '}
                                        The server has <span className="font-mono tabular-nums text-white/70">{memory(data.memory.available_bytes)}</span> available.
                                    </>
                                )}{' '}
                                Each worker&apos;s database connection takes a little more, on the database server.
                            </p>
                        )}
                    </div>

                    <div>
                        <h3 className="mb-1.5 text-xs font-semibold text-white/60">Shards</h3>
                        <p className="text-xs text-white/70">
                            <span className="font-mono tabular-nums text-white/85">{data.shards.count}</span> shards for{' '}
                            <span className="font-mono tabular-nums text-white/85">{data.shards.devices}</span> polled devices: about{' '}
                            <span className="font-mono tabular-nums text-white/85">{data.shards.per_shard_avg}</span> each, at most{' '}
                            <span className="font-mono tabular-nums text-white/85">{data.shards.per_shard_max}</span>.
                            <span className="ml-1.5 font-mono text-[10px] text-white/30">{data.shards.env}</span>
                        </p>
                    </div>

                    <div>
                        <h3 className="mb-1.5 text-xs font-semibold text-white/60">Batches, last {Math.round(data.window_seconds / 60)} minutes</h3>
                        <ul className="space-y-2.5">
                            {data.batches.map((b) => {
                                const level = batchLevel(b);
                                const share = b.worst_ms === null ? 0 : Math.min(1, b.worst_ms / (b.interval_seconds * 1000));
                                return (
                                    <li key={b.kind} className="text-xs">
                                        <div className="flex items-center justify-between gap-3">
                                            <span className="flex items-center gap-2 text-white/70">
                                                <span className={`h-2 w-2 shrink-0 rounded-full ${DOT[level]}`} />
                                                {KIND_LABEL[b.kind]}, every {b.interval_seconds}s{b.kind === 'ping' && b.shards > 1 && `, in ${b.shards} shards`}
                                            </span>
                                            <span className="text-right text-white/45">
                                                {b.runs === 0 ? (
                                                    'no batches yet'
                                                ) : (
                                                    <>
                                                        typical <span className="font-mono tabular-nums text-white/80">{secs(b.typical_ms)}</span>, slowest{' '}
                                                        <span className="font-mono tabular-nums text-white/80">{secs(b.worst_ms)}</span>
                                                    </>
                                                )}
                                            </span>
                                        </div>
                                        <div className="mt-1 h-1 overflow-hidden rounded-full bg-white/[0.06]" title="Slowest batch as a share of the interval">
                                            <div className={`h-full rounded-full ${DOT[level]}`} style={{ width: `${share * 100}%` }} />
                                        </div>
                                        <p className="mt-1 text-[11px] text-white/40">
                                            {b.skipped_last_hour === 0
                                                ? 'None skipped in the last hour.'
                                                : `${b.skipped_last_hour} skipped in the last hour (${SKIPPED[b.kind]}`}
                                        </p>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>

                    <Recommendation rec={data.recommendation} />
                </div>
            )}
        </section>
    );
}
