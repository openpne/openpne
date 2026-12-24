import { router } from '@inertiajs/react';
import { createContext } from 'react';

/** Writes a body as a new message or comment on this page, and rejects when it is refused. Null where the reader cannot write, or there is no one place for it. */
export const PostHere = createContext<((body: string) => Promise<void>) | null>(null);

/**
 * For a page whose comments go by a form.
 *
 * @param sending whether that form is on its way: a visit of its own would drop the answer, and leave the text to be sent twice
 */
export function postComment(url: string, sending: boolean, fields: Record<string, string> = {}): (body: string) => Promise<void> {
    return (body) =>
        new Promise((resolve, reject) => {
            let written = false;
            router.post(url, { ...fields, body }, {
                preserveScroll: true,
                async: sending,
                showProgress: true,
                onSuccess: () => {
                    written = true;
                },
                onFinish: () => (written ? resolve() : reject(new Error('the comment was refused'))),
            });
        });
}
