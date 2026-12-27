import { Link } from '@inertiajs/react';
import { type ReactNode, useEffect, useRef } from 'react';
import { CountPill } from '@/components/count-pill';

export type TabItem = {
    href: string;
    label: ReactNode;
    active: boolean;
    /** Trailing count (unread/pending); 0 or absent draws nothing. */
    count?: number;
    /** Phrase naming the count (":count … with new messages"); required whenever count can show. */
    countLabel?: string;
};

/** Navigation rather than a primary action, so it never takes the action slot beside a heading or at the end of the place bar. */
export function PageTabs({ ariaLabel, items }: { ariaLabel: string; items: TabItem[] }) {
    const nav = useRef<HTMLElement>(null);
    // The searches have a tab per kind. On a computer, where a row is awkward to scroll, all of them show: closer together, and on a second line if need be.
    const many = items.length > 7;
    const padding = many ? 'px-3 sm:px-2' : 'px-3 sm:px-4';
    const active = items.find((item) => item.active)?.href;

    // A row wider than the phone starts at its first tab, which would leave a later one unseen while it is the page.
    useEffect(() => {
        const row = nav.current;
        const tab = row?.querySelector<HTMLElement>('[aria-current]');
        if (row && tab) {
            const [outer, inner] = [row.getBoundingClientRect(), tab.getBoundingClientRect()];
            if (inner.left < outer.left || inner.right > outer.right) {
                row.scrollLeft += inner.left - outer.left - (outer.width - inner.width) / 2;
            }
        }
    }, [active]);

    return (
        <nav ref={nav} className={`flex gap-1 overflow-x-auto border-b border-border ${many ? 'sm:flex-wrap sm:gap-0' : ''}`} aria-label={ariaLabel}>
            {items.map((item) => (
                <Link
                    key={item.href}
                    href={item.href}
                    aria-current={item.active ? 'page' : undefined}
                    className={
                        `inline-flex min-h-11 shrink-0 items-center gap-1.5 border-b-2 py-2 ${padding} text-sm whitespace-nowrap transition-colors ` +
                        (item.active
                            ? 'border-foreground text-foreground'
                            : 'border-transparent text-muted-foreground hover:text-foreground')
                    }
                >
                    {item.label}
                    {/* The digits are hidden and the phrase joins this link's name, so it reads
                        "Joined, N … with new messages" — the count in words, once, on the link
                        itself (components/count-pill.tsx). */}
                    <CountPill count={item.count ?? 0} label={item.countLabel} />
                </Link>
            ))}
        </nav>
    );
}
