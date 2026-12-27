import { useEffect, useRef, useState } from 'react';
import { arrivalsAfter, type ChatSeenMark } from '@/lib/chat/arrivals';
import type { ChatStreamRow } from '@/lib/chat/types';
import { newMessagesPhrase } from '@/lib/count-phrase';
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

/** More at once, as on coming back to the tab, are counted rather than read out. */
const SPOKEN_MESSAGES = 3;

/** Long enough to have been spoken from, short enough that nobody reading the page meets it as a second copy. */
const STANDS_MS = 5_000;

/**
 * Says what others write while the conversation is open, and that a message sent from here went out (`sent` counts
 * them): the rows it adds are silent to a screen reader, and the emptied field says nothing either. Not a live region around the list itself, which would also read out every older page loaded
 * above. `live` is false while the list does not stand at the newest message or is still catching up,
 * and `generation` tells a list that was replaced: in neither case has anything arrived.
 */
export function ChatArrivals({ messages, live, generation, sent = 0 }: { messages: readonly Arrival[]; live: boolean; generation: number; sent?: number }) {
    const t = useT();
    const [spoken, setSpoken] = useState({ turn: 0, text: '' });
    // By id, not by the newest row alone: what was written before the reader's own message can land after it.
    const known = useRef<{ generation: number; oldest: ChatSeenMark | null; ids: ReadonlySet<number> } | null>(null);

    useEffect(() => {
        const before = known.current;
        const [first] = messages;
        known.current = live
            ? { generation, oldest: first === undefined ? null : { at: first.createdAt, id: first.id }, ids: new Set(messages.map((message) => message.id)) }
            : null;
        if (before === null || !live || before.generation !== generation) {
            return;
        }

        // An older page lands above the oldest row known.
        const since = before.oldest === null ? messages : messages.slice(messages.length - arrivalsAfter(messages, before.oldest));
        const arrived = since.filter((message) => !message.isOwn && !before.ids.has(message.id));
        if (arrived.length === 0) {
            return;
        }
        const text =
            arrived.length > SPOKEN_MESSAGES
                ? newMessagesPhrase(t, arrived.length)
                : arrived
                      .map(({ author, body, images }) => {
                          const name = author ? markedName(author.name, author.isAi, t) : t('%Withdrawn_member%');
                          const said = Array.from(body.trim()).slice(0, SPOKEN_CHARACTERS).join('');

                          return `${name}: ${said !== '' ? said : images.length > 0 ? t('Image') : t('File')}`;
                      })
                      .join('\n');
        setSpoken(({ turn }) => ({ turn: turn + 1, text }));
    }, [messages, live, generation, t]);

    const saidSent = useRef(sent);
    useEffect(() => {
        if (sent !== saidSent.current) {
            saidSent.current = sent;
            setSpoken(({ turn }) => ({ turn: turn + 1, text: t('The message was sent successfully.') }));
        }
    }, [sent, t]);

    useEffect(() => {
        if (spoken.text === '') {
            return;
        }
        const timer = setTimeout(() => setSpoken(({ turn }) => ({ turn, text: '' })), STANDS_MS);

        return () => clearTimeout(timer);
    }, [spoken]);

    return (
        // aria-live beside the role: a dialog hides the page behind it from a screen reader, but not what names the attribute.
        <p role="status" aria-live="polite" className="sr-only">
            {/* A new element each time, so that the same words twice are said twice. */}
            <span key={spoken.turn}>{spoken.text}</span>
        </p>
    );
}
