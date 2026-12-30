import { ArrowSquareOut } from '@phosphor-icons/react';
import { mapPath } from '../../../lib/shellStore';
import { quietBtn } from '../../sites/lib/ui';
import type { CheckedDevice } from '../api/topologies';

/** Opens a map the device is on in a new tab, with it selected: its panel there lists its links and can delete them. */
export function ViewOnMap({ device: d }: { device: CheckedDevice }) {
    if (d.maps.length === 0) return <span className="text-xs text-white/70">This device isn't on a map. To delete the link, add it to one, or open the device at the other end on a map.</span>;
    return (
        <span className="flex flex-wrap gap-1.5">
            {d.maps.map((m) => (
                <a key={m.id} href={`${mapPath(m.id, m.name)}?device=${d.id}`} target="_blank" rel="noopener" title={`View on ${m.name} in a new tab`} className={`${quietBtn} max-w-full`}>
                    <span className="truncate">{d.maps.length === 1 ? 'View on map' : m.name}</span>
                    <ArrowSquareOut className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                </a>
            ))}
        </span>
    );
}
