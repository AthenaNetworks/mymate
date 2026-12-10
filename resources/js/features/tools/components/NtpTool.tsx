import { useState } from 'react';
import { lookupError, useNtpCheck, type NtpSample } from '../api/tools';
import { ToolCard, primaryBtn, inputCls, ErrorStrip, Stat, th, td, fmtMs } from './shared';

/** A signed offset, e.g. "+1.2 ms" / "-340 ms". */
function fmtOffset(ms: number): string {
    return `${ms >= 0 ? '+' : '-'}${fmtMs(Math.abs(ms))} ms`;
}

/** Over 100 ms off is worth a look, over a second is wrong. */
function offsetTone(ms: number): string {
    const a = Math.abs(ms);
    if (a >= 1000) return 'text-rose-300';
    if (a >= 100) return 'text-amber-300';
    return 'text-emerald-300';
}

function fmtSeconds(s: number): string {
    if (s >= 1) return `${s} s`;
    if (s >= 0.001) return `${(s * 1000).toFixed(3).replace(/\.?0+$/, '')} ms`;
    return `${(s * 1e6).toFixed(2).replace(/\.?0+$/, '')} µs`;
}

function Details({ s }: { s: NtpSample }) {
    const rows: [string, string][] = [
        ['Reference', s.stratum <= 1 ? `${s.reference} (its own clock source)` : `${s.reference} (the server it follows)`],
        ['Leap indicator', s.leap],
        ['Root delay', `${fmtMs(s.root_delay_ms)} ms`],
        ['Root dispersion', `${fmtMs(s.root_dispersion_ms)} ms`],
        ['Poll interval', fmtSeconds(s.poll_s)],
        ['Precision', fmtSeconds(s.precision_s)],
        ['NTP version', String(s.version)],
        ['Server time', s.server_time ?? '-'],
        ['Last set from its reference', s.reference_time ?? '-'],
    ];
    return (
        <dl className="mt-3 grid grid-cols-1 gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2">
            {rows.map(([k, v]) => (
                <div key={k} className="flex justify-between gap-3 border-b border-white/[0.04] pb-1.5">
                    <dt className="text-white/40">{k}</dt>
                    <dd className={`text-right font-mono ${k === 'Leap indicator' && v === 'not synchronised' ? 'text-rose-300' : 'text-white/80'}`}>{v}</dd>
                </div>
            ))}
        </dl>
    );
}

/**
 * NTP check (FR-44): three SNTP queries to a time server, and what it says about itself, with its
 * offset from this server's clock and the round trip. The best sample is the one with the
 * lowest round trip.
 */
export function NtpTool() {
    const [target, setTarget] = useState('');
    const check = useNtpCheck();
    const r = check.data;
    const best = r?.best ?? null;

    function onGo(): void {
        const t = target.trim();
        if (t !== '') check.mutate(t);
    }

    return (
        <ToolCard title="NTP check" description="Query a time server: its stratum, where it gets the time, and how far its clock is from this server's.">
            <div className="flex flex-wrap items-end gap-3">
                <div className="min-w-[16rem] flex-1">
                    <label className="mb-1 block text-[10px] uppercase tracking-[0.16em] text-white/35">Time server</label>
                    <input
                        className={inputCls}
                        placeholder="pool.ntp.org  or  a router's IP"
                        value={target}
                        onChange={(e) => setTarget(e.target.value)}
                        onKeyDown={(e) => e.key === 'Enter' && onGo()}
                        spellCheck={false}
                        autoComplete="off"
                    />
                </div>
                <button onClick={onGo} className={primaryBtn} disabled={check.isPending || target.trim() === ''}>
                    {check.isPending ? 'Checking...' : 'Check'}
                </button>
            </div>

            {check.isError && (
                <div className="mt-3">
                    <ErrorStrip>{lookupError(check.error, 'Check failed. Try again.')}</ErrorStrip>
                </div>
            )}

            {r && !r.answered && (
                <div className="mt-3">
                    <ErrorStrip>{r.error}</ErrorStrip>
                </div>
            )}

            {r && best && (
                <>
                    {best.kiss ? (
                        <div className="mt-4">
                            <ErrorStrip>
                                {r.address} refused: <span className="font-mono">{best.kiss.code}</span>, {best.kiss.meaning}.
                            </ErrorStrip>
                        </div>
                    ) : (
                        <>
                            <div className="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
                                <Stat label="Offset" value={fmtOffset(best.offset_ms)} tone={offsetTone(best.offset_ms)} />
                                <Stat label="Round trip" value={`${fmtMs(best.delay_ms)} ms`} />
                                <Stat label="Stratum" value={best.stratum} tone={best.stratum >= 16 ? 'text-rose-300' : undefined} />
                                <Stat label="Reference" value={best.reference} />
                            </div>
                            <Details s={best} />
                        </>
                    )}

                    {r.samples.length > 1 && (
                        <div className="mt-4 overflow-x-auto">
                            <table className="w-full">
                                <thead>
                                    <tr>
                                        <th className={th}>Sample</th>
                                        <th className={th}>Offset</th>
                                        <th className={th}>Round trip</th>
                                        <th className={th}>Stratum</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {r.samples.map((s, i) => (
                                        <tr key={i} className="border-t border-white/[0.04]">
                                            <td className={`${td} text-white/45`}>{i + 1}</td>
                                            <td className={`${td} ${offsetTone(s.offset_ms)}`}>{fmtOffset(s.offset_ms)}</td>
                                            <td className={`${td} text-white/75`}>{fmtMs(s.delay_ms)} ms</td>
                                            <td className={`${td} text-white/75`}>{s.stratum}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <p className="mt-3 text-[11px] text-white/30">
                        {r.address !== r.host && <>{r.host} is {r.address}. </>}
                        The offset is measured against this server's own clock, so it is only as good as this server's time.
                    </p>
                </>
            )}
        </ToolCard>
    );
}
