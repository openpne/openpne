import { useCallback, useEffect, useRef, useState } from 'react';
import { xsrfHeader } from '@/lib/csrf';
import type { PollData } from './types';
import { inPlaceOf, type Vote, withVotes } from './votes';

/** Every copy of a poll on the page hears of an answer: it can stand in its post and at its link at once. */
const copies = new Set<(id: number, poll: PollData | null) => void>();

function announce(id: number, poll: PollData | null): void {
    copies.forEach((hear) => hear(id, poll));
}

/**
 * A poll that is drawn, voted on and managed. What the page renders and what a write answers with both
 * replace it, whichever came last; the votes on their way stand over either. Null once it is deleted.
 */
export function usePoll(rendered: PollData) {
    const [known, setKnown] = useState<PollData | null>(rendered);
    const [sending, setSending] = useState<Vote[]>([]);
    const [failure, setFailure] = useState<string | true | null>(null);
    // One at a time, so the last press is the last written.
    const queue = useRef<Promise<void>>(Promise.resolve());
    const id = rendered.id;

    useEffect(() => {
        const hear = (of: number, poll: PollData | null) => {
            if (of === id) {
                setKnown((copy) => (poll === null || copy === null ? null : inPlaceOf(copy, poll)));
            }
        };
        copies.add(hear);

        return () => void copies.delete(hear);
    }, [id]);

    const first = useRef(rendered);
    useEffect(() => {
        if (first.current !== rendered) {
            first.current = rendered;
            setKnown(rendered);
            announce(rendered.id, rendered);
        }
    }, [rendered]);

    const [, passed] = useState(0);
    const closesAt = known?.closesAt ?? null;
    useEffect(() => {
        const left = closesAt === null ? 0 : new Date(closesAt).getTime() - Date.now();
        // A longer wait overflows the timer, which would then fire at once.
        if (left <= 0 || left > 2 ** 31 - 1) {
            return;
        }
        const timer = setTimeout(() => passed((count) => count + 1), left);

        return () => clearTimeout(timer);
    }, [closesAt]);

    const write = useCallback(
        async (act: string, body: object = {}): Promise<void> => {
            setFailure(null);
            try {
                const response = await fetch(`/polls/${id}/${act}`, {
                    method: 'POST',
                    headers: { ...xsrfHeader(), Accept: 'application/json', 'Content-Type': 'application/json' },
                    credentials: 'same-origin',
                    body: JSON.stringify(body),
                });
                const answer = response.ok || response.status === 409 ? ((await response.json()) as { poll: PollData | null; message?: string | null }) : null;
                // A 409 without a poll in it is not the poll's own refusal (a page drawn for another member).
                if (answer === null || answer.poll === undefined) {
                    setFailure(true);

                    return;
                }
                announce(id, answer.poll);
                setFailure(answer.message ?? null);
            } catch {
                setFailure(true);
            }
        },
        [id],
    );

    const vote = useCallback(
        (option: number, chosen: boolean): void => {
            const press: Vote = { option, chosen };
            setSending((current) => [...current, press]);
            queue.current = queue.current
                .then(() => write('vote', press))
                .then(() => setSending((current) => current.filter((other) => other !== press)));
        },
        [write],
    );

    const poll = known === null ? null : withVotes(known, sending);

    return {
        poll: poll === null ? null : { ...poll, ended: poll.ended || (closesAt !== null && new Date(closesAt).getTime() <= Date.now()) },
        /** The server's words, or true where it had none. */
        failure,
        vote,
        close: () => write('close'),
        reopen: () => write('reopen'),
        remove: () => write('delete'),
    };
}
