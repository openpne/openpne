import type { PollData } from '@/lib/polls/types';
import type { MaybeSticker } from '@/components/stickers/sent-sticker';
import type { AttachmentFile } from '@/types';
import type { GridImage } from '@/components/image-grid';
import type { LinkCardControl, LinkCardData } from '@/components/link-card';
import type { VideoData } from '@/components/youtube-videos';
import type { ChatPage, ChatReactionChip, ChatStreamRow, ChatUnreadSnapshot } from '@/lib/chat/types';
import type { MentionEntity } from '@/lib/entity-split';
import type { MemberRef } from '@/pages/community/types';

/** One level travels: a parent that is itself a reply describes only its own text. */
export type TalkReplyReference =
    | { deleted: false; id: number; cursor: string; author: MemberRef | null; excerpt: string; thumbnailUrl: string | null }
    | { deleted: true };

export interface TalkMessage extends ChatStreamRow, MaybeSticker {
    author: MemberRef | null; // null → the author has withdrawn from the SNS
    /** @mention ranges over the body, ascending and non-overlapping. Talk parses no hashtags. */
    mentions: MentionEntity[];
    /** Attached images in slot order — up to MAX_POST_IMAGES from the composer, N from migrated content. */
    images: GridImage[];
    files: AttachmentFile[];
    /** First URL in the body, previewed; null when there is none, or while it is still being fetched. */
    linkCard: LinkCardData | null;
    linkCardControl: LinkCardControl | null;
    videos: VideoData[];
    poll: PollData | null;
    linkedPoll: PollData | null;
    /** The emoji on this message, in the order they first appeared. Always sent, empty for none. */
    reactions: ChatReactionChip[];
    /** The entry of the group's calendar made from it. */
    calendarEntry: { title: string; day: string } | null;
    /** The to-do made from it, for the members of the group alone. */
    todo: { id: number; title: string; done: boolean } | null;
    /** The topics made from what was said up to this message. */
    keptTopics: { id: number; name: string }[];
    /** The answered message, or null. A reply always starts a fresh turn (lib/chat/message-grouping). */
    inReplyTo: TalkReplyReference | null;
    /** Put aside by the viewer to read later, as the server last said. */
    saved: boolean;
    isOwn: boolean;
    /** Set by a change to the words, never by a reaction or a link card. */
    editedAt: string | null;
    canEdit: boolean;
    canDelete: boolean;
}

export type TalkPage = ChatPage<TalkMessage>;

/**
 * Where the unread boundary stood when the page was rendered, fixed for the visit
 * (docs/internals/group-talk.md, "The divider is a snapshot, and the banner is what it cannot draw").
 */
export type TalkUnreadSnapshot = ChatUnreadSnapshot;

/**
 * Shipped only for a backlog past the server's threshold, so the prop is absent rather than empty on
 * an ordinary visit.
 */
export interface TalkUnreadDigest {
    /** The snapshot's own count — the same number the divider and the jump stand for. */
    count: number;
    /** Where the backlog starts: the instant the reader had last caught up to. */
    since: string;
    /** Who did the talking, busiest first. A bounded sample of the backlog, never its full roster. */
    participants: MemberRef[];
    /** A glimpse of what was posted, oldest first. Empty when nothing readable was attached. */
    thumbnails: GridImage[];
}
