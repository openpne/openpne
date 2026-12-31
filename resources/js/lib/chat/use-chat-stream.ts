import { useCallback, useEffect, useRef, useState } from 'react';
import { xsrfHeader } from '@/lib/csrf';
import { consumeHistoryRestore } from '@/lib/history-restore';
import { type Live, type LiveTicket, startLive } from '@/lib/live';
import { raiseHttpFailure, raiseUnanswered } from '@/lib/http-exception';
import { focused } from '@/lib/return-focus';
import { newSendKey, SEND_KEY_HEADER } from '@/lib/send-key';
import {
    applied,
    applyReaction,
    type ChatStreamState,
    claimIntent,
    enterHistory,
    enterLatest,
    initial,
    isCurrentIntent,
    markDeleted,
    mergeAfter,
    mergeBefore,
    mergeEdited,
    mergeLatest,
    mergeNewer,
    mergeSent,
    mergeTouched,
    newIntents,
    oldestBoundary,
    retireIntents,
    watermark,
} from './stream-state';
import type { ReactionOp } from '../reactions/overlay.ts';
import type { ChatPage, ChatStreamRow } from './types';

const POLL_MS = 8_000;
/** While the hub tells of what is new, the poll is there for what it missed. */
const LIVE_POLL_MS = 60_000;
/** A poll is left this long to be answered before the next is sent beside it: answers slower than POLL_MS would otherwise pile up on the slow line. */
const PATIENCE_MS = 2 * POLL_MS;
/** The oldest is given up for one more. */
const MOST_POLLS = 4;

/**
 * `messages` is handed the keyset query, empty for the newest page. The write endpoints are
 * optional because a conversation may be read-only, and `send` and `remove` throw rather than post
 * to a URL the page never declared.
 */
export interface ChatStreamEndpoints {
    messages: (query: string) => string;
    send?: string;
    delete?: (id: number) => string;
}

/** Optional: without reactions the poll asks what it always asked and `react` refuses. */
export interface ChatReactions {
    /** The conversation's reaction version at render — where the poll starts reading changes from; absent, it reads none. */
    initialVersion?: number;
    add: (messageId: number) => string;
    remove: (messageId: number) => string;
}

export class SendFailed extends Error {
    /** @param errors first validation message per field (`body`, `images`, `images.N`, …); empty for any other refusal. */
    constructor(
        public readonly errors: Record<string, string>,
        public readonly status: number,
    ) {
        super('send failed');
    }

    /** Sending again from this page cannot work: its login has ended, or another member has signed in since (409). */
    get loginEnded(): boolean {
        return this.status === 401 || this.status === 419 || this.status === 409;
    }
}

/**
 * A visibility-aware poll rather than Inertia's usePoll, which keeps firing on a hidden tab and does
 * not refresh on return — the moment a stale chat is seen. This hook owns the network and nothing
 * else: what arrives is folded in by the pure merges in stream-state.ts.
 */
