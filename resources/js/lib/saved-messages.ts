import { usePage } from '@inertiajs/react';
import { useCallback, useMemo, useSyncExternalStore } from 'react';
import { SendFailed } from '@/lib/chat/use-chat-stream';
import { raiseHttpFailure } from '@/lib/http-exception';
import { postJson } from '@/lib/post-edit';
import type { PageProps } from '@/types';

export type SavedHere = ReadonlyMap<number, boolean>;

interface Press {
    saved: boolean;
    /** The site's clock when it was written; still on the wire until then. */
    at: number;
}

type Presses = ReadonlyMap<number, Press>;

const NO_PRESSES: Presses = new Map();
const NONE_SAVED: SavedHere = new Map();

/** Outside any page, since Back restores a talk with the messages it was first sent, from before the press. */
let pressed: { memberId: number; presses: Presses } | null = null;
const inFlight = new Set<number>();
const listeners = new Set<() => void>();

const pressesOf = (memberId: number): Presses => (pressed?.memberId === memberId ? pressed.presses : NO_PRESSES);

/** Null takes the press back. */
function note(memberId: number, messageId: number, press: Press | null): void {
    const presses = new Map(pressesOf(memberId));
    if (press === null) {
        presses.delete(messageId);
    } else {
        presses.set(messageId, press);
    }
    pressed = { memberId, presses };
    listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/**
 * What the viewer put aside or took out after the page was read, and the way to do either.
 *
 * @param asOf the site's clock when the messages on the page were read: a press from before that is in them, and may have been undone elsewhere since
 */
export function useSavedMessages(asOf: number): { savedHere: SavedHere; setSaved: (groupId: number, messageId: number, saved: boolean) => Promise<void> } {
    const memberId = usePage<PageProps>().props.auth.user?.id ?? 0;
    const presses = useSyncExternalStore(subscribe, () => pressesOf(memberId));
    const savedHere = useMemo(() => {
        const later = [...presses].filter(([, press]) => press.at > asOf);

        return later.length === 0 ? NONE_SAVED : new Map(later.map(([id, press]) => [id, press.saved]));
    }, [presses, asOf]);

    const setSaved = useCallback(
        async (groupId: number, messageId: number, saved: boolean) => {
            // One at a time for each message, or the answers could land in the other order.
            if (inFlight.has(messageId)) {
                return;
            }
            inFlight.add(messageId);
            const before = pressesOf(memberId).get(messageId) ?? null;
            note(memberId, messageId, { saved, at: Infinity });
            try {
                const { at } = await postJson<{ at: number }>(`/groups/${groupId}/talk/messages/${messageId}/save${saved ? '' : '/delete'}`, {});
                note(memberId, messageId, { saved, at });
            } catch (error) {
                // It may have been written all the same: the next page read tells.
                note(memberId, messageId, before);
                raiseHttpFailure(error instanceof SendFailed ? error.status : 0);
            } finally {
                inFlight.delete(messageId);
            }
        },
        [memberId],
    );

    return { savedHere, setSaved };
}
