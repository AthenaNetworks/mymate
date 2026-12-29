import { keepPreviousData, useQuery } from '@tanstack/react-query';
import { apiClient } from '../../../lib/apiClient';
import { pushToast } from '../../../lib/toast';
import { useDebounced } from '../../devices/api/getDevices';
import { useSetExpectedMembers } from '../../topology/api/getDeviceInterfaces';
import type { AlertInterfaceFilter, AlertScope, TrunkAlertPreview } from '../../../types';

const btn = 'shrink-0 rounded-lg px-2.5 py-1 text-xs text-white/75 ring-1 ring-white/15 transition-colors hover:bg-white/[0.06] hover:text-white disabled:opacity-40';

/**
 * The trunks a policy would report the moment it's saved. One that is meant to run on the ports it
 * has now can be told so here, so the policy starts quiet.
 */
export function TrunkPreview({ scope, interfaces }: { scope: AlertScope; interfaces: AlertInterfaceFilter }) {
    const key = useDebounced(JSON.stringify({ scope, params: { interfaces } }), 300);
    // A filter still being typed isn't valid yet.
    const ready = interfaces.mode !== 'match' || !!interfaces.match?.trim();
    const { data, isError } = useQuery({
        queryKey: ['trunk-alert-preview', key] as const,
        queryFn: async (): Promise<TrunkAlertPreview> => {
            const { data } = await apiClient.post<{ data: TrunkAlertPreview }>('/alert-policies/trunk-preview', JSON.parse(key));
            return data.data;
        },
        enabled: ready,
        placeholderData: keepPreviousData,
    });
    const save = useSetExpectedMembers();
    if (!ready) return null;
    if (isError) return <p className="px-1 text-[11px] text-rose-300/80">Couldn't check which trunks would fire now.</p>;
    if (!data) return <p className="px-1 text-[11px] text-white/35">Checking trunks...</p>;

    const watched = `${data.watched} ${data.watched === 1 ? 'trunk' : 'trunks'} in use`;
    if (data.faults.length === 0) {
        return <p className="px-1 text-[11px] text-white/45">{data.watched === 0 ? 'No trunks in use match.' : `Watches ${watched}. None would fire now.`}</p>;
    }
    // Only a trunk with a port up can be meant to run like this.
    const partial = data.faults.filter((f) => f.up > 0 && f.level === 'warning');
    const same = new Set(partial.map((f) => f.up)).size === 1;
    const expect = (faults: TrunkAlertPreview['faults']) =>
        save.mutate(
            faults.map((f) => ({ deviceId: f.device_id, interfaceId: f.interface_id, expected: f.up })),
            { onError: () => pushToast({ title: "Couldn't save the expected ports", tone: 'down' }) },
        );

    return (
        <div className="space-y-2.5 rounded-xl bg-amber-500/[0.06] p-3 ring-1 ring-amber-400/25">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <p className="text-sm font-medium text-amber-200">
                    Would fire now: {data.faults.length} <span className="text-[11px] font-normal text-white/45">of {watched}</span>
                </p>
                {partial.length > 1 && (
                    <button type="button" className={btn} disabled={save.isPending} onClick={() => expect(partial)}>
                        {same ? `Expect ${partial[0].up} on all ${partial.length}` : `Expect what's up now on all ${partial.length}`}
                    </button>
                )}
            </div>
            <ul className="max-h-64 space-y-2 overflow-y-auto">
                {data.faults.map((f) => (
                    <li key={f.interface_id} className="flex items-center justify-between gap-3">
                        <div className="min-w-0">
                            <p className="truncate text-sm text-white/85">{f.name}</p>
                            <p className="truncate text-[11px] text-white/45">
                                {f.device_name} · {f.level === 'critical' ? 'down' : `${f.up} of ${f.total} up`}
                                {f.expected < f.total && `, ${f.expected} expected`}
                            </p>
                        </div>
                        {partial.includes(f) && (
                            <button type="button" className={btn} disabled={save.isPending} onClick={() => expect([f])}>
                                Expect {f.up}
                            </button>
                        )}
                    </li>
                ))}
            </ul>
            {partial.length > 0 && (
                <p className="text-[11px] text-white/40">
                    If a trunk is meant to run on the ports it has now, say so here and it won't alert. This is saved on the trunk straight away, not with the policy.
                </p>
            )}
        </div>
    );
}
