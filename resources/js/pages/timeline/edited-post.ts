import type { LinkCardData } from '@/components/link-card';
import type { TimelinePostEntry } from './types';

/** What the pages that draw posts keep them under: a feed, a search, and a thread. */
interface PostProps {
    posts?: { data: TimelinePostEntry[] };
    entries?: { data: { id: number }[] };
    post?: TimelinePostEntry;
    replies?: TimelinePostEntry[];
}

/** The card is read again after the answer, so the one already drawn stays where the first link is still its own. */
function cardStillFor(body: string, card: LinkCardData | null | undefined): LinkCardData | null {
    return card != null && /https?:\/\/\S+/.exec(body)?.[0] === card.url ? card : null;
}

/**
 * The page's props with the edited words in place. The rest of the row stays as drawn: the answer to an
 * edit counts neither the replies nor the reactions.
 */
export function withEditedPost<P extends object>(props: P, edited: TimelinePostEntry): P {
    const { body, mentions, tags, videos, editedAt } = edited;
    const put = <R extends { id: number; linkCard?: LinkCardData | null }>(row: R): R =>
        row.id === edited.id ? { ...row, body, mentions, tags, videos, editedAt, linkCard: edited.linkCard ?? cardStillFor(body, row.linkCard) } : row;
    const held = props as PostProps;

    return {
        ...props,
        ...(held.posts !== undefined && { posts: { ...held.posts, data: held.posts.data.map(put) } }),
        ...(held.entries !== undefined && { entries: { ...held.entries, data: held.entries.data.map(put) } }),
        ...(held.post !== undefined && { post: put(held.post) }),
        ...(held.replies !== undefined && { replies: held.replies.map(put) }),
    };
}
