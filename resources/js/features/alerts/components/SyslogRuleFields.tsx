import { useTestSyslogRule } from '../../syslog/api/syslog';
import { SEVERITIES, severityOf } from '../../syslog/lib/severity';
import { validationMessage } from '../../../lib/apiClient';
import type { AlertPolicyParams } from '../../../types';

const input =
    'rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none focus:ring-2 focus:ring-emerald-400/60';
const numberInput = `w-24 text-right tabular-nums ${input}`;

/** "Warning and worse" etc. for a severity ceiling; 7 (debug) covers every message. */
export function severityScope(value: number): string {
    if (value >= 7) return 'Any severity';
    if (value === 0) return 'Emergency only';
    return `${severityOf(value).label} and worse`;
}

/** One-line summary of a syslog rule for the policy list. */
export function syslogRuleSummary(p: AlertPolicyParams): string[] {
    const out: string[] = [];
    if (p.pattern) out.push(p.match === 'regex' ? `Regex /${p.pattern}/` : `Contains "${p.pattern}"`);
    if ((p.severity ?? 7) < 7) out.push(severityScope(p.severity ?? 7));
    if (p.program) out.push(`Program contains "${p.program}"`);
    if ((p.min_count ?? 1) > 1) out.push(`${p.min_count} matches`);
    out.push(`Quiet ${p.quiet_minutes ?? 10} min`);
    return out;
}

/**
 * The syslog_match policy fields (FR-42): what to look for, which messages, and the burst
 * settings, plus Test pattern against the latest stored messages.
 */
export function SyslogRuleFields({ params, onChange }: { params: AlertPolicyParams; onChange: (p: AlertPolicyParams) => void }) {
    const test = useTestSyslogRule();
    const set = (patch: Partial<AlertPolicyParams>) => {
        test.reset();
        onChange({ ...params, ...patch });
    };
    const regex = params.match === 'regex';

    return (
        <>
            <div className="flex items-center gap-2">
                <select
                    aria-label="How to match"
                    className={`${input} shrink-0`}
                    value={params.match ?? 'text'}
                    onChange={(e) => set({ match: e.target.value as 'text' | 'regex' })}
                >
                    <option value="text">Contains text</option>
                    <option value="regex">Regular expression</option>
                </select>
                <input
                    aria-label="Pattern"
                    className={`${input} min-w-0 flex-1 font-mono`}
                    placeholder={regex ? '(ospf|bgp).*(down|lost)' : 'login failure'}
                    maxLength={500}
                    value={params.pattern ?? ''}
                    onChange={(e) => set({ pattern: e.target.value })}
                />
            </div>
            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>Severity</span>
                <select className={`${input} w-52`} value={params.severity ?? 7} onChange={(e) => set({ severity: Number(e.target.value) })}>
                    {SEVERITIES.map((s) => (
                        <option key={s.value} value={s.value}>
                            {severityScope(s.value)}
                        </option>
                    ))}
                </select>
            </label>
            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>
                    Program contains
                    <span className="ml-1 text-[11px] text-white/35">optional</span>
                </span>
                <input
                    className={`${input} w-52`}
                    placeholder="e.g. account"
                    maxLength={100}
                    value={params.program ?? ''}
                    onChange={(e) => set({ program: e.target.value })}
                />
            </label>
            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>Matches before alerting</span>
                <input
                    type="number"
                    min={1}
                    max={10000}
                    className={numberInput}
                    value={params.min_count ?? 1}
                    onChange={(e) => set({ min_count: Number(e.target.value) })}
                />
            </label>
            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>Quiet period (min)</span>
                <input
                    type="number"
                    min={1}
                    max={1440}
                    className={numberInput}
                    value={params.quiet_minutes ?? 10}
                    onChange={(e) => set({ quiet_minutes: Number(e.target.value) })}
                />
            </label>
            <label className="flex items-center justify-between gap-3 text-sm text-white/70">
                <span>Notify when it goes quiet</span>
                <input
                    type="checkbox"
                    className="h-4 w-4 accent-emerald-500"
                    checked={params.notify_recovery ?? false}
                    onChange={(e) => set({ notify_recovery: e.target.checked })}
                />
            </label>
            <p className="px-1 text-[11px] text-white/35">
                Text matching ignores case; a regular expression is written without slashes and ignores case too. Matches
                from the same device less than the quiet period apart are one burst, which sends one alert however many
                lines arrive, and it resolves once the device has been quiet that long. Use several matches to catch, say,
                a password-guessing run but not one mistyped password. Messages from senders that aren't a device only
                reach a policy that applies to every device.
            </p>
            <div className="flex items-center gap-2 px-1">
                <button
                    type="button"
                    disabled={!params.pattern?.trim() || test.isPending}
                    onClick={() =>
                        test.mutate({
                            pattern: params.pattern ?? '',
                            match: params.match ?? 'text',
                            severity: params.severity ?? 7,
                            program: params.program || undefined,
                        })
                    }
                    className="rounded-full px-3 py-1 text-xs text-white/70 ring-1 ring-white/15 transition hover:text-white disabled:opacity-40"
                >
                    {test.isPending ? 'Testing...' : 'Test pattern'}
                </button>
                {test.data && (
                    <span className="text-xs text-white/55" aria-live="polite">
                        {test.data.matched === 0
                            ? `No match in the latest ${test.data.scanned.toLocaleString()} messages`
                            : `Matches ${test.data.matched.toLocaleString()} of the latest ${test.data.scanned.toLocaleString()} messages`}
                    </span>
                )}
                {test.isError && (
                    <span className="text-xs text-rose-300" aria-live="polite">
                        {validationMessage(test.error) || 'Could not test that pattern'}
                    </span>
                )}
            </div>
            {test.data && test.data.examples.length > 0 && (
                <ul className="space-y-1 rounded-lg bg-black/20 p-2 font-mono text-[11px] text-white/60 ring-1 ring-white/[0.06]">
                    {test.data.examples.map((m) => (
                        <li key={m.id} className="truncate" title={m.message}>
                            <span className="text-white/35">{m.device_name ?? m.source_ip}</span> {m.message}
                        </li>
                    ))}
                </ul>
            )}
        </>
    );
}
