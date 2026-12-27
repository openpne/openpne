import { useEffect, useLayoutEffect, useRef, useState } from 'react';
import { isIos } from '../ios.ts';
import { arrivalsAfter, type ChatSeenMark } from './arrivals.ts';
import { COMPOSER, outOfSightWhileTyping } from './composer.ts';
import type { ChatStreamRow } from './types';
import type { useChatStream } from './use-chat-stream.ts';

const NEAR_BOTTOM_PX = 96;

/** Longer than a keyboard takes to come or go, with the browser panning to the field. */
const KEYBOARD_MS = 400;

const HIGHLIGHT_MS = 2_000;

const rowOf = (attribute: string, id: number): Element | null => document.querySelector(`[${attribute}="${id}"]`);

/**
 * While the keyboard is up the foot is where the last message meets the composer. The page's own height
 * and the window's do not tell it: the keyboard shrinks neither, so a reader as far up as the keyboard is
 * high would still count as at the foot, and the page's end can lie below a short conversation.
 */
export const atFoot = (): boolean => {
    const hidden = outOfSightWhileTyping();

    return hidden === null
        ? window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - NEAR_BOTTOM_PX
        : hidden <= NEAR_BOTTOM_PX;
};

const toFoot = (): void => {
    const hidden = outOfSightWhileTyping();
    if (hidden === null) {
        window.scrollTo({ top: document.documentElement.scrollHeight });
    } else if (hidden > 0) {
        window.scrollBy({ top: hidden });
        // Chromium moves only the page, and a short one has nowhere to go: this pans what is seen of it.
        // Not on iOS, where the scroll has panned and the composer takes its place above the keyboard only after it.
        if (!isIos() && (outOfSightWhileTyping() ?? 0) > 1) {
            document.activeElement?.closest(COMPOSER)?.scrollIntoView({ block: 'end' });
        }
    }
};

type Move = { target: 'unread' | 'bottom'; from: number } | { target: 'row'; id: number; from: number };

/**
 * Where the reader stands in a talk or a conversation, and every move the page makes for them. A list
 * that scrolls itself while someone is reading back through it has taken the page away from them, so
 * new arrivals only follow a reader who is already at the foot.
 *
 * @param rowAttribute the attribute that carries a message's id on its row; one list per page, so it
 *   names the row without a container ref
 * @param opensOn the message a `?m=` link opened on
 */
