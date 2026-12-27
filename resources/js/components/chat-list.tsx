import { createContext, type ReactNode, use, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { rowAtLine } from '@/lib/chat/scroll-day';
import { atFoot } from '@/lib/chat/use-chat-position';
import { PAGE_BOX } from '@/lib/page-box';

/** How far beyond what is seen a part of the list is still drawn, in heights of the box. */
const REACH = '100%';

type Watch = (part: Element, tell: (near: boolean) => void) => () => void;

const Watching = createContext<Watch | null>(null);
const AtRest = createContext(false);

/** Whether this row is far from what is seen, and may leave out what only a pointer or the focus on it would show. */
export const useAtRest = (): boolean => use(AtRest);

/** What is in the reader's hands does not go from under them. */
const inUse = (part: Element): boolean => part.contains(document.activeElement) || part.querySelector('[aria-expanded="true"], [data-ack]') !== null;

/**
 * The list of a talk or a conversation, in parts ({@link ChatPart}) that rest while they are far from what is seen
 * (docs/internals/group-talk.md, "A long way back"). Roles and not `<ul>`, which takes nothing between itself and its `<li>`.
 */
export function ChatList({ children }: { children: ReactNode }) {
    const list = useRef<HTMLDivElement>(null);
    const [watch, setWatch] = useState<Watch | null>(null);

    useEffect(() => {
        const box = list.current?.closest(PAGE_BOX);
        if (box == null || typeof IntersectionObserver === 'undefined') {
            return;
        }
        const told = new WeakMap<Element, (near: boolean) => void>();
        const observer = new IntersectionObserver((entries) => entries.forEach((entry) => told.get(entry.target)?.(entry.isIntersecting)), {
            root: box,
            rootMargin: `${REACH} 0px`,
        });
        setWatch(() => (part: Element, tell: (near: boolean) => void) => {
            told.set(part, tell);
            observer.observe(part);

            return () => observer.unobserve(part);
        });

        return () => observer.disconnect();
    }, []);

    useMeasuredAgain(list);

    return (
        <Watching value={watch}>
            <div ref={list} role="list" className="pb-3">
                {children}
            </div>
        </Watching>
    );
}

/** How long the page has to stand still before the row the reader is on is noted. */
const STILL_MS = 100;

/**
 * A part at rest keeps the height it had when it was last drawn, which another width makes wrong: all are drawn once more.
 * The row in the middle stays there, noted before the width changes, as afterwards another has come to its place.
 */
function useMeasuredAgain(list: { current: HTMLElement | null }): void {
    useLayoutEffect(() => {
        const element = list.current;
        const box = element?.closest<HTMLElement>(PAGE_BOX);
        if (element == null || box == null || typeof ResizeObserver === 'undefined') {
            return;
        }
        let width = element.clientWidth;
        let frame = 0;
        let still: ReturnType<typeof setTimeout> | undefined;
        // Its distance from the middle, which a phone turned over moves too. None at the foot, which holds itself (use-foot-held.ts).
        let held: { row: Element; from: number } | null = null;
        // Where the holding itself scrolled to, which is no move of the reader's.
        let put: number | null = null;

        const middle = () => {
            const { top } = box.getBoundingClientRect();

            return top + box.clientHeight / 2;
        };
        const note = () => {
            // Told of the turn first, if one is under way.
            if (element.clientWidth !== width) {
                return;
            }
            const line = middle();
            const at = (of: HTMLCollection) => rowAtLine(of.length, (n) => of[n]!.getBoundingClientRect().bottom, line);
            const part = at(element.children);
            const rows = part === null ? null : element.children[part]!.children;
            const row = rows === null ? null : at(rows);
            held = atFoot() || rows === null || row === null ? null : { row: rows[row]!, from: rows[row]!.getBoundingClientRect().top - line };
        };
        const onScroll = () => {
            if (put !== null && Math.abs(box.scrollTop - put) < 1) {
                return;
            }
            put = null;
            clearTimeout(still);
            still = setTimeout(note, STILL_MS);
        };
        const observer = new ResizeObserver(() => {
            if (element.clientWidth === width) {
                return;
            }
            width = element.clientWidth;
            clearTimeout(still);
            element.setAttribute('data-measuring', '');
            // Not left to scroll anchoring, which Safari has none of.
            if (held?.row.isConnected) {
                box.scrollTop += held.row.getBoundingClientRect().top - middle() - held.from;
                put = box.scrollTop;
            }
            cancelAnimationFrame(frame);
            // A height is kept at the end of a frame that drew the part.
            frame = requestAnimationFrame(() => {
                frame = requestAnimationFrame(() => element.removeAttribute('data-measuring'));
            });
        });
        observer.observe(element);
        box.addEventListener('scroll', onScroll, { passive: true });
        still = setTimeout(note, STILL_MS);

        return () => {
            observer.disconnect();
            box.removeEventListener('scroll', onScroll);
            clearTimeout(still);
            cancelAnimationFrame(frame);
        };
    }, [list]);
}

/**
 * Some rows of the list. Drawn before it may rest, and again when what is in it changes, so that its height is known.
 *
 * @param of what is in it, another object when that changes
 * @param last whether it ends the list; it never rests, as Shift+Tab from the composer goes to its buttons
 */
export function ChatPart({ of, last, children }: { of: object; last: boolean; children: ReactNode }) {
    const part = useRef<HTMLDivElement>(null);
    const watch = use(Watching);
    // What it was that rests: anything else is awake.
    const [resting, setResting] = useState<object | null>(null);
    const atRest = resting === of && !last;

    useEffect(() => {
        const element = part.current;

        // Asked again for each content, and told at once where it stands.
        return element === null || watch === null ? undefined : watch(element, (near) => setResting(near || inUse(element) ? null : of));
    }, [watch, of]);

    return (
        <div ref={part} data-chat-part className={atRest ? 'chat-at-rest' : 'chat-awake'}>
            <AtRest value={atRest}>{children}</AtRest>
        </div>
    );
}
