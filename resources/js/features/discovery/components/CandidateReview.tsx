import { useState } from 'react';
import { ArrowCounterClockwise, Check, Prohibit, CircleNotch } from '@phosphor-icons/react';
import { useCandidates } from '../api/getCandidates';
import { useApproveCandidate } from '../api/approveCandidate';
import { useIgnoreCandidate } from '../api/ignoreCandidate';
import { useRestoreCandidate } from '../api/restoreCandidate';
import { AddCandidatesDialog } from './AddCandidatesDialog';
import { useIsAdmin } from '../../auth/api/auth';
import { relativeTime } from '../../../lib/relativeTime';
import { pushToast } from '../../../lib/toast';
import type { DiscoveryCandidate, DiscoveryStatus } from '../../../types';

const credTag: Record<string, string> = {
    snmp: 'bg-sky-500/15 text-sky-300 ring-sky-400/20',
    routeros: 'bg-violet-500/15 text-violet-300 ring-violet-400/20',
    ssh: 'bg-amber-500/15 text-amber-300 ring-amber-400/25',
};

/** One tag per credential that authenticated against the host (SNMP / RouterOS / SSH). */
function CredentialTags({ candidate }: { candidate: DiscoveryCandidate }) {
    if (candidate.source === 'cmr') {
        return (
            <span
                title="Paired with the CMR controller - added ping-only; give it a credential afterwards to poll it"
                className="rounded-md bg-emerald-500/15 px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide text-emerald-300 ring-1 ring-emerald-400/25"
            >
                cmr
            </span>
        );
    }
    if (candidate.ping_only) {
        return (
            <span
                title="Answers ping but matched no credential - added ping-only (monitored by ping, not polled); give it a credential afterwards to poll it"
                className="rounded-md bg-white/10 px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide text-white/70 ring-1 ring-white/15"
            >
                ping only
            </span>
        );
    }
    const creds = candidate.matched_credentials ?? [];
    if (creds.length === 0) {
        return (
            <span className="rounded-md bg-white/5 px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide text-white/40 ring-1 ring-white/10">
                unidentified
            </span>
        );
    }
    return (
        <>
            {creds.map((c) => (
                <span
                    key={c.id}
                    title={`${c.type.toUpperCase()} credential: ${c.name}`}
                    className={`inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-[10px] font-medium ring-1 ${credTag[c.type] ?? 'bg-white/5 text-white/40 ring-white/10'}`}
                >
                    <span className="uppercase tracking-wide">{c.type}</span>
                    <span className="max-w-[7rem] truncate font-normal opacity-70">{c.name}</span>
                </span>
            ))}
        </>
    );
}

const statusBadge: Record<DiscoveryStatus, string> = {
    new: 'text-emerald-300',
    approved: 'text-white/40',
    ignored: 'text-white/30',
};

