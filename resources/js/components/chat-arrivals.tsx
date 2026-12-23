import { useEffect, useRef, useState } from 'react';
import { arrivalsAfter, type ChatSeenMark } from '@/lib/chat/arrivals';
import type { ChatStreamRow } from '@/lib/chat/types';
import { useT } from '@/lib/i18n';
import { markedName } from '@/lib/identity-mark';

interface Arrival extends ChatStreamRow {
    body: string;
    author: { name: string; isAi: boolean } | null;
    isOwn: boolean;
    images: unknown[];
}

/** Enough to know what was said; the rest is read from the row itself. */
const SPOKEN_CHARACTERS = 200;

/** Long enough to have been spoken from, short enough that nobody reading the page meets it as a second copy. */
const STANDS_MS = 5_000;

/**
 * Says what others write while the conversation is open: the rows it adds are silent to a screen
 * reader. Not a live region around the list itself, which would also read out every older page loaded
 * above. `generation` tells a list that was replaced, whose rows did not arrive.
 */
export function ChatArrivals({ messages, atLatest, generation }: { messages: readonly Arrival[]; atLatest: boolean; generation: number }) {
    const t = useT();
    const [spoken, setSpoken] = useState('');
    const known = useRef<{ generation: number; mark: ChatSeenMark | null } | null>(null);

    useEffect(() => {
        const newest = messages[messages.length - 1];
        const before = known.current;
        const mark = newest === undefined ? null : { at: newest.createdAt, id: newest.id };
        known.current = atLatest ? { generation, mark } : null;
        if (before === null || !atLatest || before.generation !== generation) {
            return;
        }

        const count = before.mark === null ? messages.length : arrivalsAfter(messages, before.mark);
        const arrived = messages.slice(messages.length - count).filter((message) => !message.isOwn);
        if (arrived.length === 0) {
            return;
        }
        setSpoken(
            arrived
                .map(({ author, body, images }) => {
                    const name = author ? markedName(author.name, author.isAi, t) : t('%Withdrawn_member%');
                    const said = Array.from(body.trim()).slice(0, SPOKEN_CHARACTERS).join('');

                    return `${name}: ${said !== '' ? said : images.length > 0 ? t('Image') : t('File')}`;
                })
                .join('\n'),
        );
    }, [messages, atLatest, generation, t]);

    useEffect(() => {
        if (spoken === '') {
            return;
        }
        const timer = setTimeout(() => setSpoken(''), STANDS_MS);

        return () => clearTimeout(timer);
    }, [spoken]);

    return (
        <p role="status" className="sr-only">
            {spoken}
        </p>
    );
}
