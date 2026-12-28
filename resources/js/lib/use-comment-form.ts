import { useForm } from '@inertiajs/react';
import { type FormEvent, type RefObject, useRef, useState } from 'react';
import { focusAfterSend } from '@/lib/keep-focus';
import type { PollDraft } from '@/lib/polls/types';
import type { OfferedStickers } from '@/lib/stickers/layout';
import { type CommentStickers, useCommentStickers } from '@/lib/stickers/use-comment-stickers';
import { useOwnComment } from '@/lib/use-own-comment';
import { type KeptWriting, useKeptWriting } from '@/lib/use-kept-writing';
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
    /** Null while the site has stickers switched off, and for who cannot comment. */
    stickers: CommentStickers | null;
    /** A comment is on its way, or will be as soon as its pictures are ready. */
    sending: boolean;
    writing: KeptWriting;
    setShrinking: (busy: boolean) => void;
    submit: (event: FormEvent) => void;
}

/**
 * The comment form of a diary, a topic or an event, whose text field has the id `comment_body`.
 * `extra` is sent beside what the member wrote.
 */
export function useCommentForm(url: string, offered: OfferedStickers | null, extra: Record<string, string> = {}): CommentForm {
    const begun: CommentFields = { body: '', images: [], poll: null };
    const form = useForm(begun);
    useUnsavedGuard(form.isDirty);
    const writing = useKeptWriting(url, begun, form.data, form.isDirty, form.setData, 'new');
    const rows = useRef<HTMLUListElement>(null);
    const toOwnComment = useOwnComment(rows);
    const [shrinking, setShrinking] = useState(false);
    const stickers = useCommentStickers(offered, {
        url,
        body: form.data.body,
        extra: () => extra,
        onSent: (fromField) => {
            if (fromField) {
                form.reset('body');
            }
            focusAfterSend(document.getElementById('comment_body'));
            toOwnComment();
        },
    });

    return {
        form,
        writing,
        rows,
        stickers,
        // From the pick on: a comment sent during the shrink goes by itself when that ends, a question asked meanwhile still open.
        sending: form.processing || shrinking || (stickers?.sending ?? false),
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
