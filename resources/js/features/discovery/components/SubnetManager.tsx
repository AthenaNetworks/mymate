import { useEffect, useState, type Dispatch, type FormEvent, type SetStateAction } from 'react';
import { Plus, Power, TrashSimple, MagnifyingGlass, CircleNotch, MapPin } from '@phosphor-icons/react';
import { useApplySubnetSite, useSubnetSiteDevices } from '../api/subnetSite';
import { useSitesPage, type SiteRow } from '../../sites/api/sites';
import { pushToast } from '../../../lib/toast';
import { useQueryClient } from '@tanstack/react-query';
import { useSubnets } from '../api/getSubnets';
import { useCreateSubnet } from '../api/createSubnet';
import { useUpdateSubnet } from '../api/updateSubnet';
import { useDeleteSubnet } from '../api/deleteSubnet';
import { useScanSubnet } from '../api/scanSubnet';
import { candidateKeys } from '../api/getCandidates';
import { useAgents } from '../../settings/api/agents';
import { useIsAdmin } from '../../auth/api/auth';
import { relativeTime } from '../../../lib/relativeTime';
import { useMaps } from '../../maps/api/maps';
import { defaultMapOf, FILLS, mapsInTreeOrder, PLACEMENTS } from '../lib/placement';
import type { NetworkMap, Subnet, SubnetFill, SubnetPlacement } from '../../../types';

const field =
    'w-full rounded-xl bg-white/[0.03] px-3 py-2 text-sm text-white ring-1 ring-white/10 outline-none ' +
    'transition duration-300 ease-fluid placeholder:text-white/30 focus:bg-white/[0.05] focus:ring-2 focus:ring-emerald-400/60';

/**
 * The "where do added devices go" pickers, shared by the add form and a range's editor. They are
 * the defaults the Add dialog starts from; it can change them for each Add.
 */
function PlacementFields({
    mapId,
    placement,
    fill,
    onMap,
    onPlacement,
    onFill,
    maps,
    disabled,
}: {
    mapId: number | null;
    placement: SubnetPlacement;
    fill: SubnetFill;
    onMap: (id: number | null) => void;
    onPlacement: (p: SubnetPlacement) => void;
    onFill: (f: SubnetFill) => void;
    maps: NetworkMap[];
    disabled?: boolean;
}) {
    const defaultMap = defaultMapOf(maps);
    return (
        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
            <select
                value={mapId ?? ''}
                disabled={disabled}
                onChange={(e) => onMap(e.target.value ? Number(e.target.value) : null)}
                title="The map a device added from this range goes on"
                aria-label="Add devices to map"
                className={field}
            >
                <option value="">Add to the default map{defaultMap ? ` (${defaultMap.name})` : ''}</option>
                {mapsInTreeOrder(maps).map(({ map, depth }) => (
                    <option key={map.id} value={map.id}>
                        {'\u00a0\u00a0'.repeat(depth)}Add to {map.name}
                    </option>
                ))}
            </select>
            <select
                value={placement}
                disabled={disabled}
                onChange={(e) => onPlacement(e.target.value as SubnetPlacement)}
                title="Where on that map: the next free spot along this edge of the existing cards"
                aria-label="Placement on the map"
                className={field}
            >
                {PLACEMENTS.map((p) => (
                    <option key={p.value} value={p.value}>
                        {p.label}
                    </option>
                ))}
            </select>
            <select
                value={fill}
                disabled={disabled}
                onChange={(e) => onFill(e.target.value as SubnetFill)}
                title="Fill gaps in the outermost column/row of cards, or start a new one beyond everything on the map"
                aria-label="Fill mode"
                className={`${field} sm:col-span-2`}
            >
                {FILLS.map((f) => (
                    <option key={f.value} value={f.value}>
                        {f.label}
                    </option>
                ))}
            </select>
        </div>
    );
}

