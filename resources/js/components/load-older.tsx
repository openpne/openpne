import { InfiniteScroll, usePage } from '@inertiajs/react';
import { type ReactNode, type RefObject, useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { useT } from '@/lib/i18n';

/** For a stream whose load may bring no row: one press then goes on until it brings some. */
interface Seek {
    /** How many rows there are so far. */
    found: number;
    /** Where the next load reads on from; the same after a load means that no page came. */
    cursor: unknown;
}

interface LoadOlderProps {
    /** The scroll prop the page received, whose metadata carries the older cursor. */
    data: string;
    /** Refreshed by every full render of the page and by nothing else, so a replaced list starts over. */
    generation: string;
    /** What the end of the stream says; the default names posts. */
    end?: string;
    /** What the button says; the default asks for more rows, which a load may not bring. */
    label?: string;
    seek?: Seek;
    children: ReactNode;
}

// Older rows only and only on request; the URL stays the head, so a reload or a share starts there.
export function LoadOlder({ data, generation, end, label, seek, children }: LoadOlderProps) {
    const t = useT();

    // A page standing as it was last seen (lib/seen-pages.ts) has its rows but not where they go on from, without which
    // Inertia's component throws. The answer brings it, with a new generation.
    if (usePage().scrollProps?.[data] === undefined) {
        return <div className="space-y-4">{children}</div>;
    }

    return (
        // Inertia puts an empty box before the rows: its gap must not add to the one above, as it does below NewPosts.
        <div className="space-y-4 *:first:mb-0">
            <InfiniteScroll
                key={generation}
                data={data}
                manual
                onlyNext
                preserveUrl
                next={({ fetch, loading, failed, hasMore }) => (
                    <Control fetch={fetch} loading={loading} failed={failed} hasMore={hasMore} label={label ?? t('Load more')} busy={t('Loading…')} end={end ?? t('No older posts.')} seek={seek} />
                )}
            >
                {children}
            </InfiniteScroll>
        </div>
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

    if (usePage().scrollProps?.[data] === undefined) {
        return children;
    }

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

type GoOn = Pick<ControlProps, 'fetch' | 'loading' | 'failed' | 'hasMore' | 'seek'>;

/** Presses again for the reader after a load that brought no row, until one does, the end, a failure or Stop. */
function useGoOn({ fetch, loading, failed, hasMore, seek }: GoOn) {
    const [from, setFrom] = useState<number | null>(null);
    const buttonRef = useRef<HTMLButtonElement>(null);
    const stopRef = useRef<HTMLButtonElement>(null);
    const askedAt = useRef<unknown>(null);
    const wasLoading = useRef(loading);

    useEffect(() => {
        const settled = wasLoading.current && !loading;
        wasLoading.current = loading;
        if (!settled || from === null) {
            return;
        }
        if (!failed && hasMore && seek?.cursor === askedAt.current) {
            // The site was updated since the page was opened: Inertia drops the answer to such a load without a word.
            window.location.reload();
        } else if (failed || !hasMore || seek?.found !== from) {
            // Stop leaves with the last load, and must not take the focus along.
            if (stopRef.current !== null && stopRef.current === document.activeElement) {
                buttonRef.current?.focus({ preventScroll: true });
            }
            setFrom(null);
        } else {
            askedAt.current = seek?.cursor;
            fetch();
        }
    }, [fetch, loading, failed, hasMore, seek, from]);

    return {
        goingOn: from !== null,
        buttonRef,
        stopRef,
        start: () => {
            setFrom(seek?.found ?? null);
            askedAt.current = seek?.cursor;
            fetch();
        },
        stop: () => {
            buttonRef.current?.focus({ preventScroll: true });
            setFrom(null);
        },
    };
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
    seek?: Seek;
}

function Control({ fetch, loading, failed, hasMore, label, busy, end, above = false, seek }: ControlProps) {
    const t = useT();
    const { goingOn, buttonRef, stopRef, start, stop } = useGoOn({ fetch, loading, failed, hasMore, seek });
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
                // Stop stands below, not beside: the second of two quick presses would land on it.
                <>
                    <Button ref={buttonRef} type="button" variant="outline" aria-busy={loading || goingOn} onClick={loading || goingOn ? undefined : start}>
                        {loading || goingOn ? busy : label}
                    </Button>
                    {goingOn && (
                        <Button ref={stopRef} type="button" variant="ghost" onClick={stop}>
                            {t('Stop')}
                        </Button>
                    )}
                </>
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