export function useChatPosition<M extends ChatStreamRow>(stream: ReturnType<typeof useChatStream<M>>, rowAttribute: string, opensOn: number | null) {
    const { messages, generation } = stream;
    const atLatest = stream.window.kind === 'latest';

    const [atBottom, setAtBottom] = useState(true);
    const [seen, setSeen] = useState<ChatSeenMark | null>(null);

    useEffect(() => {
        const newest = messages[messages.length - 1];
        if (!atBottom || !atLatest || newest === undefined) {
            return;
        }

        setSeen((current) =>
            current !== null && current.id === newest.id && current.at === newest.createdAt
                ? current
                : { at: newest.createdAt, id: newest.id },
        );
    }, [atBottom, atLatest, messages]);

    // The landing is a ref because the scroll it drives happens once, on mount; the highlight is
    // state because it expires.
    const landing = useRef(opensOn);
    const [highlightId, setHighlightId] = useState(landing.current);

    const pinned = useRef(true);
    // The message the reader has just written. Apart from the pin, which any scroll before the answer
    // rewrites: the phone's tabs coming back under the composer make one.
    const [written, setWritten] = useState<number | null>(null);
    const landedOn = useRef<number | null>(null);
    const heldRow = useRef<{ id: number; top: number; generation: number } | null>(null);
    // A move the reader asked for, spent on the first render whose generation has moved past the one
    // it was asked from (docs/internals/group-talk.md, "Two windows, never mixed").
    const goTo = useRef<Move | null>(null);
    // The pin follows new content, not new array identity: a scrollTo re-issued for a merge that
    // moved nothing shoves the sticky composer around under iOS's keyboard pan.
    const tail = useRef<number | undefined>(undefined);
    // The foot also moves with the tail unchanged: a row can grow where it stands (a link card, a chip
    // row), and what someone wrote just before the reader's own message lands above it.
    const height = useRef(0);

    useEffect(() => {
        const onScroll = () => {
            pinned.current = atFoot();
            // Mirrored into state because the pill and the mark-read follow it; the ref stays because
            // the scroll-pinning layout effect needs the value without a re-render.
            setAtBottom(pinned.current);
        };
        window.addEventListener('scroll', onScroll, { passive: true });

        // The keyboard, and Chromium's pan over the page, move what is seen without a scroll of the window.
        // Not at the foot is believed only once they stand still: the keyboard comes before the pan to the field.
        // A mere change of height takes nobody from the foot: they have not moved, and are brought back by what arrives.
        const viewport = window.visualViewport;
        let settling: ReturnType<typeof setTimeout> | undefined;
        const onViewport = ({ type }: Event) => {
            if (atFoot()) {
                clearTimeout(settling);
                onScroll();
            } else if (type === 'scroll') {
                clearTimeout(settling);
                settling = setTimeout(onScroll, KEYBOARD_MS);
            }
        };
        viewport?.addEventListener('scroll', onViewport);
        viewport?.addEventListener('resize', onViewport);

        return () => {
            window.removeEventListener('scroll', onScroll);
            viewport?.removeEventListener('scroll', onViewport);
            viewport?.removeEventListener('resize', onViewport);
            clearTimeout(settling);
        };
    }, []);

    useLayoutEffect(() => {
        const element = landing.current === null ? null : rowOf(rowAttribute, landing.current);
        if (element === null) {
            toFoot();

            return;
        }

        // Mid-viewport, so what was said around the message lands with it; a row at the top edge
        // reads as the start of the conversation.
        element.scrollIntoView({ block: 'center' });
        // The scroll listener has not run to say where this left the reader, and the pin effect below
        // is about to ask: a landing behind the newest message must not be answered as the foot.
        pinned.current = atFoot();
        setAtBottom(pinned.current);
    }, [rowAttribute]);

    // Nothing re-arms the highlight, so a reader who scrolls away and back finds the message where it
    // was rather than a second flash.
    useEffect(() => {
        if (highlightId === null) {
            return;
        }

        const timer = setTimeout(() => setHighlightId(null), HIGHLIGHT_MS);

        return () => clearTimeout(timer);
    }, [highlightId]);

    useLayoutEffect(() => {
        const newest = messages[messages.length - 1]?.id;
        const arrived = newest !== tail.current;
        tail.current = newest;
        const grew = document.documentElement.scrollHeight > height.current;
        height.current = document.documentElement.scrollHeight;

        if (written !== landedOn.current) {
            landedOn.current = written;
            if (atLatest) {
                // The newest thing the reader did, so whatever was still being waited for is dropped.
                goTo.current = null;
                heldRow.current = null;
                pinned.current = true;
                toFoot();
                setAtBottom(true);

                return;
            }
        }

        const asked = goTo.current;
        if (asked !== null && asked.from !== generation) {
            goTo.current = null;
            heldRow.current = null;
            // A jump outranks both rules below: the reader named the place, so neither the held
            // anchor nor the pin gets to answer for this render.
            if (asked.target === 'bottom') {
                toFoot();
            } else if (asked.target === 'row') {
                // Set from here, so the row carries the emphasis on its first paint; a parent deleted
                // between render and click leaves no row to find.
                rowOf(rowAttribute, asked.id)?.scrollIntoView({ block: 'center' });
                setHighlightId(asked.id);
            } else {
                // Mid-viewport, so the last of what was already read stays visible above the line —
                // landing on the boundary with nothing above it reads as the start of the conversation.
                document.querySelector('[data-chat-unread]')?.scrollIntoView({ block: 'center' });
            }

            return;
        }

        const held = heldRow.current;
        // A poll that lands while the older page is still out leaves the first row where it was, and the held one waits on.
        if (held !== null && (messages[0]?.id !== held.id || generation !== held.generation)) {
            heldRow.current = null;
            // History was prepended: put the message the reader was on back where it was, so the page
            // grows upward instead of jumping.
            const element = rowOf(rowAttribute, held.id);
            if (element !== null) {
                window.scrollBy({ top: element.getBoundingClientRect().top - held.top });

                return;
            }
        }

        // Only the live window follows new arrivals: "load newer" appends a page the reader is about
        // to read, and scrolling past it would be the page taking their place away.
        if ((arrived || grew) && pinned.current && atLatest) {
            toFoot();
        }
    }, [messages, atLatest, generation, rowAttribute, written]);

    // The move is claimed before the read, since what it lands on may be committed before the read
    // resolves; a read that brings nothing back gives it up again, if it is still the one asked for.
    const move = async (asked: Move, read: () => Promise<boolean>): Promise<boolean> => {
        goTo.current = asked;
        const moved = await read();
        if (!moved && goTo.current === asked) {
            goTo.current = null;
        }

        return moved;
    };

    return {
        atLatest,
        /** At the foot of the live window: what stands there has been read. */
        atEnd: atBottom && atLatest,
        atBottom,
        /** How many came since the reader was last at the foot. Zero from a history window without a
         *  gate of its own: everything loaded there is older than the mark. */
        arrivals: arrivalsAfter(messages, seen),
        highlightId,
        /** The reader has written the message of this id: they are brought to their own words, wherever
         *  they were reading. Not before the write is answered, since it may be refused. */
        landOn: setWritten,
        loadOlder: () => {
            const first = messages[0];
            const element = first === undefined ? null : rowOf(rowAttribute, first.id);
            heldRow.current = first !== undefined && element !== null ? { id: first.id, top: element.getBoundingClientRect().top, generation } : null;

            void stream.loadOlder();
        },
        /** To the unread line, or to one message, in the window the cursor opens. */
        jumpToContext: (cursor: string, id?: number) => {
            void move(id === undefined ? { target: 'unread', from: generation } : { target: 'row', id, from: generation }, () => stream.openContext(cursor));
        },
        /** To what was said on a day; answers with the message it opened on, or null when it did not come to it. */
        jumpToDay: async (day: string): Promise<number | null> => {
            const asked = { target: 'row' as const, id: 0, from: generation };
            const moved = await move(asked, () =>
                stream.openDay(day, (id) => {
                    asked.id = id;
                }),
            );

            return moved ? asked.id : null;
        },
        /** False when the message is not among the loaded ones. */
        jumpToRow: (id: number): boolean => {
            const element = rowOf(rowAttribute, id);
            if (element === null) {
                return false;
            }

            const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            element.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'center' });
            setHighlightId(id);

            return true;
        },
        jumpToLatest: () => {
            pinned.current = true;

            if (atLatest) {
                toFoot();

                return;
            }

            void move({ target: 'bottom', from: generation }, stream.returnToLatest);
        },
    };
}
