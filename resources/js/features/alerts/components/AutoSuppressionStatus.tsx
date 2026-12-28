import { useSuppressionSummary } from '../api/alertSuppressions';

const link = 'shrink-0 text-white/70 underline underline-offset-2 hover:text-white';

/** "2 hours", "1 hour", "90 minutes". */
function duration(minutes: number): string {
    const [n, unit] = minutes % 60 === 0 ? [minutes / 60, 'hour'] : [minutes, 'minute'];
    return `${n} ${unit}${n === 1 ? '' : 's'}`;
}

/**
 * Whether flapping devices are alert suppressed by themselves. Amber when it's switched on but no
 * policy can trigger it, which nothing else would tell you. The links are for admins.
 */
export function AutoSuppressionStatus({
    className,
    detailed = false,
    onSettings,
    onPolicies,
}: {
    className: string;
    detailed?: boolean; // also say when it ends
    onSettings?: () => void;
    onPolicies?: () => void;
}) {
    const { data } = useSuppressionSummary();
    if (!data) return null;
    const { enabled, working, quiet_minutes } = data.automatic;
    const stuck = enabled && !working;

    return (
        <div className={`flex items-center gap-2 text-xs text-white/60 ${className}`}>
            <span className={`h-1.5 w-1.5 shrink-0 rounded-full ${stuck ? 'bg-amber-400' : enabled ? 'bg-emerald-400' : 'bg-white/25'}`} />
            <span className="min-w-0 flex-1">
                {stuck ? (
                    <>
                        <span className="font-semibold text-amber-300">Automatic suppression is on, but can't work:</span> no connection health policy is active
                    </>
                ) : enabled ? (
                    <>
                        <span className="font-semibold text-white/90">Automatic suppression is on</span> for flapping devices
                        {detailed && `. Ends after ${duration(quiet_minutes)} without a drop.`}
                    </>
                ) : (
                    'Automatic suppression is off'
                )}
            </span>
            {stuck && onPolicies && <button type="button" onClick={onPolicies} className={link}>Policies</button>}
            {!stuck && onSettings && (detailed || !enabled) && (
                <button type="button" onClick={onSettings} className={link}>{enabled ? 'Change' : 'Turn on'}</button>
            )}
        </div>
    );
}
