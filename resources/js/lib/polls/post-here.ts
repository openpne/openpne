import { router } from '@inertiajs/react';
import { createContext } from 'react';

/** Writes a body as a new message or comment on this page, and rejects when it is refused. Null where the reader cannot write, or there is no one place for it. */
export const PostHere = createContext<((body: string) => Promise<void>) | null>(null);

/**
 * For a page whose comments go by a form. Hand it out only while no comment is on its way: this would drop its
 * answer, and leave the text to be sent twice.
 */
export function postComment(url: string, fields: Record<string, string> = {}): (body: string) => Promise<void> {
    return (body) =>
        new Promise((resolve, reject) => {
            let written = false;
            router.post(url, { ...fields, body }, {
                preserveScroll: true,
                onSuccess: () => {
                    written = true;
                },
                // Another visit took its place: what became of it is not known, so nothing is said to have failed.
                onFinish: (visit) => (written || visit.interrupted ? resolve() : reject(new Error('the comment was refused'))),
            });
        });
}
