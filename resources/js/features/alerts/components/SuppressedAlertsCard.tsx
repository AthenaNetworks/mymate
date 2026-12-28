import { StatusDot } from '../../../components/StatusDot';
import { relativeTime } from '../../../lib/relativeTime';
import { openDevicePage } from '../../device-page/lib/location';
import { useSuppressionSummary } from '../api/alertSuppressions';
import { AutoSuppressionStatus } from './AutoSuppressionStatus';

/**
 * The short version on the Alerts page: the alert suppressed devices that had alerts held most
 * recently. The total is there so a device with nothing held isn't forgotten.
 */
export function SuppressedAlertsCard({
    className,
    onDetails,
    onSettings,
    onPolicies,
}: {
    className: string;
    onDetails: () => void;
    onSettings?: () => void;
    onPolicies?: () => void;
}) {
    const { data } = useSuppressionSummary();

    return (
        <section className={className}>
            <div className="mb-3 flex items-center justify-between gap-3">
                <div>
                    <h2 className="text-sm font-bold text-white">Suppressed alerts</h2>
                    <p className="text-xs text-white/40">
                        {!data || data.total === 0
                            ? 'No alert suppressed devices.'
                            : `${data.total} device${data.total === 1 ? '' : 's'} suppressed. Alerts held in the last 24 hours:`}
                    </p>
                </div>
                <button
                    onClick={onDetails}
                    className="shrink-0 rounded-full bg-white/[0.04] px-3 py-1.5 text-xs font-medium text-white/70 ring-1 ring-white/10 hover:text-white"
                >
                    Details
                </button>
            </div>
            {data && data.devices.length > 0 && (
                <div className="space-y-1.5">
                    {data.devices.map((d) => (
                        <div key={d.id} className="flex items-center gap-2 text-xs">
                            <StatusDot status={d.device_status} />
                            <button onClick={() => openDevicePage(d.device_id)} className="min-w-0 truncate text-left text-white/75 hover:text-white hover:underline">
                                {d.device_name}
                            </button>
                            <span className="min-w-0 flex-1 truncate font-mono text-[11px] text-white/35">{d.device_ip}</span>
                            {d.source === 'flapping' && (
                                <span title="Added automatically" className="shrink-0 rounded-full bg-amber-500/10 px-2 py-0.5 text-[10px] font-semibold text-amber-300">flapping</span>
                            )}
                            <span className="shrink-0 font-semibold tabular-nums text-white">{d.held_24h}</span>
                            <span className="w-16 shrink-0 text-right text-white/35">{d.last_held_at ? relativeTime(d.last_held_at) : 'none yet'}</span>
                        </div>
                    ))}
                </div>
            )}
            <AutoSuppressionStatus className="mt-3 border-t border-white/[0.06] pt-3" onSettings={onSettings} onPolicies={onPolicies} />
        </section>
    );
}