/** The site devices added from a range are put at (none = they stay at no site). */
function SiteField({ siteId, onSite, sites, disabled }: { siteId: number | null; onSite: (id: number | null) => void; sites: SiteRow[]; disabled?: boolean }) {
    return (
        <select
            value={siteId ?? ''}
            disabled={disabled}
            onChange={(e) => onSite(e.target.value ? Number(e.target.value) : null)}
            title="The site a device added from this range is put at. A more specific range with its own site wins."
            aria-label="Put devices at site"
            className={field}
        >
            <option value="">Don't put them at a site</option>
            {sites.map((site) => (
                <option key={site.id} value={site.id}>
                    Put them at {site.name}
                </option>
            ))}
        </select>
    );
}

/**
 * For a range with a site: how many of the devices already in it have no site, and a button to
 * put them there. Devices at another site, or taken off one by hand, are left alone.
 */
function ExistingDevices({ subnet, siteName }: { subnet: Subnet; siteName: string }) {
    const { data, isLoading } = useSubnetSiteDevices(subnet.id, subnet.site_id, true);
    const apply = useApplySubnetSite();
    if (isLoading || !data) return <p className="px-1 text-[11px] text-white/35">Counting the devices already in this range…</p>;
    const left = [
        data.elsewhere ? `${data.elsewhere} at another site` : '',
        data.by_hand ? `${data.by_hand} taken off a site by hand` : '',
    ].filter(Boolean).join(', ');
    return (
        <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white/[0.03] px-3 py-2 ring-1 ring-white/10">
            <p className="text-[11px] text-white/55">
                {data.would_move
                    ? `${data.would_move} device${data.would_move === 1 ? '' : 's'} already in this range ${data.would_move === 1 ? 'is' : 'are'} at no site.`
                    : 'Every device already in this range is at a site, or none are in it.'}
                {left ? ` Left alone: ${left}.` : ''}
            </p>
            {data.would_move > 0 && (
                <button
                    type="button"
                    disabled={apply.isPending}
                    onClick={() =>
                        apply.mutate(subnet.id, {
                            onSuccess: (r) => pushToast({ title: `Put ${r.moved} device${r.moved === 1 ? '' : 's'} at ${siteName}`, tone: 'info' }),
                            onError: () => pushToast({ title: "Couldn't put the devices at the site", tone: 'down' }),
                        })
                    }
                    className="rounded-full bg-emerald-500/15 px-3 py-1 text-[11px] font-medium text-emerald-200 ring-1 ring-emerald-400/30 transition hover:bg-emerald-500/25 disabled:opacity-40"
                >
                    Put them at {siteName}
                </button>
            )}
        </div>
    );
}

/**
 * Scan-range manager. `scanning` is owned by the parent (DiscoveryView) so the
 * review queue can show a banner too. We map subnet id -> its `last_scanned_at` at
 * scan-start and clear the flag once that timestamp advances (sweep finished); a
 * 90s fallback covers a stack with no scan worker running.
 */
