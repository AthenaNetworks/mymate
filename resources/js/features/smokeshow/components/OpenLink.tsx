import type { AnchorHTMLAttributes } from 'react';

/** A real link, so Ctrl+click, middle click and the browser's own menu open it in a new tab. A plain click runs `onOpen` here instead. */
export function OpenLink({ onOpen, ...rest }: { href: string; onOpen: () => void } & Omit<AnchorHTMLAttributes<HTMLAnchorElement>, 'href' | 'onClick'>) {
    return (
        <a
            {...rest}
            onClick={(e) => {
                if (e.ctrlKey || e.metaKey || e.shiftKey) return; // a new tab or window, as for any link
                e.preventDefault();
                onOpen();
            }}
        />
    );
}
