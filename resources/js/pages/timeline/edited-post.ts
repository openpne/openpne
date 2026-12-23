import type { TimelinePostEntry } from './types';

/** What the pages that draw posts keep them under: a feed, a search, and a thread. */
interface PostProps {
    posts?: { data: TimelinePostEntry[] };
    entries?: { data: { id: number }[] };
    post?: TimelinePostEntry;
    replies?: TimelinePostEntry[];
}

/**
 * The page's props with the edited words in place. The rest of the row stays as drawn: the answer to an
 * edit counts neither the replies nor the reactions.
 */
export function withEditedPost<P extends object>(props: P, edited: TimelinePostEntry): P {
    const { body, mentions, tags, linkCard, videos, editedAt } = edited;
    const put = <R extends { id: number }>(row: R): R => (row.id === edited.id ? { ...row, body, mentions, tags, linkCard, videos, editedAt } : row);
    const held = props as PostProps;

    return {
        ...props,
        ...(held.posts !== undefined && { posts: { ...held.posts, data: held.posts.data.map(put) } }),
        ...(held.entries !== undefined && { entries: { ...held.entries, data: held.entries.data.map(put) } }),
        ...(held.post !== undefined && { post: put(held.post) }),
        ...(held.replies !== undefined && { replies: held.replies.map(put) }),
    };
}
