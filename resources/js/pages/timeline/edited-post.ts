import type { LinkCardControl, LinkCardData } from '@/components/link-card';
import type { TimelinePostEntry } from './types';

/** What the pages that draw posts keep them under: a feed, a search, and a thread. */
interface PostProps {
    posts?: { data: TimelinePostEntry[] };
    entries?: { data: { id: number }[] };
    post?: TimelinePostEntry;
    replies?: { data: TimelinePostEntry[] };
}

/** The card is read again after the answer, so the one already drawn stays where the first link is still its own. */
function isStillFor(body: string, link: string | undefined): boolean {
    return link !== undefined && firstLink(body) === link;
}

function firstLink(body: string): string | undefined {
    return /https?:\/\/\S+/.exec(body)?.[0];
}

/** A thread's props without one reply. */
export function withoutReply<P extends object>(props: P, id: number): P {
    const { replies } = props as PostProps;

    return replies === undefined ? props : { ...props, replies: { ...replies, data: replies.data.filter((reply) => reply.id !== id) } };
}

/**
 * The page's props with the edited words in place. The rest of the row stays as drawn: the answer to an
 * edit counts neither the replies nor the reactions.
 */
export function withEditedPost<P extends object>(props: P, edited: TimelinePostEntry): P {
    const { body, sticker, stickerPicture, mentions, tags, videos, editedAt } = edited;
    const put = <R extends { id: number; body?: string; linkedPoll?: TimelinePostEntry['linkedPoll']; linkCard?: LinkCardData | null; linkCardControl?: LinkCardControl | null }>(row: R): R => {
        if (row.id !== edited.id) {
            return row;
        }
        // A card its author took off has only the control left, which says what link it is about.
        const from = edited.linkCard == null && edited.linkCardControl == null && isStillFor(body, row.linkCard?.url ?? row.linkCardControl?.link) ? row : edited;

        const linkedPoll = edited.linkedPoll ?? (edited.linkCard == null && edited.linkCardControl == null && isStillFor(body, firstLink(row.body ?? '')) ? row.linkedPoll : null) ?? null;

        return { ...row, body, sticker, stickerPicture, mentions, tags, videos, linkedPoll, editedAt, linkCard: from.linkCard ?? null, linkCardControl: from.linkCardControl ?? null };
    };
    const held = props as PostProps;

    return {
        ...props,
        ...(held.posts !== undefined && { posts: { ...held.posts, data: held.posts.data.map(put) } }),
        ...(held.entries !== undefined && { entries: { ...held.entries, data: held.entries.data.map(put) } }),
        ...(held.post !== undefined && { post: put(held.post) }),
        ...(held.replies !== undefined && { replies: { ...held.replies, data: held.replies.data.map(put) } }),
    };
}
