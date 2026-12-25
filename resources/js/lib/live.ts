/**
 * One connection per window to the site's hub, open while the window is visible. It carries the name of what
 * changed and nothing of it: whoever listens asks the application, which decides who may see it.
 * Everything here is an earlier start to a poll that would have run anyway, so every failure is silent.
 */
const HUB = '/.well-known/mercure?match=*';

/** A busy room asks once for all that arrived in this time, and the open pages do not all ask in one instant. */
export const ROOM_GAP_MS = 2_000;
export const ROOM_SPREAD_MS = 250;
/** The badges of the pages that are not reading the room. */
export const BADGE_GAP_MS = 10_000;
export const BADGE_SPREAD_MS = 5_000;
/** After the hub went away with everyone's connection at once. */
const RETRY_MS = 5_000;
const RETRY_SPREAD_MS = 10_000;

interface Listener {
    /** Null hears every topic nobody here is reading. */
    topic: string | null;
    call: () => void;
    timer?: ReturnType<typeof setTimeout>;
    ranAt: number;
}

const listeners = new Set<Listener>();
let source: EventSource | null = null;
let connected = false;
let wanted = 0;
let topics: string[] = [];
let ticketUntil = 0;
let renewTimer: ReturnType<typeof setTimeout> | undefined;
let retryTimer: ReturnType<typeof setTimeout> | undefined;
let attempt = 0;
/** A room whose reader was refused it, so that it is asked for once. */
const refused = new Set<string>();

export const isLive = (topic: string): boolean => connected && topics.includes(topic);

function schedule(listener: Listener, gap: number, spread: number): void {
    if (listener.timer !== undefined) {
        return;
    }
    const wait = Math.max(0, listener.ranAt + gap - Date.now()) + Math.random() * spread;
    listener.timer = setTimeout(() => {
        listener.timer = undefined;
        listener.ranAt = Date.now();
        listener.call();
    }, wait);
}

function arrived(topic: string): void {
    const readers = [...listeners].filter((listener) => listener.topic === topic);
    readers.forEach((listener) => schedule(listener, ROOM_GAP_MS, ROOM_SPREAD_MS));
    // A page that reads the room reports it read, which refreshes the badge by itself.
    if (readers.length === 0) {
        listeners.forEach((listener) => listener.topic === null && schedule(listener, BADGE_GAP_MS, BADGE_SPREAD_MS));
    }
}

function close(): void {
    clearTimeout(renewTimer);
    clearTimeout(retryTimer);
    source?.close();
    source = null;
    connected = false;
}

/** The room on screen first: it may be one the reader has not joined, or has quieted. */
function openRoom(): string | undefined {
    return [...listeners].find((listener) => listener.topic?.startsWith('room/'))?.topic ?? undefined;
}

async function connect(fresh = false): Promise<void> {
    clearTimeout(retryTimer);
    if (wanted === 0 || document.visibilityState !== 'visible') {
        return;
    }
    const mine = ++attempt;
    if (fresh || Date.now() > ticketUntil) {
        const room = openRoom();
        const answer = await fetch(`/live/ticket${room === undefined ? '' : `?room=${room.slice(5)}`}`, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        })
            .then((response) => (response.ok ? (response.json() as Promise<{ topics: string[]; expiresIn: number }>) : null))
            .catch(() => null);
        if (mine !== attempt) {
            return;
        }
        if (answer === null) {
            retryLater();

            return;
        }
        topics = answer.topics;
        // Renewed a while before the hub would close it.
        ticketUntil = Date.now() + answer.expiresIn * 800;
        if (room !== undefined && !topics.includes(room)) {
            refused.add(room);
        }
    }
    if (wanted === 0 || document.visibilityState !== 'visible') {
        return;
    }

    const before = source;
    const next = new EventSource(HUB);
    const missed = !connected;
    source = next;
    next.onopen = () => {
        before?.close();
        connected = true;
        // What was said while nobody was listening.
        if (missed) {
            listeners.forEach((listener) => schedule(listener, ROOM_GAP_MS, listener.topic === null ? BADGE_SPREAD_MS : ROOM_SPREAD_MS));
        }
    };
    next.onmessage = (event: MessageEvent<string>) => arrived(event.data);
    next.onerror = () => {
        before?.close();
        if (source === next) {
            close();
            retryLater();
        }
    };
    clearTimeout(renewTimer);
    renewTimer = setTimeout(() => void connect(true), Math.max(1_000, ticketUntil - Date.now()));
}

function retryLater(): void {
    // The ticket may be what was refused.
    ticketUntil = 0;
    retryTimer = setTimeout(() => void connect(), RETRY_MS + Math.random() * RETRY_SPREAD_MS);
}

function visibility(): void {
    if (document.visibilityState === 'visible') {
        if (source === null) {
            void connect();
        }
    } else {
        close();
    }
}

export function startLive(): () => void {
    if (typeof EventSource === 'undefined') {
        return () => {};
    }
    if (wanted++ === 0) {
        document.addEventListener('visibilitychange', visibility);
        ticketUntil = 0;
        void connect();
    }

    return () => {
        if (--wanted === 0) {
            document.removeEventListener('visibilitychange', visibility);
            attempt++;
            close();
            topics = [];
        }
    };
}

function listen(topic: string | null, call: () => void): () => void {
    const listener: Listener = { topic, call, ranAt: 0 };
    listeners.add(listener);
    if (topic?.startsWith('room/') && connected && !topics.includes(topic) && !refused.has(topic)) {
        void connect(true);
    }

    return () => {
        clearTimeout(listener.timer);
        listeners.delete(listener);
    };
}

export const onLive = (topic: string, call: () => void): (() => void) => listen(topic, call);
/** What nobody on this page is reading. */
export const onAnyLive = (call: () => void): (() => void) => listen(null, call);
