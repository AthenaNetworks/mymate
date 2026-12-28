import { useState, type ReactNode } from 'react';
import { MapPin } from '@phosphor-icons/react';
import { ModalShell } from '../../../components/Dialog';
import { useMaps } from '../../maps/api/maps';
import { useSitesPage } from '../../sites/api/sites';
import { useApproveCandidate, type ApprovePlacement } from '../api/approveCandidate';
import { FILLS, mapsInTreeOrder, PLACEMENTS } from '../lib/placement';
import { pushToast } from '../../../lib/toast';
import type { DiscoveryCandidate, SubnetFill, SubnetPlacement } from '../../../types';

const field =
    'w-full rounded-xl bg-white/[0.04] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none ' +
    'transition-colors duration-200 ease-fluid focus:ring-emerald-400/50 disabled:opacity-50';

/** The value every item shares, as a string, or '' when they differ (or there are none). */
function common<T>(values: (T | null | undefined)[]): string {
    const first = values[0];
    return first != null && values.every((v) => v === first) ? String(first) : '';
}

/** A candidate's starting site as a select value: its id, or 'none'. */
const siteValue = (c: DiscoveryCandidate) => (c.target_site ? String(c.target_site.id) : 'none');

/**
 * The Add dialog: where the new device(s) go on the map, and the site they're put at. It starts from each host's scan range
 * (its map, edge and fill mode); anything changed here applies to this Add only. With several
 * hosts whose ranges differ, a field can stay on "each range's own" setting.
 */
