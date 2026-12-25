import { useForm } from '@inertiajs/react';
import { type FormEvent, type RefObject, useRef, useState } from 'react';
import { focusAfterSend } from '@/lib/keep-focus';
import type { PollDraft } from '@/lib/polls/types';
import { useOwnComment } from '@/lib/use-own-comment';
import { useUnsavedGuard } from '@/lib/use-unsaved-guard';

interface CommentFields {
    body: string;
    images: File[];
    poll: PollDraft | null;
}

export interface CommentForm {
    form: ReturnType<typeof useForm<CommentFields>>;
    /** For the list of comments, whose last row is the member's own once theirs is taken. */
    rows: RefObject<HTMLUListElement | null>;
    /** A comment is on its way, or will be as soon as its pictures are ready. */
    sending: boolean;
    setShrinking: (busy: boolean) => void;
    submit: (event: FormEvent) => void;
}

/**
 * The comment form of a diary, a topic or an event, whose text field has the id `comment_body`.
 * `extra` is sent beside what the member wrote.
 */
export function useCommentForm(url: string, extra: Record<string, string> = {}): CommentForm {
    const form = useForm<CommentFields>({ body: '', images: [], poll: null });
    useUnsavedGuard(form.isDirty);
    const rows = useRef<HTMLUListElement>(null);
    const toOwnComment = useOwnComment(rows);
    const [shrinking, setShrinking] = useState(false);

    return {
        form,
        rows,
        // From the pick on: a comment sent during the shrink goes by itself when that ends, a question asked meanwhile still open.
        sending: form.processing || shrinking,
        setShrinking,
        submit: (event) => {
            event.preventDefault();
            form.transform((data) => ({ ...data, ...extra }));
            form.post(url, {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    form.reset('body', 'images', 'poll');
                    focusAfterSend(document.getElementById('comment_body'));
                    toOwnComment();
                },
            });
        },
    };
}
