import type { ReactNode } from 'react';
import { fmtDuration } from '../../device-page/lib/format';
import type { OutageSummary } from '../api/outageInsights';

/** "45s", "6m 40s", "3h 41m", "2d 4h": seconds stay while they matter. */
export function fmtSpan(s: number | null): string {
    if (s === null) return '–';
    if (s < 60) return `${s}s`;
    if (s < 3600) return `${Math.floor(s / 60)}m ${s % 60}s`;
    return fmtDuration(s);
}

/**
 * The Outages page's tiles, as on the Availability pages: outages, down now, time to recover,
 * downtime and the device with the most outages, all within the page's filters. A tile that can
 * narrow the page is a button: Down now shows the ongoing ones, Downtime and Most outages open
 * By device in that order, Outages goes back to the list.
 */
export function OutageTiles({
    data,
    showReboots,
    onOutages,
    onDownNow,
    onDowntime,
    onMost,
}: {
    data: OutageSummary | undefined;
    showReboots: boolean;
    onOutages: () => void;
    onDownNow: () => void;
    onDowntime: () => void;
    onMost: () => void;
}) {
    if (!data) return <div className="h-[86px] animate-pulse rounded-2xl bg-white/[0.02] ring-1 ring-white/[0.06]" />;
    const s = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`;
    return (
        <div className="grid grid-cols-2 gap-2.5 lg:grid-cols-5">
            <TileButton label="Outages" value={data.outages} onClick={onOutages} title="List them">
                {data.devices > 0 && `across ${s(data.devices, 'device')}`}
                {data.parent_down > 0 && ` · ${data.parent_down} parent down`}
            </TileButton>
            <TileButton label="Down now" value={data.down_now} tone={data.down_now > 0 ? 'text-rose-300' : 'text-white'} onClick={onDownNow} title="Show only what's still down">
                {data.longest_down ? (
                    <>
                        {data.longest_down.name} for {fmtSpan(data.longest_down.down_s)}
                        {data.down_now > 1 && ', longest'}
                    </>
                ) : (
                    'nothing down'
                )}
                {(data.paused_down ?? 0) > 0 && ` · ${data.paused_down} paused`}
            </TileButton>
            <TileButton label="Time to recover" value={fmtSpan(data.recover_median_s)}>
                {data.recover_median_s === null ? 'nothing resolved yet' : `median · 90% back within ${fmtSpan(data.recover_p90_s)}`}
            </TileButton>
            <TileButton label="Downtime" value={data.downtime_s > 0 ? fmtDuration(data.downtime_s) : '–'} onClick={onDowntime} title="By device, most downtime first">
                summed over devices
                {showReboots && data.reboots > 0 && (
                    <>
                        {' · '}
                        {s(data.reboots, 'reboot')}
                        {data.reboots_silent > 0 && <span className="text-amber-200/80">, {data.reboots_silent} not seen down</span>}
                    </>
                )}
            </TileButton>
            <TileButton
                label="Most outages"
                value={<span className="block truncate text-base sm:text-xl">{data.most ? data.most.name : '–'}</span>}
                tone={data.most?.flapping ? 'text-amber-300' : 'text-white'}
                onClick={data.most ? onMost : undefined}
                title="By device, most outages first"
            >
                {data.most && (
                    <>
                        {s(data.most.outages, 'outage')}
                        {data.most.flapping && <span className="text-amber-200/80">: flapping</span>}
                        {data.flapping > 1 && ` · ${data.flapping} devices flapping`}
                    </>
                )}
            </TileButton>
        </div>
    );
}

function TileButton({ label, value, tone = 'text-white', onClick, title, children }: { label: string; value: ReactNode; tone?: string; onClick?: () => void; title?: string; children?: ReactNode }) {
    const body = (
        <>
            <p className="text-[10px] font-medium uppercase tracking-wider text-white/45">{label}</p>
            <p className={`mt-1 min-w-0 text-xl font-semibold tabular-nums sm:text-2xl ${tone}`}>{value}</p>
            {children && <p className="mt-0.5 truncate text-[11px] text-white/45">{children}</p>}
        </>
    );
    const cls = 'min-w-0 rounded-2xl bg-white/[0.02] px-4 py-3 text-left ring-1 ring-white/[0.06]';
    return onClick ? (
        <button type="button" onClick={onClick} title={title} className={`${cls} transition-colors hover:bg-white/[0.04] hover:ring-white/15`}>
            {body}
        </button>
    ) : (
        <div className={cls}>{body}</div>
    );
}
