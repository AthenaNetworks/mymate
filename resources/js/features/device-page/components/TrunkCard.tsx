import { useSetExpectedMembers } from '../../topology/api/getDeviceInterfaces';
import { pushToast } from '../../../lib/toast';
import { openDevicePage } from '../lib/location';
import { isSpare, trunkHint, trunkLabel, type Trunk } from '../lib/trunks';
import { Card } from './ui';
import type { NetworkInterface } from '../../../types';

const chip = 'rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase whitespace-nowrap ring-1';

/** A trunk's member ports, and how many of them should be up. */
export function TrunkCard({ deviceId, iface, trunk, canEdit }: { deviceId: number; iface: NetworkInterface; trunk: Trunk; canEdit: boolean }) {
    const save = useSetExpectedMembers();
    const total = trunk.members.length;
    const set = (n: number) =>
        save.mutate([{ deviceId, interfaceId: iface.id, expected: n === total ? null : n }], {
            onError: () => pushToast({ title: "Couldn't save the expected ports", tone: 'down' }),
        });

    return (
        <Card
            title="Trunk"
            right={
                <span title={trunkHint(trunk)} className={`rounded px-1.5 py-0.5 text-[10px] ring-1 ${trunk.degraded ? 'text-amber-300 ring-amber-400/30' : 'text-white/50 ring-white/10'}`}>
                    {trunkLabel(trunk)}
                </span>
            }
        >
            {total > 1 && (
                <div className="mb-4 space-y-2">
                    <p className="text-sm text-white/70">Ports expected to be up</p>
                    {canEdit ? (
                        <div className="flex flex-wrap gap-1 text-xs" role="group" aria-label="Ports expected to be up">
                            {Array.from({ length: total }, (_, k) => total - k).map((n) => (
                                <button
                                    key={n}
                                    type="button"
                                    aria-pressed={trunk.expected === n}
                                    disabled={save.isPending}
                                    onClick={() => trunk.expected !== n && set(n)}
                                    className={`rounded-full px-3 py-1 ring-1 transition-colors disabled:opacity-50 ${trunk.expected === n ? 'bg-emerald-500/15 text-emerald-200 ring-emerald-400/30' : 'text-white/55 ring-white/10 hover:text-white/85'}`}
                                >
                                    {n === total ? `All (${total})` : n}
                                </button>
                            ))}
                        </div>
                    ) : (
                        <p className="text-sm text-white/85">{trunk.expected === total ? `All (${total})` : trunk.expected}</p>
                    )}
                    <p className="text-[11px] text-white/40">
                        For a trunk that is meant to run on fewer ports than it has. That many is then normal, here and in alerts. With no
                        ports up the trunk is down, whatever is set here.
                    </p>
                </div>
            )}
            {total === 0 && <p className="text-xs text-white/40">{trunkHint(trunk)}</p>}
            <ul className="divide-y divide-white/[0.05]">
                {trunk.members.map((m) => (
                    <li key={m.id} className="flex items-center justify-between gap-3 py-1.5 text-xs">
                        <button type="button" onClick={() => openDevicePage(deviceId, m.id)} className="min-w-0 truncate text-left text-white/75 hover:text-white">
                            <span className="font-medium">{m.name}</span>
                            {m.description && <span className="ml-2 text-white/40">{m.description}</span>}
                        </button>
                        {isSpare(trunk, m) ? (
                            <span className={`${chip} bg-white/[0.04] text-white/45 ring-white/10`}>not connected</span>
                        ) : m.oper_status === 'down' ? (
                            <span className={`${chip} bg-rose-500/15 text-rose-300 ring-rose-400/25`}>down</span>
                        ) : m.oper_status === 'up' ? (
                            <span className={`${chip} bg-emerald-500/10 text-emerald-300 ring-emerald-400/20`}>up</span>
                        ) : (
                            <span className="text-white/30">-</span>
                        )}
                    </li>
                ))}
            </ul>
        </Card>
    );
}
