import { ArrowsClockwise, Gauge } from '@phosphor-icons/react';
import { usePollingLoad, type PollingBatches, type PollingLoad, type PollingPool } from '../api/pollingLoad';

type Level = 'ok' | 'warn' | 'down';

const DOT: Record<Level, string> = { ok: 'bg-emerald-400', warn: 'bg-amber-400', down: 'bg-rose-400' };

const KIND_LABEL: Record<PollingBatches['kind'], string> = { interfaces: 'Interface polls', metrics: 'Device metrics' };
const QUEUE_LABEL: Record<PollingPool['queue'], string> = { poll: 'Polling', discover: 'Discovery' };

const secs = (ms: number | null) => (ms === null ? '-' : `${(ms / 1000).toFixed(ms < 10_000 ? 1 : 0)}s`);

/**
 * A batch kind's health: red when more than 5% of the batches it should have run in the last
 * hour were skipped (its shard still busy), amber on any skip or when the slowest batch takes 80%
 * or more of the interval it has to fit in.
 */
function batchLevel(b: PollingBatches, shards: number): Level {
    const expected = (shards * 3600) / b.interval_seconds;
    if (b.skipped_last_hour > expected * 0.05) return 'down';
    if (b.skipped_last_hour > 0 || (b.worst_ms ?? 0) >= b.interval_seconds * 800) return 'warn';
    return 'ok';
}

/** A pool is at its limit when every worker it may have is running and jobs are still waiting. */
const atLimit = (p: PollingPool) => p.running !== null && p.configured !== null && p.running >= p.configured && (p.waiting ?? 0) > 0;

function advice(d: PollingLoad): string[] {
    const out: string[] = [];
    const poll = d.pools.find((p) => p.queue === 'poll');
    const slow = d.batches.some((b) => batchLevel(b, d.shards.count) !== 'ok');
    if (poll && atLimit(poll)) {
        out.push(`Every polling worker is busy and jobs are waiting. Raise ${poll.env} (each worker holds a database connection).`);
    }
    if (slow) {
        out.push(`Batches are taking most of their interval, or being skipped. More shards (${d.shards.env}) make each batch smaller, as long as there are workers free to run them side by side.`);
    }
    return out;
}

/**
 * Read-only polling load for Settings > Engine: the poll and discover worker pools, the shards
 * and recent batch times, so an admin can see when the env settings need raising. Worker and
 * shard counts are set on the server (env), not here.
 */
export function PollingLoadSection() {
    const { data, isLoading, isError, refetch, isFetching } = usePollingLoad();
    const tips = data ? advice(data) : [];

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
                                    <th className="pb-1 text-right font-normal">Waiting</th>
                                    <th className="pb-1 text-right font-normal">Est. wait</th>
                                </tr>
                            </thead>
                            <tbody>
                                {data.pools.map((p) => (
                                    <tr key={p.queue} className="border-t border-white/[0.05]">
                                        <td className="py-1.5 text-white/70">
                                            <span className="flex items-center gap-2">
                                                <span className={`h-2 w-2 shrink-0 rounded-full ${atLimit(p) ? DOT.warn : DOT.ok}`} />
                                                {QUEUE_LABEL[p.queue]}
                                            </span>
                                            <span className="ml-4 font-mono text-[10px] text-white/30">{p.env}</span>
                                        </td>
                                        <td className="py-1.5 text-right font-mono tabular-nums text-white/80">
                                            {p.running ?? '-'} / {p.configured ?? '-'}
                                        </td>
                                        <td className="py-1.5 text-right font-mono tabular-nums text-white/80">{p.waiting ?? '-'}</td>
                                        <td className="py-1.5 text-right font-mono tabular-nums text-white/80">{p.wait_seconds === null ? '-' : `${p.wait_seconds}s`}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                        {data.pools.some((p) => p.running === null) && <p className="mt-1 text-[11px] text-white/35">Live figures are unavailable: Horizon couldn&apos;t be reached.</p>}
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
                                const level = batchLevel(b, data.shards.count);
                                const share = b.worst_ms === null ? 0 : Math.min(1, b.worst_ms / (b.interval_seconds * 1000));
                                return (
                                    <li key={b.kind} className="text-xs">
                                        <div className="flex items-center justify-between gap-3">
                                            <span className="flex items-center gap-2 text-white/70">
                                                <span className={`h-2 w-2 shrink-0 rounded-full ${DOT[level]}`} />
                                                {KIND_LABEL[b.kind]}, every {b.interval_seconds}s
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
                                                : `${b.skipped_last_hour} skipped in the last hour (the shard was still busy), each one a missed poll.`}
                                        </p>
                                    </li>
                                );
                            })}
                        </ul>
                    </div>

                    <p className={`rounded-xl px-3 py-2 text-xs leading-relaxed ${tips.length ? 'bg-amber-400/10 text-amber-200' : 'bg-emerald-400/10 text-emerald-200'}`}>
                        {tips.length ? tips.join(' ') : 'Polling is keeping up.'}
                    </p>
                </div>
            )}
        </section>
    );
}