export function CandidateReview({ open, scanning }: { open: boolean; scanning?: boolean }) {
    const isAdmin = useIsAdmin();
    const [onlyNew, setOnlyNew] = useState(true);
    const status: DiscoveryStatus | undefined = onlyNew ? 'new' : undefined;
    // While a scan is running, poll faster so found devices surface near-instantly.
    const { data: candidates, isLoading } = useCandidates(status, { enabled: open, refetchMs: scanning ? 3000 : 10_000 });
    const approve = useApproveCandidate();
    const ignore = useIgnoreCandidate();
    const restore = useRestoreCandidate();
    // The Add dialog (one host, or the ticked ones), and the ticked hosts. CMR pairing has no map
    // placement to choose, so it is added straight away and can't be ticked.
    const [adding, setAdding] = useState<DiscoveryCandidate[] | null>(null);
    const [picked, setPicked] = useState<Set<number>>(new Set());
    const addable = (candidates ?? []).filter((c) => c.status === 'new' && c.source !== 'cmr');
    const pickedRows = addable.filter((c) => picked.has(c.id));
    const togglePick = (id: number) =>
        setPicked((cur) => {
            const next = new Set(cur);
            if (next.has(id)) next.delete(id);
            else next.add(id);
            return next;
        });

    function addOne(c: DiscoveryCandidate) {
        if (c.source !== 'cmr') {
            setAdding([c]);
            return;
        }
        approve.mutate(
            { id: c.id },
            {
                onError: (e: unknown) => {
                    const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
                    pushToast({ title: `Couldn't add ${c.sysname ?? c.ip}`, detail: msg, tone: 'down' });
                },
            },
        );
    }

    return (
        <section className="space-y-3">
            <div className="flex items-center justify-between px-1">
                <p className="text-[10px] font-medium uppercase tracking-[0.2em] text-white/30">
                    Review queue{candidates && candidates.length > 0 ? ` - ${candidates.length}` : ''}
                </p>
                {isAdmin && addable.length > 1 && (
                    <span className="ml-auto mr-2 flex items-center gap-2 text-[11px]">
                        <button
                            onClick={() => setPicked(pickedRows.length === addable.length ? new Set() : new Set(addable.map((c) => c.id)))}
                            className="text-white/40 transition-colors duration-300 ease-fluid hover:text-white/80"
                        >
                            {pickedRows.length === addable.length ? 'Clear' : 'Select all'}
                        </button>
                        {pickedRows.length > 0 && (
                            <button
                                onClick={() => setAdding(pickedRows)}
                                className="flex items-center gap-1 rounded-lg bg-emerald-500/90 px-2 py-0.5 font-semibold text-emerald-950 transition-all duration-300 ease-fluid hover:bg-emerald-400 active:scale-95"
                            >
                                <Check weight="bold" className="h-3 w-3" />
                                Add {pickedRows.length}
                            </button>
                        )}
                    </span>
                )}
                <div className="flex items-center gap-1 rounded-full bg-white/5 p-0.5 text-[11px] ring-1 ring-white/10">
                    {([['New', true], ['All', false]] as const).map(([label, val]) => (
                        <button
                            key={label}
                            onClick={() => setOnlyNew(val)}
                            className={
                                'rounded-full px-2.5 py-0.5 transition-colors duration-300 ease-fluid ' +
                                (onlyNew === val ? 'bg-white/10 text-white/90' : 'text-white/40 hover:text-white/70')
                            }
                        >
                            {label}
                        </button>
                    ))}
                </div>
            </div>

            {scanning && (
                <div className="flex items-center gap-2 rounded-xl bg-emerald-500/10 px-3 py-2 text-xs text-emerald-200 ring-1 ring-emerald-400/20">
                    <CircleNotch weight="bold" className="h-3.5 w-3.5 animate-spin" />
                    Scanning subnets - new devices appear here as they're found.
                </div>
            )}

            <ul className="space-y-1">
                {isLoading &&
                    [0, 1, 2].map((i) => (
                        <li key={i} className="flex items-center gap-2 rounded-xl bg-white/[0.02] px-2.5 py-3 ring-1 ring-white/[0.06]">
                            <span className="h-3 w-28 animate-pulse rounded bg-white/10" />
                            <span className="h-3 w-12 animate-pulse rounded bg-white/10" />
                        </li>
                    ))}

                {!isLoading && (candidates?.length ?? 0) === 0 && (
                    <li className="rounded-xl px-3 py-6 text-center text-xs text-white/35">
                        {scanning
                            ? 'Scanning... results will appear here.'
                            : onlyNew
                              ? 'Nothing new - run a scan to surface devices here.'
                              : 'No candidates yet.'}
                    </li>
                )}

                {candidates?.map((c) => (
                    <li
                        key={c.id}
                        className="flex items-center justify-between gap-2 rounded-xl bg-white/[0.02] px-2.5 py-2 ring-1 ring-white/[0.06]"
                    >
                        {isAdmin && addable.length > 1 && (
                            <input
                                type="checkbox"
                                checked={picked.has(c.id)}
                                disabled={c.status !== 'new' || c.source === 'cmr'}
                                onChange={() => togglePick(c.id)}
                                aria-label={`Select ${c.sysname ?? c.ip}`}
                                className={`shrink-0 accent-emerald-500 ${c.status !== 'new' || c.source === 'cmr' ? 'invisible' : ''}`}
                            />
                        )}
                        <span className="mr-auto min-w-0">
                            <span className="flex flex-wrap items-center gap-1.5">
                                <span className="truncate font-mono text-sm text-white/85">{c.ip}</span>
                                <CredentialTags candidate={c} />
                            </span>
                            <span className="block truncate text-xs text-white/40">
                                {c.ping_only ? (c.sysname ?? (c.mac ? `MAC ${c.mac}` : 'no credential matched')) : (c.sysname ?? 'unidentified')}
                                {c.source === 'cmr' && [c.board, c.mac].filter(Boolean).length > 0 ? ` - ${[c.board, c.mac].filter(Boolean).join(' ')}` : ''}
                                {c.agent ? ` - via agent ${c.agent.name ?? `#${c.agent.id}`}` : ''} - seen {relativeTime(c.last_seen)}
                            </span>
                            {c.status === 'new' && c.target_map && (
                                <span className="block truncate text-[11px] text-indigo-300/70" title="Add places it on this map by default (set per scan range; Add lets you change it)">
                                    → {c.target_map.name}
                                </span>
                            )}
                        </span>

                        {c.status === 'new' && isAdmin ? (
                            <span className="flex shrink-0 items-center gap-1">
                                <button
                                    onClick={() => addOne(c)}
                                    disabled={approve.isPending}
                                    title="Add as a device (asks where on the map)"
                                    className="flex items-center gap-1 rounded-lg bg-emerald-500/90 px-2 py-1 text-xs font-semibold text-emerald-950 transition-all duration-300 ease-fluid hover:bg-emerald-400 active:scale-95 disabled:opacity-40"
                                >
                                    <Check weight="bold" className="h-3.5 w-3.5" />
                                    Add
                                </button>
                                <button
                                    onClick={() => ignore.mutate(c.id)}
                                    disabled={ignore.isPending}
                                    title="Ignore"
                                    className="rounded-lg p-1.5 text-white/30 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-rose-400 disabled:opacity-40"
                                >
                                    <Prohibit weight="light" className="h-4 w-4" />
                                </button>
                            </span>
                        ) : c.status === 'ignored' && isAdmin ? (
                            <span className="flex shrink-0 items-center gap-2">
                                <span className={`text-[11px] capitalize ${statusBadge[c.status]}`}>{c.status}</span>
                                <button
                                    onClick={() =>
                                        restore.mutate(c.id, {
                                            onSuccess: () =>
                                                pushToast({ title: `${c.sysname ?? c.ip} is back in the queue`, detail: 'It is listed under New again.', tone: 'info' }),
                                            onError: (e: unknown) => {
                                                const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
                                                pushToast({ title: `Couldn't restore ${c.sysname ?? c.ip}`, detail: msg, tone: 'down' });
                                            },
                                        })
                                    }
                                    disabled={restore.isPending}
                                    title="Restore -> back to New, so it can be added"
                                    className="flex items-center gap-1 rounded-lg px-2 py-1 text-xs text-white/60 ring-1 ring-white/10 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-white/90 disabled:opacity-40"
                                >
                                    <ArrowCounterClockwise weight="bold" className="h-3.5 w-3.5" />
                                    Restore
                                </button>
                            </span>
                        ) : (
                            <span className={`shrink-0 text-[11px] capitalize ${statusBadge[c.status]}`}>{c.status}</span>
                        )}
                    </li>
                ))}
            </ul>

            {adding && (
                <AddCandidatesDialog
                    candidates={adding}
                    onClose={() => {
                        setAdding(null);
                        setPicked(new Set());
                    }}
                />
            )}
        </section>
    );
}