export function AddCandidatesDialog({ candidates, onClose }: { candidates: DiscoveryCandidate[]; onClose: () => void }) {
    const { data: maps } = useMaps();
    const approve = useApproveCandidate();
    const [mapSel, setMapSel] = useState(() => common(candidates.map((c) => c.target_map?.id)));
    const [edgeSel, setEdgeSel] = useState(() => common(candidates.map((c) => c.target_placement?.placement)));
    const [fillSel, setFillSel] = useState(() => common(candidates.map((c) => c.target_placement?.placement_fill)));
    const { data: sites } = useSitesPage();
    // '' = each host's range decides (only offered when they differ). Sent only when changed, so a
    // site that comes from the range is recorded as "discovery", not as picked by hand.
    const siteStart = common(candidates.map(siteValue));
    const [siteSel, setSiteSel] = useState(siteStart);
    const [done, setDone] = useState<number | null>(null); // progress while adding

    const one = candidates.length === 1;
    const busy = done !== null;
    const mixedMap = common(candidates.map((c) => c.target_map?.id)) === '';
    const mixedEdge = common(candidates.map((c) => c.target_placement?.placement)) === '';
    const mixedFill = common(candidates.map((c) => c.target_placement?.placement_fill)) === '';
    const mixedSite = siteStart === '';
    const ownLabel = one ? "Its scan range's setting" : "Each host's scan-range setting";

    async function add() {
        setDone(0);
        const override: ApprovePlacement = {
            ...(mapSel ? { map_id: Number(mapSel) } : {}),
            ...(edgeSel ? { placement: edgeSel as SubnetPlacement } : {}),
            ...(fillSel ? { placement_fill: fillSel as SubnetFill } : {}),
            ...(siteSel !== siteStart && siteSel ? { site_id: siteSel === 'none' ? null : Number(siteSel) } : {}),
        };
        // "Start a new column" is for the batch as a whole: the first device on each map starts it
        // and the rest fill down (or along) it, rather than each starting a column of its own.
        const started = new Set<string>();
        const failures: string[] = [];
        let added = 0;
        for (const c of candidates) {
            const mapKey = String(override.map_id ?? c.target_map?.id ?? 'default');
            const edge = override.placement ?? c.target_placement?.placement ?? 'right';
            const fill = override.placement_fill ?? c.target_placement?.placement_fill ?? 'gaps';
            const lineKey = `${mapKey}:${edge}`;
            const placement: ApprovePlacement = { ...override, ...(fill === 'new' && started.has(lineKey) ? { placement_fill: 'gaps' } : {}) };
            try {
                await approve.mutateAsync({ id: c.id, ...placement });
                started.add(lineKey);
                added++;
            } catch (e: unknown) {
                const msg = (e as { response?: { data?: { message?: string } } })?.response?.data?.message;
                failures.push(`${c.sysname ?? c.ip}${msg ? `: ${msg}` : ''}`);
            }
            setDone((n) => (n ?? 0) + 1);
        }
        if (failures.length > 0) {
            pushToast({
                title: one ? `Couldn't add ${candidates[0].sysname ?? candidates[0].ip}` : `Added ${added}, ${failures.length} failed`,
                detail: failures.slice(0, 3).join('; '),
                tone: 'down',
            });
        } else if (!one) {
            pushToast({ title: `Added ${added} devices`, tone: 'info' });
        }
        onClose();
    }

    return (
        <ModalShell
            icon={<MapPin weight="light" className="h-5 w-5" />}
            title={one ? `Add ${candidates[0].sysname ?? candidates[0].ip}` : `Add ${candidates.length} devices`}
            onClose={busy ? () => {} : onClose}
        >
            <form
                className="space-y-4"
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!busy) void add();
                }}
            >
                <Field label="Map">
                    <select value={mapSel} onChange={(e) => setMapSel(e.target.value)} disabled={busy} aria-label="Map" className={field}>
                        {mixedMap && <option value="">{one ? "Its scan range's map" : "Each host's scan-range map"}</option>}
                        {mapsInTreeOrder(maps ?? []).map(({ map, depth }) => (
                            <option key={map.id} value={map.id}>
                                {'  '.repeat(depth)}
                                {map.name}
                            </option>
                        ))}
                    </select>
                </Field>

                <Field label="Place">
                    <select value={edgeSel} onChange={(e) => setEdgeSel(e.target.value)} disabled={busy} aria-label="Placement on the map" className={field}>
                        {mixedEdge && <option value="">{ownLabel}</option>}
                        {PLACEMENTS.map((p) => (
                            <option key={p.value} value={p.value}>
                                {p.label}
                            </option>
                        ))}
                    </select>
                </Field>

                <Field label="Fill">
                    <select value={fillSel} onChange={(e) => setFillSel(e.target.value)} disabled={busy} aria-label="Fill mode" className={field}>
                        {mixedFill && <option value="">{ownLabel}</option>}
                        {FILLS.map((f) => (
                            <option key={f.value} value={f.value}>
                                {f.label}
                            </option>
                        ))}
                    </select>
                </Field>

                {!!sites?.length && (
                    <Field label="Site">
                        <select value={siteSel} onChange={(e) => setSiteSel(e.target.value)} disabled={busy} aria-label="Site" className={field}>
                            {mixedSite && <option value="">{"Each host's scan-range site"}</option>}
                            <option value="none">No site</option>
                            {sites.map((site) => (
                                <option key={site.id} value={site.id}>
                                    {site.name}
                                </option>
                            ))}
                        </select>
                    </Field>
                )}

                <p className="min-h-[1rem] text-xs text-white/50" aria-live="polite">
                    {busy
                        ? `Adding ${Math.min((done ?? 0) + 1, candidates.length)} of ${candidates.length}...`
                        : 'Each device takes the next free spot, clear of what is already on the map. The scan range sets the defaults.'}
                </p>

                <div className="flex items-center justify-end gap-2 pt-1">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={busy}
                        className="rounded-full px-4 py-2 text-sm font-medium text-white/60 transition-colors duration-300 ease-fluid hover:text-white/90 disabled:opacity-40"
                    >
                        Cancel
                    </button>
                    <button
                        type="submit"
                        disabled={busy}
                        autoFocus
                        className="rounded-full bg-emerald-500 px-5 py-2 text-sm font-semibold text-emerald-950 shadow-[0_8px_24px_-8px_rgba(16,185,129,0.6)] transition-all duration-300 ease-fluid hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                    >
                        {one ? 'Add' : `Add ${candidates.length}`}
                    </button>
                </div>
            </form>
        </ModalShell>
    );
}

function Field({ label, children }: { label: string; children: ReactNode }) {
    return (
        <label className="block space-y-1.5">
            <span className="block text-[10px] font-medium uppercase tracking-[0.16em] text-white/35">{label}</span>
            {children}
        </label>
    );
}
