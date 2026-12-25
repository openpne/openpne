import type { FormDataConvertible } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useT } from '@/lib/i18n';
import { fitsSticker, type OfferedPicture, type OfferedStickers, pictureToken } from '@/lib/stickers/layout';

export interface CommentStickers {
    offered: OfferedStickers;
    /** What the looks show: whichever was touched last, an offered word or the field. */
    words: string;
    /** What is written in the field is longer than a sticker takes, so the words shown are not those. */
    typedTooLong: boolean;
    sending: boolean;
    error: string | null;
    onWords: (words: string) => void;
    /** Both answer whether it was sent. */
    sendLook: (look: string) => Promise<boolean>;
    sendPicture: (picture: OfferedPicture) => Promise<boolean>;
}

/**
 * Stickers beside a comment form: one press writes a comment of its own. Words from the field leave it once
 * they are written; an offered word or a picture leaves the draft, and what is attached to it, where it is.
 */
export function useCommentStickers(
    offered: OfferedStickers | null,
    {
        url,
        body,
        extra,
        replace,
        onSent,
    }: {
        url: string;
        /** What is written in the field. */
        body: string;
        /** Sent beside the sticker; `fromField` when its words are the field's. */
        extra?: (fromField: boolean) => Record<string, FormDataConvertible>;
        replace?: boolean;
        onSent: (fromField: boolean) => void;
    },
): CommentStickers | null {
    const t = useT();
    // With the text the field held then: the pick stands until the field is written in.
    const [picked, setPicked] = useState<{ words: string; over: string } | null>(null);
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);

    if (offered === null) {
        return null;
    }

    const typed = body.trim();
    const typedFits = fitsSticker(typed, offered.maxLength);
    const pick = picked?.over === body ? picked.words : null;
    const words = pick ?? (typedFits ? typed : (offered.words[0] ?? ''));

    const send = (text: string, sticker: string, fromField: boolean): Promise<boolean> =>
        new Promise((resolve) => {
            let sent = false;
            let refusal: string | null = null;
            setError(null);
            setSending(true);
            router.post(url, { ...extra?.(fromField), body: text, sticker }, {
                preserveScroll: true,
                replace,
                onSuccess: () => {
                    sent = true;
                    setPicked(null);
                    onSent(fromField);
                },
                onError: (errors) => {
                    refusal = errors.sticker ?? errors.body ?? null;
                },
                onFinish: (visit) => {
                    setSending(false);
                    // Another visit took its place: what became of it is not known, so nothing is said to have failed.
                    if (!sent && !visit.interrupted) {
                        setError(refusal ?? t('Could not send. Try again.'));
                    }
                    resolve(sent);
                },
            });
        });

    return {
        offered,
        words,
        typedTooLong: pick === null && typed !== '' && !typedFits,
        sending,
        error,
        onWords: (chosen) => setPicked({ words: chosen, over: body }),
        sendLook: (look) => {
            const fromField = pick === null && typedFits;

            return send(fromField ? body : words, look, fromField);
        },
        sendPicture: (picture) => send(picture.name, pictureToken(picture), false),
    };
}
