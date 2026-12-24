import { InfiniteScroll } from '@inertiajs/react';
import { type ReactNode, type RefObject, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';

interface LoadOlderProps {
    /** The scroll prop the page received, whose metadata carries the older cursor. */
    data: string;
    /** Refreshed by every full render of the page and by nothing else, so a replaced list starts over. */
    generation: string;
    /** What the end of the stream says; the default names posts. */
    end?: string;
    /** What the button says; the default asks for more rows, which a load may not bring. */
    label?: string;
    children: ReactNode;
}

// Older rows only and only on request; the URL stays the head, so a reload or a share starts there.
export function LoadOlder({ data, generation, end, label, children }: LoadOlderProps) {
    const t = useT();

    return (
        <InfiniteScroll
            key={generation}
            data={data}
            manual
            onlyNext
            preserveUrl
            next={({ fetch, loading, failed, hasMore }) => <Control fetch={fetch} loading={loading} failed={failed} hasMore={hasMore} label={label ?? t('Load more')} busy={t('Loading…')} end={end ?? t('No older posts.')} />}
        >
            {children}
        </InfiniteScroll>
    );
}

interface LoadBothWaysProps {
    /** The scroll prop the page received, whose metadata carries the cursors of both ends. */
    data: string;
    /** As {@link LoadOlder}'s. */
    generation: string;
    /** The element whose children are the rows: earlier ones come in above the row being read, and it is held where it was. */
    items: RefObject<HTMLElement | null>;
    earlier: { label: string; end: string };
    later: { label: string; end: string };
    children: ReactNode;
}

/** For a list read in the order it was written, which a reader enters at its end or in the middle. */
export function LoadBothWays({ data, generation, items, earlier, later, children }: LoadBothWaysProps) {
    const t = useT();

    return (
        <InfiniteScroll
            key={generation}
            data={data}
            manual
            preserveUrl
            itemsElement={items}
            previous={({ fetch, loading, failed, hasMore }) => <Control fetch={fetch} loading={loading} failed={failed} hasMore={hasMore} label={earlier.label} busy={t('Loading…')} end={earlier.end} above />}
            next={({ fetch, loading, failed, hasMore }) => <Control fetch={fetch} loading={loading} failed={failed} hasMore={hasMore} label={later.label} busy={t('Loading…')} end={later.end} />}
        >
            {children}
        </InfiniteScroll>
    );
}

interface ControlProps {
    fetch: () => void;
    loading: boolean;
    failed: boolean;
    hasMore: boolean;
    label: string;
    busy: string;
    end: string;
    /** Over the rows: the reader is further down, so the focus must not bring them here. */
    above?: boolean;
}

function Control({ fetch, loading, failed, hasMore, label, busy, end, above = false }: ControlProps) {
    const t = useT();
    const endRef = useRef<HTMLParagraphElement>(null);
    const hadMore = useRef(hasMore);
    // Only a load that reached the end has something to say; a list that fits its first page says nothing.
    const [ended, setEnded] = useState(false);

    // The button leaves with the last page; focus moves to the line that says so rather than to the body.
    useEffect(() => {
        if (hadMore.current && !hasMore) {
            setEnded(true);
        }
        hadMore.current = hasMore;
    }, [hasMore]);
    useEffect(() => {
        if (ended) {
            endRef.current?.focus({ preventScroll: above });
        }
    }, [ended, above]);

    if (!hasMore && !ended) {
        return null;
    }

    return (
        <div className="flex flex-col items-center gap-2 py-3">
            {hasMore ? (
                // Not disabled while loading: a disabled button drops keyboard focus, so a second press is ignored instead.
                <Button type="button" variant="outline" aria-busy={loading} onClick={loading ? undefined : fetch}>
                    {loading ? busy : label}
                </Button>
            ) : (
                <p ref={endRef} tabIndex={-1} role="status" className="text-sm text-muted-foreground">
                    {end}
                </p>
            )}
            {failed && (
                <p role="alert" className="text-sm text-destructive">
                    {t('Could not load. Try again.')}
                </p>
            )}
        </div>
    );
}
