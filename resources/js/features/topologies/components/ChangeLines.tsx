import { Fragment } from 'react';
import type { Change } from '../api/topologies';
import { changeText } from '../lib/changes';

/** A device's changes, one line each: the old value struck through, then the new one. */
export function ChangeLines({ changes }: { changes: Change[] }) {
    return (
        <dl className="grid grid-cols-[72px_1fr] gap-x-3 gap-y-1 text-sm">
            {changes.map((c) => {
                const t = changeText(c);
                return (
                    <Fragment key={c.key}>
                        <dt className="text-white/55">{t.label}</dt>
                        <dd className="min-w-0 break-words text-white/60">
                            {t.before && <del className="text-white/50"><span className="sr-only">was </span>{t.before}</del>}
                            {t.before && t.after && ' to '}
                            {t.after && <span className="text-emerald-300">{t.after}</span>}
                        </dd>
                    </Fragment>
                );
            })}
        </dl>
    );
}
