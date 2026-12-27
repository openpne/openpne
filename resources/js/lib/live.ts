/**
 * Hears from the site's hub that a conversation has something new, and nothing of what it is
 * (docs/internals/live-updates.md). It only starts early a poll that would have run anyway, so every
 * failure is silent.
 *
 * Read with fetch() and not EventSource, which can send no token of its own, tells no refusal from a
 * dropped line, and hides the heartbeat that shows a hung hub.
 */
const HUB = '/.well-known/mercure';

/** A lively conversation is asked once for all that arrived in this time, and its pages do not all ask in one instant. */
export const GAP_MS = 2_000;
export const SPREAD_MS = 250;
/** Two heartbeats of the hub, and some. */
export const SILENCE_MS = 75_000;
/** After a hub went away with everyone's connection at once, and doubled for as long as it stays away. */
export const RETRY_MS = 5_000;
const MOST_RETRY_MS = 300_000;

/** What the server hands a page that may read the conversation. */
export interface LiveTicket {
    topic: string;
    token: string;
    seconds: number;
}

export interface Live {
    /** Whether the hub would tell this page of something new. */
    isOpen: () => boolean;
    /** Whether the next poll should bring a new ticket. */
    wantsTicket: () => boolean;
    renew: (ticket: LiveTicket | null | undefined) => void;
    /** The page came to the front or left it. */
    visibility: () => void;
    stop: () => void;
}

export interface LiveOptions {
    /** Between two words passed on to the page. */
    gapMs?: number;
    /** For what goes on while the page is not looked at. */
    whileHidden?: boolean;
}

export function startLive(first: LiveTicket, told: () => void, { gapMs = GAP_MS, whileHidden = false }: LiveOptions = {}): Live {
    let ticket: LiveTicket | null = null;
    let current: AbortController | null = null;
    let opening: AbortController | null = null;
    let failures = 0;
    let toldAt = -Infinity;
    let telling: ReturnType<typeof setTimeout> | undefined;
    let retrying: ReturnType<typeof setTimeout> | undefined;
    let expiring: ReturnType<typeof setTimeout> | undefined;

    const tell = () => {
        telling ??= setTimeout(
            () => {
                telling = undefined;
                toldAt = Date.now();
                told();
            },
            Math.max(0, toldAt + gapMs - Date.now()) + (whileHidden ? 0 : Math.random() * SPREAD_MS),
        );
    };

    const close = () => {
        clearTimeout(retrying);
        retrying = undefined;
        opening?.abort();
        current?.abort();
        opening = current = null;
    };

    const connect = async () => {
        clearTimeout(retrying);
        retrying = undefined;
        if (ticket === null || opening !== null || (!whileHidden && document.visibilityState !== 'visible')) {
            return;
        }
        const mine = new AbortController();
        opening = mine;
        let silence: ReturnType<typeof setTimeout> | undefined;
        const heard = () => {
            clearTimeout(silence);
            silence = setTimeout(() => mine.abort(), SILENCE_MS);
        };
        let refused = false;
        try {
            heard();
            const response = await fetch(`${HUB}?match=${encodeURIComponent(ticket.topic)}`, {
                headers: { Accept: 'text/event-stream', Authorization: `Bearer ${ticket.token}` },
                credentials: 'omit',
                cache: 'no-store',
                signal: mine.signal,
            });
            refused = response.status === 401 || response.status === 403;
            if (response.ok && response.body !== null) {
                opening = null;
                failures = 0;
                const before = current;
                current = mine;
                before?.abort();
                // What was said before this line was open. Also on a renewal: the hub may be several processes, and one of
                // them may have been holding a word back for the line just closed.
                tell();
                const reader = response.body.getReader();
                const decoder = new TextDecoder();
                let rest = '';
                for (;;) {
                    const { done, value } = await reader.read();
                    if (done) {
                        break;
                    }
                    heard();
                    const lines = (rest + decoder.decode(value, { stream: true })).split('\n');
                    rest = lines.pop() ?? '';
                    if (lines.some((line) => line.startsWith('data:'))) {
                        tell();
                    }
                }
            }
        } catch {
            // Dropped, refused by the network, or let go below and by close().
        } finally {
            clearTimeout(silence);
        }

        // Replaced by a newer connection, or closed on purpose.
        if (opening !== mine && current !== mine) {
            return;
        }
        if (opening === mine) {
            opening = null;
        } else {
            current = null;
        }
        // The answer of a server that is no hub may still be on its way.
        mine.abort();
        if (refused) {
            ticket = null;
        }
        retrying = setTimeout(() => void connect(), Math.min(MOST_RETRY_MS, RETRY_MS * 2 ** failures++) * (1 + Math.random()));
    };

    const renew = (next: LiveTicket | null | undefined) => {
        if (next == null) {
            return;
        }
        ticket = next;
        clearTimeout(expiring);
        // A while before the hub would close it, so that a poll of a minute's interval brings the next one in time.
        expiring = setTimeout(() => (ticket = null), next.seconds * 750);
        if (retrying === undefined) {
            void connect();
        }
    };

    renew(first);

    return {
        isOpen: () => current !== null,
        wantsTicket: () => ticket === null,
        renew,
        visibility: () => {
            if (document.visibilityState !== 'visible') {
                close();
            } else if (current === null) {
                void connect();
            }
        },
        stop: () => {
            close();
            clearTimeout(telling);
            clearTimeout(expiring);
            telling = undefined;
        },
    };
}