export function SubnetManager({
    scanning,
    setScanning,
}: {
    scanning: Record<number, string | null>;
    setScanning: Dispatch<SetStateAction<Record<number, string | null>>>;
}) {
    const isAdmin = useIsAdmin();
    const qc = useQueryClient();
    const anyScanning = Object.keys(scanning).length > 0;
    const { data: subnets } = useSubnets({ refetchInterval: anyScanning ? 2500 : false });
    const create = useCreateSubnet();
    const update = useUpdateSubnet();
    const remove = useDeleteSubnet();
    const scan = useScanSubnet();
    const { data: agents } = useAgents();
    const [cidr, setCidr] = useState('');
    const [label, setLabel] = useState('');
    const [agentId, setAgentId] = useState<number | null>(null);
    const [mapId, setMapId] = useState<number | null>(null);
    const [siteId, setSiteId] = useState<number | null>(null);
    const [placement, setPlacement] = useState<SubnetPlacement>('right');
    const [fill, setFill] = useState<SubnetFill>('gaps');
    const [editing, setEditing] = useState<number | null>(null); // range whose map settings are open
    const { data: maps } = useMaps();
    const { data: sites } = useSitesPage();
    const siteName = (id: number | null) => (id === null ? null : sites?.find((x) => x.id === id)?.name ?? null);
    const mapName = (id: number | null) => (id === null ? null : maps?.find((m) => m.id === id)?.name ?? null);
    const agentName = (id: number | null) => agents?.find((a) => a.id === id)?.name;

    // A scanning subnet whose last_scanned_at has advanced has finished its sweep.
    useEffect(() => {
        if (!subnets) return;
        const done = subnets.filter((s) => s.id in scanning && s.last_scanned_at !== scanning[s.id]);
        if (done.length === 0) return;
        setScanning((prev) => {
            const next = { ...prev };
            for (const s of done) delete next[s.id];
            return next;
        });
        qc.invalidateQueries({ queryKey: candidateKeys.all });
    }, [subnets, scanning, setScanning, qc]);

    function submit(e: FormEvent) {
        e.preventDefault();
        if (!cidr.trim()) return;
        create.mutate(
            { cidr: cidr.trim(), label: label.trim() || null, agent_id: agentId, map_id: mapId, site_id: siteId, placement, placement_fill: fill },
            { onSuccess: () => { setCidr(''); setLabel(''); setAgentId(null); setMapId(null); setSiteId(null); setPlacement('right'); setFill('gaps'); } },
        );
    }

    function startScan(s: Subnet) {
        setScanning((prev) => ({ ...prev, [s.id]: s.last_scanned_at }));
        scan.mutate(s.id);
        window.setTimeout(() => {
            setScanning((prev) => {
                if (!(s.id in prev)) return prev;
                const next = { ...prev };
                delete next[s.id];
                return next;
            });
        }, 90_000);
    }

    return (
        <section className="space-y-3">
            <p className="text-[10px] font-medium uppercase tracking-[0.2em] text-white/30">Scan ranges</p>

            {isAdmin && (
            <form onSubmit={submit} className="space-y-2">
                <input value={cidr} onChange={(e) => setCidr(e.target.value)} placeholder="CIDR - e.g. 10.80.111.0/24" className={field} />
                <div className="flex gap-2">
                    <input value={label} onChange={(e) => setLabel(e.target.value)} placeholder="Label (optional)" className={field} />
                    <button
                        type="submit"
                        disabled={create.isPending || !cidr.trim()}
                        title="Add subnet"
                        className="flex shrink-0 items-center gap-1.5 rounded-xl bg-emerald-500 px-4 text-sm font-semibold text-emerald-950 transition-all duration-300 ease-fluid hover:bg-emerald-400 active:scale-[0.98] disabled:opacity-40"
                    >
                        <Plus weight="bold" className="h-4 w-4" />
                    </button>
                </div>
                {agents && agents.length > 0 && (
                    <select
                        value={agentId ?? ''}
                        onChange={(e) => setAgentId(e.target.value ? Number(e.target.value) : null)}
                        title="Where to scan this range from"
                        className={field}
                    >
                        <option value="">Scan centrally (from this server)</option>
                        {agents.map((a) => (
                            <option key={a.id} value={a.id}>
                                Scan via agent: {a.name}
                            </option>
                        ))}
                    </select>
                )}
                <PlacementFields
                    mapId={mapId}
                    placement={placement}
                    fill={fill}
                    onMap={setMapId}
                    onPlacement={setPlacement}
                    onFill={setFill}
                    maps={maps ?? []}
                />
                {!!sites?.length && <SiteField siteId={siteId} onSite={setSiteId} sites={sites} />}
                {create.isError && <p className="px-1 text-xs text-rose-400/90">Couldn't add - enter a valid IPv4 CIDR (and not a duplicate).</p>}
            </form>
            )}

            <ul className="space-y-1">
                {subnets?.length === 0 && (
                    <li className="rounded-xl px-3 py-2 text-xs text-white/35">No ranges yet - add one to start discovering.</li>
                )}
                {subnets?.map((s) => {
                    const isScanning = s.scanning || s.id in scanning;
                    return (
                        <li key={s.id} className="rounded-xl transition-colors duration-300 ease-fluid hover:bg-white/[0.04]">
                        <div className="group flex items-center justify-between gap-2 px-2.5 py-2">
                            <span className="min-w-0">
                                <span className="block truncate font-mono text-sm text-white/85">{s.cidr}</span>
                                <span className="block truncate text-xs">
                                    {s.label ? <span className="text-white/35">{s.label} - </span> : null}
                                    {s.agent_id ? <span className="text-sky-300/70">via {agentName(s.agent_id) ?? 'agent'} - </span> : null}
                                    {mapName(s.map_id) ? <span className="text-indigo-300/70">→ {mapName(s.map_id)} - </span> : null}
                                    {siteName(s.site_id) ? <span className="text-emerald-300/70">at {siteName(s.site_id)} - </span> : null}
                                    {isScanning ? (
                                        <span className="text-emerald-300/80">scanning...</span>
                                    ) : (
                                        <span className="text-white/35">scanned {relativeTime(s.last_scanned_at)}</span>
                                    )}
                                </span>
                            </span>
                            {isAdmin && (
                            <span className="flex shrink-0 items-center gap-0.5">
                                <button
                                    onClick={() => startScan(s)}
                                    disabled={isScanning || !s.enabled}
                                    title={s.enabled ? 'Scan now' : 'Enable to scan'}
                                    className="rounded-lg p-1.5 text-white/40 transition-colors duration-300 ease-fluid hover:bg-white/5 hover:text-emerald-300 disabled:opacity-40 disabled:hover:bg-transparent"
                                >
                                    {isScanning ? (
                                        <CircleNotch weight="bold" className="h-4 w-4 animate-spin text-emerald-300" />
                                    ) : (
                                        <MagnifyingGlass weight="light" className="h-4 w-4" />
                                    )}
                                </button>
                                <button
                                    onClick={() => update.mutate({ id: s.id, enabled: !s.enabled })}
                                    title={s.enabled ? 'Enabled - click to pause' : 'Paused - click to enable'}
                                    className={
                                        'rounded-lg p-1.5 transition-colors duration-300 ease-fluid ' +
                                        (s.enabled
                                            ? 'text-emerald-400 hover:bg-emerald-400/10'
                                            : 'text-white/25 hover:bg-white/5 hover:text-white/60')
                                    }
                                >
                                    <Power weight={s.enabled ? 'fill' : 'light'} className="h-4 w-4" />
                                </button>
                                <button
                                    onClick={() => setEditing((cur) => (cur === s.id ? null : s.id))}
                                    title="Where devices added from this range go: map and site"
                                    aria-expanded={editing === s.id}
                                    className={
                                        'rounded-lg p-1.5 transition-colors duration-300 ease-fluid hover:bg-white/5 ' +
                                        (editing === s.id ? 'text-indigo-300' : 'text-white/40 hover:text-indigo-300')
                                    }
                                >
                                    <MapPin weight="light" className="h-4 w-4" />
                                </button>
                                <button
                                    onClick={() => remove.mutate(s.id)}
                                    title="Delete subnet"
                                    className="rounded-lg p-1.5 text-white/40 opacity-100 transition-all duration-300 ease-fluid hover:bg-white/5 hover:text-rose-400 lg:text-white/30 lg:opacity-0 lg:group-hover:opacity-100"
                                >
                                    <TrashSimple weight="light" className="h-4 w-4" />
                                </button>
                            </span>
                            )}
                        </div>
                        {isAdmin && editing === s.id && (
                            <div className="space-y-1.5 px-2.5 pb-2.5">
                                <p className="text-[11px] text-white/40">Devices added from this range go:</p>
                                <PlacementFields
                                    mapId={s.map_id}
                                    placement={s.placement}
                                    fill={s.placement_fill}
                                    onMap={(id) => update.mutate({ id: s.id, map_id: id })}
                                    onPlacement={(p) => update.mutate({ id: s.id, placement: p })}
                                    onFill={(f) => update.mutate({ id: s.id, placement_fill: f })}
                                    maps={maps ?? []}
                                    disabled={update.isPending}
                                />
                                {!!sites?.length && (
                                    <SiteField siteId={s.site_id} onSite={(id) => update.mutate({ id: s.id, site_id: id })} sites={sites} disabled={update.isPending} />
                                )}
                                {s.site_id !== null && siteName(s.site_id) && <ExistingDevices subnet={s} siteName={siteName(s.site_id)!} />}
                            </div>
                        )}
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
