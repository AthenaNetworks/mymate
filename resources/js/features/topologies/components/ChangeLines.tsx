import { Fragment } from 'react';
import type { Change } from '../api/topologies';
import { changePlaces, parentFirst } from '../lib/changes';
import { placeText, type Place } from '../lib/tree';
import { DeviceLink, Ip } from './DeviceLink';
import { Hits } from './Hits';

/** A device's changes, one line each: the old value struck through, then the new one. `links`: the devices named open their page. */
export function ChangeLines({ changes, links = false }: { changes: Change[]; links?: boolean }) {
    const text = (p: Place) => {
        const name = p.device && <Hits text={p.device.name} whole={placeText(p)} from={p.before.length} />;
        return (
            <>
                {p.before}
                {p.device && links ? <DeviceLink id={p.device.id} className="hover:underline">{name}</DeviceLink> : name}
                {p.device ? <Hits text={p.after} whole={placeText(p)} from={p.before.length + p.device.name.length} /> : p.after}
            </>
        );
    };
    const ip = (p: Place) => p.device?.mgmt_ip && <> <Ip ip={p.device.mgmt_ip} /></>;
    return (
        <dl className="grid grid-cols-[72px_1fr] gap-x-3 gap-y-1 text-sm">
            {parentFirst(changes).map((c) => {
                const { label, before, after } = changePlaces(c);
                return (
                    <Fragment key={c.key}>
                        <dt className="text-white/55">{label}</dt>
                        <dd className="min-w-0 break-words text-white/60">
                            {before && <><del className="text-white/50"><span className="sr-only">was </span>{text(before)}</del>{ip(before)}</>}
                            {before && after && ' to '}
                            {after && <span className="inline-block max-w-full"><span className="text-emerald-300">{text(after)}</span>{ip(after)}</span>}
                        </dd>
                    </Fragment>
                );
            })}
        </dl>
    );
}
