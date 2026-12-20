import { Warning } from '@phosphor-icons/react';
import { useRetentionSettings } from '../api/retentionSettings';

const card = 'min-w-0 rounded-2xl bg-white/[0.02] p-5 ring-1 ring-white/[0.06]';

/**
 * Outage and alert event retention, read-only: they're set by environment variable on purpose, so
 * they can't be changed casually here. Shows each value, the variable that sets it, and a warning
 * when outage retention is shorter than map playback.
 */
export function RetentionSection() {
    const { data: settings } = useRetentionSettings();

    return (
        <section className={card}>
            <h2 className="mb-1 text-sm font-bold text-white">Outage &amp; alert retention</h2>
            <p className="mb-4 text-xs text-white/40">Set by environment variable on the server; restart the app to change them.</p>
            <div className="space-y-4">
                {settings?.map((s) => (
                    <div key={s.key}>
                        <div className="flex items-center justify-between gap-4">
                            <span className="min-w-0 flex-1 text-sm text-white/70">{s.label}</span>
                            <span className="shrink-0 text-sm tabular-nums text-white">{s.value > 0 ? s.value : 'Keep forever'}</span>
                        </div>
                        <p className="mt-1 font-mono text-[11px] text-white/40">{s.env}={s.value}</p>
                        <p className="mt-1 text-xs leading-relaxed text-white/45">{s.note}</p>
                        {s.warning && (
                            <p className="mt-1.5 flex gap-1.5 text-xs leading-relaxed text-amber-300">
                                <Warning weight="bold" className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                <span>{s.warning}</span>
                            </p>
                        )}
                    </div>
                ))}
            </div>
        </section>
    );
}