export function useChatStream<M extends ChatStreamRow>(endpoints: ChatStreamEndpoints, page: ChatPage<M>, reactions?: ChatReactions, ticket?: LiveTicket | null) {
    const [state, setState] = useState<ChatStreamState<M>>(() => initial(page, reactions?.initialVersion));
    const [loadingOlder, setLoadingOlder] = useState(false);
    const [loadingNewer, setLoadingNewer] = useState(false);
    // False from a restore out of the browser's history until a poll has brought what the page held when it was left.
    const [caughtUp, setCaughtUp] = useState(true);
    const [sent, setSent] = useState(0);

    // Reading state in the interval would capture the value the tick was created with.
    const stateRef = useRef(state);
    useEffect(() => {
        stateRef.current = state;
    }, [state]);

    // The polls on their way, oldest first, held where a window change can reach them: moving the page somewhere
    // else makes the answers already on the wire worthless, and there is no reason to wait for them.
    const polls = useRef(new Set<AbortController>());
    const pollNow = useRef<() => void>(() => {});
    // The ticket the page was drawn with; the polls bring the later ones.
    const firstTicket = useRef(ticket);
    const live = useRef<Live | null>(null);
    // The last intent wins — see ChatIntents.
    const intents = useRef(newIntents());
    const navigating = useRef<AbortController | null>(null);

    const dropPolls = useCallback(() => {
        polls.current.forEach((poll) => poll.abort());
        polls.current.clear();
    }, []);

    const claimMove = useCallback((): number => {
        navigating.current?.abort();
        // Standing somewhere else makes the polls' answers worthless too.
        dropPolls();

        return claimIntent(intents.current);
    }, [dropPolls]);

    /** The one door every response comes through: `at` is the generation the read was issued against. */
    const fold = useCallback((at: number, update: (current: ChatStreamState<M>) => ChatStreamState<M>) => {
        setState((current) => applied(current, at, update));
    }, []);

    const request = useCallback(
        (query: string, signal?: AbortSignal): Promise<Response> =>
            fetch(endpoints.messages(query), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal,
            }),
        [endpoints],
    );

    const fetchPage = useCallback(
        async (query: string, signal?: AbortSignal): Promise<ChatPage<M> | null> => {
            const response = await request(query, signal);

            return response.ok ? ((await response.json()) as ChatPage<M>) : null;
        },
        [request],
    );

    const left = useRef(false);
    // Takes back a failure not yet said, which another press or leaving the page makes old news.
    const unsay = useRef<() => void>(() => {});
    useEffect(() => {
        left.current = false;

        return () => {
            left.current = true;
            unsay.current();
        };
    }, []);

    /** For a read the reader pressed for, whose failure they are told of; null when it brought nothing. */
    const fetchPressed = useCallback(
        async (query: string, signal?: AbortSignal): Promise<ChatPage<M> | null> => {
            // Read before the control is disabled for the wait, which drops its focus.
            const from = focused();
            const at = stateRef.current.generation;
            const unwanted = () => left.current || signal?.aborted === true || stateRef.current.generation !== at;
            unsay.current();
            try {
                const response = await request(query, signal);
                if (response.ok) {
                    return (await response.json()) as ChatPage<M>;
                }
                if (!unwanted()) {
                    raiseHttpFailure(response.status, from);
                }
            } catch {
                if (!unwanted()) {
                    unsay.current = raiseUnanswered(from);
                }
            }

            return null;
        },
        [request],
    );

    useEffect(() => {
        let polledAt = Date.now();
        let polledIn = 0;
        let newest: AbortController | null = null;
        const under = polls.current;
        // Whether the poll asked last brought everything there was: one that failed, or filled its page, is followed as soon as without a hub.
        let complete = true;
        let toldMeanwhile = false;
        const poll = () => {
            // Only the window that ends at the newest message has anything to poll for; in the
            // history window what arrives does not follow the last row on screen.
            if (document.visibilityState !== 'visible' || stateRef.current.window.kind !== 'latest') {
                return;
            }

            polledAt = Date.now();
            complete = toldMeanwhile = false;
            const [oldest] = under;
            if (oldest !== undefined && under.size >= MOST_POLLS) {
                oldest.abort();
                under.delete(oldest);
            }
            const controller = new AbortController();
            newest = controller;
            under.add(controller);

            const at = (polledIn = stateRef.current.generation);
            const since = watermark(stateRef.current);
            // No position to ask after: the conversation was empty when the page loaded, and at most
            // the reader's own message has joined since, so ask for the newest page instead.
            const asked: string[] = [];
            if (since !== undefined) {
                asked.push(`after=${encodeURIComponent(since)}`);
            }
            // Reading forward from a cursor cannot see a reaction, which moves neither half of the
            // ordering tuple.
            const sinceReactions = stateRef.current.reactionsVersion;
            if (sinceReactions !== undefined) {
                asked.push(`reactionsAfter=${sinceReactions}`);
            }
            if (live.current?.wantsTicket()) {
                asked.push('live=1');
            }
            const query = asked.length === 0 ? '' : `?${asked.join('&')}`;

            void fetchPage(query, controller.signal)
                .then((arrived) => {
                    // Let go while its answer was being read.
                    if (arrived === null || !under.has(controller)) {
                        return;
                    }
                    // One asked before this one knows less, and would put back what has changed since.
                    for (const earlier of under) {
                        if (earlier === controller) {
                            break;
                        }
                        earlier.abort();
                        under.delete(earlier);
                    }
                    // The one asked last may still fail, and what the list has moved away from is dropped below.
                    complete = !arrived.hasNewer && newest === controller && at === stateRef.current.generation;
                    setCaughtUp(true);
                    live.current?.renew(arrived.live);
                    // The touched rows and the watermark ride the same fold, so a discarded response
                    // moves neither: a watermark moved alone would mark changes as read into a list
                    // that never saw them.
                    fold(at, (current) => {
                        const merged = since === undefined ? mergeLatest(current, arrived) : mergeAfter(current, arrived);

                        return mergeTouched(merged, arrived.touched ?? [], arrived.reactionsVersion);
                    });
                })
                .catch(() => {
                    // Keep what is on screen: a dropped refresh is not news to the reader, and the
                    // next tick or a real navigation answers an expired session.
                })
                .finally(() => {
                    if (under.delete(controller) && under.size === 0 && toldMeanwhile) {
                        poll();
                    }
                });
        };

        // Not for one whose answer will be dropped, the list having moved since it was asked.
        const waiting = () => newest !== null && under.has(newest) && polledIn === stateRef.current.generation && Date.now() - polledAt < PATIENCE_MS - POLL_MS / 2;
        const timer = setInterval(() => {
            // Half an interval early, as a timer is never on the dot.
            const due = !complete || toldMeanwhile || Date.now() - polledAt >= LIVE_POLL_MS - POLL_MS / 2;
            if (!waiting() && (!live.current?.isOpen() || due)) {
                poll();
            }
        }, POLL_MS);
        const told = () => {
            if (waiting()) {
                toldMeanwhile = true;
            } else {
                poll();
            }
        };
        pollNow.current = poll;
        live.current = firstTicket.current ? startLive(firstTicket.current, told) : null;
        const visibility = () => {
            live.current?.visibility();
            if (document.visibilityState === 'visible') {
                // What was on its way may have been frozen with the page.
                dropPolls();
            }
            poll();
        };
        // Returning to the tab is when a stale conversation is seen, so refresh then too; a bfcache
        // return remounts nothing, so this listener is also what answers it.
        document.addEventListener('visibilitychange', visibility);
        // This list is seeded once at mount, so the app-wide reload that answers a restore does not
        // refresh it and a restore that remounts the page has to poll here.
        if (consumeHistoryRestore()) {
            setCaughtUp(false);
            poll();
        }

        return () => {
            pollNow.current = () => {};
            clearInterval(timer);
            live.current?.stop();
            live.current = null;
            document.removeEventListener('visibilitychange', visibility);
            dropPolls();
        };
    }, [dropPolls, fetchPage, fold]);

    const loadOlder = useCallback(async () => {
        const boundary = oldestBoundary(stateRef.current);
        if (boundary === undefined || loadingOlder) {
            return;
        }

        const at = stateRef.current.generation;
        setLoadingOlder(true);
        try {
            const older = await fetchPressed(`?before=${encodeURIComponent(boundary)}`);
            if (older !== null) {
                fold(at, (current) => mergeBefore(current, older));
            }
        } finally {
            setLoadingOlder(false);
        }
    }, [fetchPressed, fold, loadingOlder]);

    /** What comes back replaces the list rather than joining it. */
    const openAt = useCallback(
        async (query: string, takes: (page: ChatPage<M>) => boolean = () => true): Promise<boolean> => {
            const epoch = claimMove();
            const controller = new AbortController();
            navigating.current = controller;

            const at = stateRef.current.generation;
            // A refusal, a dropped connection and an abort all mean the same thing to the caller: the
            // move did not happen, so it can put back whatever it was holding for it.
            const around = await fetchPressed(query, controller.signal);
            if (around === null || !isCurrentIntent(intents.current, epoch) || !takes(around)) {
                return false;
            }
            fold(at, (current) => enterHistory(current, around));

            return true;
        },
        [claimMove, fetchPressed, fold],
    );

    /** The cursor is one the server handed over, echoed back as `before` and `after` are. */
    const openContext = useCallback((cursor: string): Promise<boolean> => openAt(`?context=${encodeURIComponent(cursor)}`), [openAt]);

    /** `onMessage` is told, before the list is replaced, which message the server opens the day on. */
    const openDay = useCallback(
        (day: string, onMessage: (id: number) => void): Promise<boolean> =>
            openAt(`?day=${day}`, ({ opensOn }) => {
                // A page without it is only the newest one, and no reason to leave where the reader is.
                if (opensOn === undefined) {
                    return false;
                }
                onMessage(opensOn);

                return true;
            }),
        [openAt],
    );

    const loadNewer = useCallback(async () => {
        const boundary = watermark(stateRef.current);
        if (boundary === undefined || loadingNewer) {
            return;
        }

        const at = stateRef.current.generation;
        setLoadingNewer(true);
        try {
            const newer = await fetchPressed(`?after=${encodeURIComponent(boundary)}`);
            if (newer !== null) {
                fold(at, (current) => mergeNewer(current, newer));
            }
        } finally {
            setLoadingNewer(false);
        }
    }, [fetchPressed, fold, loadingNewer]);

    const readLatest = useCallback(async (read: typeof fetchPage): Promise<boolean> => {
        const epoch = claimMove();
        const controller = new AbortController();
        navigating.current = controller;

        const at = stateRef.current.generation;
        const latest = await read('', controller.signal).catch(() => null);
        if (latest === null || !isCurrentIntent(intents.current, epoch)) {
            return false;
        }
        fold(at, (current) => enterLatest(current, latest));

        return true;
    }, [claimMove, fold]);

    const returnToLatest = useCallback(() => readLatest(fetchPressed), [readLatest, fetchPressed]);

    // Messages whose answer never came, which may have been written all the same.
    const place = `${UNANSWERED}${endpoints.send ?? ''}`;
    const [fromBefore] = useState(() => readUnanswered(place));
    const unanswered = useRef<Unanswered[]>(fromBefore);

    /** What is sent next from there is a message of its own, even in the same words. */
    const startOver = useCallback((from: 'field' | 'stickers') => {
        unanswered.current = unanswered.current.filter(({ content }) => (typeof content !== 'string' && content.some(([name]) => name === 'sticker')) !== (from === 'stickers'));
        keepUnanswered(place, unanswered.current);
    }, [place]);

    /** Null for one that was written before and has been deleted since. */
    const send = useCallback(
        async (body: string, images: File[] = [], appendFields?: (form: FormData) => void): Promise<number | null> => {
            if (endpoints.send === undefined) {
                throw new Error('this conversation is read-only: no send endpoint was declared');
            }

            // Multipart throughout, not only when a file rides along: FormData encodes the body's LF
            // newlines as CRLF, which is why the server re-normalizes before it measures anything.
            const form = new FormData();
            form.append('body', body);
            appendFields?.(form);
            // Appended in pick order: the slot numbers the server writes are that order.
            images.forEach((image) => form.append('images[]', image));
            const content: Entry[] = [...[...form].filter(([name]) => name !== 'images[]'), ...images.map((image): Entry => ['images[]', image])];
            const attempt = unanswered.current.find((one) => sameContent(one.content, content)) ?? { content, key: newSendKey() };
            const settled = () => {
                unanswered.current = unanswered.current.filter((one) => one !== attempt);
                keepUnanswered(place, unanswered.current);
            };
            // Talk reads the field (docs/internals/group-talk.md, "Sent once"), direct messages the header.
            form.append('send_key', attempt.key);
            settled();
            unanswered.current.push(attempt);
            keepUnanswered(place, unanswered.current);

            const response = await fetch(endpoints.send, {
                method: 'POST',
                // No Content-Type: the browser sets it with the multipart boundary.
                headers: { ...xsrfHeader(), [SEND_KEY_HEADER]: attempt.key, Accept: 'application/json' },
                credentials: 'same-origin',
                body: form,
            });

            if (!response.ok) {
                throw new SendFailed(await errorsOf(response), response.status);
            }

            const message = response.status === 204 ? null : ((await response.json()) as M);
            settled();
            setSent((count) => count + 1);
            if (message === null) {
                return null;
            }

            // Writing is the newest intent, so a jump the reader asked for and then wrote instead of
            // waiting for is retired here.
            retireIntents(intents.current);
            navigating.current?.abort();

            // When the re-read of the newest page fails, the list is emptied down to your own
            // message with everything else behind "load older".
            if (stateRef.current.window.kind === 'history' && !(await readLatest(fetchPage))) {
                const at = stateRef.current.generation;
                fold(at, (current) => enterLatest(current, { messages: [], hasOlder: true, hasNewer: false }));
            }

            setState((current) => mergeSent(current, message));
            // What was written just before this one is not on screen yet, and the row now below it is
            // about to be reported as read.
            pollNow.current();

            return message.id;
        },
        [endpoints, place, fold, fetchPage, readLatest],
    );

    const remove = useCallback(
        async (id: number) => {
            if (endpoints.delete === undefined) {
                throw new Error('this conversation is read-only: no delete endpoint was declared');
            }

            const response = await fetch(endpoints.delete(id), {
                method: 'POST',
                headers: { ...xsrfHeader(), Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!response.ok) {
                return;
            }

            setState((current) => markDeleted(current, id));
        },
        [endpoints],
    );

    /** Not held to a generation, as a deletion is not: what a message says is a fact about it wherever the reader stands. */
    const edited = useCallback((message: M, version: number) => setState((current) => mergeEdited(current, message, version)), []);

    const isLive = useCallback(() => live.current?.isOpen() ?? false, []);

    /**
     * The row the write answers with is read for nothing else: a slow answer landing after the poll
     * has moved the watermark past it would put back a count no later poll corrects. Not held to a
     * generation, for the reason a deletion is not: a chip row is a fact about the message rather
     * than the page.
     */
    const react = useCallback(
        async (id: number, emoji: string, op: ReactionOp): Promise<boolean> => {
            if (reactions === undefined) {
                throw new Error('this conversation has no reactions: no endpoints were declared');
            }

            const versionAtSend = stateRef.current.reactionsVersion;

            const response = await fetch(op === 'add' ? reactions.add(id) : reactions.remove(id), {
                method: 'POST',
                headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify({ emoji }),
            }).catch(() => null);

            if (response === null || !response.ok) {
                // A refusal says nothing to the reader: a narrowed vocabulary (422) and a message
                // deleted from under the tap (404) are both answered by the guess going away.
                return false;
            }

            setState((current) => applyReaction(current, id, emoji, op, versionAtSend));

            return true;
        },
        [reactions],
    );

    return {
        messages: state.messages,
        hasOlder: state.hasOlder,
        window: state.window,
        // It moves only when a window change lands, so a caller can tell its own jump's render from
        // the polls and merges around it.
        generation: state.generation,
        caughtUp,
        /** How many messages went out from this page; the reader's rows from another tab or device are not among them. */
        sent,
        loadingOlder,
        loadingNewer,
        loadOlder,
        loadNewer,
        openContext,
        openDay,
        returnToLatest,
        send,
        startOver,
        remove,
        edited,
        react,
        isLive,
    };
}

type Entry = [name: string, value: FormDataEntryValue];

interface Unanswered {
    /** From before a reload, its fingerprint. */
    content: Entry[] | string;
    key: string;
}

const UNANSWERED = 'openpne.unanswered:';

/** Tells whether the text brought back after a reload is the one sent, without a copy of it. Null for what does not come back: pictures and stickers. */
function fingerprint(content: Entry[]): string | null {
    if (content.some(([name, value]) => name === 'sticker' || typeof value !== 'string')) {
        return null;
    }
    let [one, other] = [0xdeadbeef, 0x41c6ce57];
    for (const char of JSON.stringify(content)) {
        one = Math.imul(one ^ char.codePointAt(0)!, 2654435761);
        other = Math.imul(other ^ char.codePointAt(0)!, 1597334677);
    }

    return `${(one >>> 0).toString(36)}-${(other >>> 0).toString(36)}`;
}

function readUnanswered(place: string): Unanswered[] {
    try {
        return JSON.parse(window.sessionStorage.getItem(place) ?? '[]') as Unanswered[];
    } catch {
        return [];
    }
}

function keepUnanswered(place: string, unanswered: Unanswered[]): void {
    const kept = unanswered
        .map(({ content, key }) => ({ content: typeof content === 'string' ? content : fingerprint(content), key }))
        .filter(({ content }) => content !== null);
    try {
        if (kept.length === 0) {
            window.sessionStorage.removeItem(place);
        } else {
            window.sessionStorage.setItem(place, JSON.stringify(kept));
        }
    } catch {
        // It still holds for as long as the page is open.
    }
}

/** Pictures by identity: the composer hands over the same ones when the same message is sent again. */
function sameContent(one: Entry[] | string, other: Entry[]): boolean {
    if (typeof one === 'string') {
        return one === fingerprint(other);
    }

    return one.length === other.length && one.every(([name, value], at) => name === other[at]![0] && value === other[at]![1]);
}

/** First validation message per field; empty for any other refusal. */
export async function errorsOf(response: Response): Promise<Record<string, string>> {
    if (response.status !== 422) {
        return {};
    }

    try {
        const payload = (await response.json()) as { errors?: Record<string, string[]> };
        const errors: Record<string, string> = {};
        for (const [field, messages] of Object.entries(payload.errors ?? {})) {
            const first = messages[0];
            if (first !== undefined) {
                errors[field] = first;
            }
        }

        return errors;
    } catch {
        return {};
    }
}
