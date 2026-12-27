import { useEffect, useRef, useState } from 'react';
import { pageScroll } from '../page-box.ts';
import { rowAtLine } from './scroll-day.ts';

/** How long after the last scroll the indicator stays up. */
const IDLE_MS = 500;

/** How long a fresh conversation is allowed to settle before a scroll counts as the reader's. */
const ARM_MS = 600;

/** The strip the indicator occupies, which is the room it needs when the page is not moving at all. */
const STRIP_PX = 44;

/**
 * Whether the indicator is drawn is written to the DOM in the frame it is decided, because a decision
 * routed through React state arrives a render later. What is returned is the message whose day it is, by
 * the value of the row's attribute.
 */
export function useScrollDay(
    rowAttribute: string,
    line: { current: HTMLElement | null },
    suppressed: boolean,
    pinned: () => boolean,
): { id: number | null } {
    const [id, setId] = useState<number | null>(null);
    // Refs because none of them is anything to render.
    const frame = useRef<number | null>(null);
    const idle = useRef<ReturnType<typeof setTimeout> | null>(null);
    const armed = useRef(false);
    // Read inside a frame React did not schedule, so they have to live somewhere React is not.
    const off = useRef(suppressed);
    off.current = suppressed;
    // A predicate rather than a flag: the page's own state still says foot on the first scroll away
    // from it, and a measurement booked from that same event would read the stale value.
    const foot = useRef(pinned);
    foot.current = pinned;
    // Where the page was when this last answered, which is the distance the answer is behind by.
    const seen = useRef(0);

    useEffect(() => {
        const wrapper = line.current;
        const page = pageScroll();
        const show = (state: 'up' | 'idle' | 'aside') => {
            if (wrapper !== null) {
                wrapper.dataset.day = state;
            }
        };

        const measure = () => {
            frame.current = null;
            const top = wrapper?.getBoundingClientRect().bottom;
            if (top === undefined) {
                return;
            }

            // The part of the list first, then the rows of it: to ask after a row in a part at rest makes the
            // browser lay that part out (components/chat-list.tsx).
            const parts = document.querySelectorAll('[data-chat-part]');
            const footOf = (of: ArrayLike<Element>) => (n: number) => of[n]!.getBoundingClientRect().bottom;
            const partAt = rowAtLine(parts.length, footOf(parts), top);
            const rows = partAt === null ? [] : parts[partAt]!.querySelectorAll(`[${rowAttribute}]`);
            const at = rowAtLine(rows.length, footOf(rows), top);
            const row = at === null ? undefined : rows[at];
            const owner = row?.getBoundingClientRect() ?? null;
            const headings = partAt === null
                ? []
                : [parts[partAt - 1], parts[partAt], parts[partAt + 1]].flatMap((part) => [...(part?.querySelectorAll('[data-chat-day]') ?? [])]).map((h) => h.getBoundingClientRect());

            // The band is the distance the page moved since the last frame plus the strip, so the lag
            // is measured rather than guessed at.
            const y = page.top();
            const reach = Math.abs(y - seen.current) + STRIP_PX;
            seen.current = y;

            // Two different questions: whether the heading this copies is still on screen, and
            // whether another is close enough to the strip to be overlapped by it.
            // One that is not among these is further up, as the list opens with a heading.
            const governing = owner === null ? undefined : headings.filter((h) => h.top <= owner.top).pop();
            const standingFor = owner !== null && !(governing !== undefined && governing.bottom > top && governing.top < window.innerHeight);
            const covering = headings.some((h) => h.bottom > top - reach && h.top < top + reach);

            show(!off.current && !foot.current() && standingFor && !covering ? 'up' : 'aside');
            setId(row === undefined ? null : Number(row.getAttribute(rowAttribute)));
        };

        const onScroll = () => {
            if (!armed.current) {
                return;
            }

            if (frame.current === null) {
                frame.current = requestAnimationFrame(measure);
            }

            if (idle.current !== null) {
                clearTimeout(idle.current);
            }
            idle.current = setTimeout(() => show('idle'), IDLE_MS);
        };

        const arm = setTimeout(() => {
            armed.current = true;
            // Taken at arming, not at mount: the page scrolls itself to the foot in between, and a
            // distance measured from where it started would read as one enormous frame of travel.
            seen.current = page.top();
        }, ARM_MS);
        page.source.addEventListener('scroll', onScroll, { passive: true });

        return () => {
            page.source.removeEventListener('scroll', onScroll);
            clearTimeout(arm);
            // Cleared and forgotten: a frame id left behind makes the `=== null` test above false for
            // good, since only `measure` clears it and booking it is what the test guards.
            if (frame.current !== null) {
                cancelAnimationFrame(frame.current);
                frame.current = null;
            }
            if (idle.current !== null) {
                clearTimeout(idle.current);
                idle.current = null;
            }
        };
        // The list is not closed over — `measure` re-queries the document every time — so nothing about
        // it belongs here, and both suppressions are read through refs for the same reason.
    }, [rowAttribute, line]);

    return { id };
}
