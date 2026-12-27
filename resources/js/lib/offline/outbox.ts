import { useEffect, useState, useSyncExternalStore } from 'react';
import { ask, keepingMember, onOffline, outboxChanged, sendWaiting, sendWaitingAfterThis } from './device';

/** A message on its way from this device. The worker adds the rest (public/sw-offline.js). */
export interface OutboxItem {
    key: string;
    memberId: number;
    groupId: number;
    groupName: string;
    body: string;
    /** The form's other fields, as they are sent. */
    fields: [name: string, value: string][];
    images: File[];
    /** Whom it answers, to be drawn. */
    replyTo: { name: string | null; excerpt: string } | null;
}

export interface WaitingItem extends OutboxItem {
    at: number;
    /** `late`: written so long ago that its author is asked first. */
    state: 'waiting' | 'late' | 'refused';
    status?: number;
    errors?: Record<string, string>;
}

/** Longer than a good line takes; past it the message stands among those that wait. */
const PATIENCE_MS = 4000;

let items: WaitingItem[] = [];
/** On their way with the composer still waiting for the answer, so not drawn yet. */
const watched = new Set<string>();
let shown: WaitingItem[] = [];
const readers = new Set<() => void>();

function publish(next: WaitingItem[]): void {
    items = next;
    shown = items.filter((item) => !watched.has(item.key));
    readers.forEach((reader) => reader());
}

let reading = 0;
async function read(): Promise<void> {
    const at = ++reading;
    const memberId = keepingMember();
    const next = memberId === null ? [] : await ask<WaitingItem[]>({ type: 'outbox', memberId }).catch(() => null);
    if (next !== null && at === reading) {
        publish(next);
    }
}

const arrived = new Map<string, unknown>();
onOffline((message) => {
    if (message.type === 'outbox-sent') {
        arrived.set(message.key, message.message);
        // Whatever is being read was asked for before this.
        reading++;
        publish(items.filter((item) => item.key !== message.key));
    } else {
        void read();
    }
});

export function useOutbox(): WaitingItem[] {
    return useSyncExternalStore(
        (reader) => {
            readers.add(reader);

            return () => readers.delete(reader);
        },
        () => shown,
    );
}

export type Outcome = { type: 'sent'; message: unknown } | { type: 'waiting' } | { type: 'refused'; status: number; errors: Record<string, string> };

/** Null when it could not be stored, and is to be sent as on any other device. */
export async function sendByOutbox(item: OutboxItem): Promise<Outcome | null> {
    watched.add(item.key);
    try {
        await ask({ type: 'write', item });
        const settled = sendWaitingAfterThis();
        await Promise.race([settled, new Promise((resolve) => setTimeout(resolve, PATIENCE_MS))]);
        await read();
        const left = items.find((one) => one.key === item.key);
        if (left === undefined) {
            return { type: 'sent', message: arrived.get(item.key) ?? null };
        }
        if (left.state === 'refused') {
            // Back in the field, where it can be put right.
            await drop(item.key);

            return { type: 'refused', status: left.status ?? 0, errors: left.errors ?? {} };
        }

        return { type: 'waiting' };
    } catch {
        return null;
    } finally {
        watched.delete(item.key);
        publish(items);
    }
}

export async function drop(key: string): Promise<void> {
    await ask({ type: 'drop', key }, 60_000).catch(() => {});
    outboxChanged();
}

export async function sendAgain(key: string, without?: string): Promise<void> {
    await ask({ type: 'again', key, without }).catch(() => {});
    outboxChanged();
    await sendWaiting();
}

export function useOnline(): boolean {
    const [online, setOnline] = useState(navigator.onLine);
    useEffect(() => {
        const update = () => setOnline(navigator.onLine);
        window.addEventListener('online', update);
        window.addEventListener('offline', update);

        return () => {
            window.removeEventListener('online', update);
            window.removeEventListener('offline', update);
        };
    }, []);

    return online;
}
