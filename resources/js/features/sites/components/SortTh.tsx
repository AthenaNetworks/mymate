import type { ReactNode } from 'react';
import { CaretDown, CaretUp } from '@phosphor-icons/react';
import { th } from '../lib/ui';

export type Sort<Col extends string> = { col: Col; dir: 'asc' | 'desc' };

/** A column header that sorts the table by its column. */
export function SortTh<Col extends string>({
    col,
    width,
    right = false,
    sort,
    onSort,
    children,
}: {
    col: Col;
    width: string;
    /** Right-aligned, for a column of numbers. */
    right?: boolean;
    sort: Sort<Col>;
    onSort: (col: Col) => void;
    children: ReactNode;
}) {
    const active = sort.col === col;
    const Icon = active && sort.dir === 'desc' ? CaretDown : CaretUp;
    return (
        <th scope="col" className={`${th} ${width} ${right ? 'text-right' : ''}`} aria-sort={active ? (sort.dir === 'asc' ? 'ascending' : 'descending') : 'none'}>
            <button
                type="button"
                onClick={() => onSort(col)}
                className={`inline-flex items-center gap-1 uppercase tracking-wider hover:text-white ${right ? 'flex-row-reverse' : ''} ${active ? 'text-white' : ''}`}
            >
                {children}
                <Icon weight="bold" className={`h-3 w-3 ${active ? '' : 'opacity-0'}`} aria-hidden="true" />
            </button>
        </th>
    );
}
