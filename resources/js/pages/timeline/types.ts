import type { PollData } from '@/lib/polls/types';
import type { GridImage } from '@/components/image-grid';
import type { LinkCardControl, LinkCardData } from '@/components/link-card';
import type { MaybeSticker } from '@/components/stickers/sent-sticker';
import type { VideoData } from '@/components/youtube-videos';
import type { MentionEntity, TagEntity } from '@/lib/entity-split';
import type { ReactionChip } from '@/lib/reactions/types';
import type { AttachmentFile } from '@/types';

export type TimelinePostVisibility = 'open' | 'members' | 'friends' | 'private';

export interface TimelinePostAuthor {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

/** What a digest row draws (TimelinePostSerializer::summary). */
export interface TimelinePostSummary {
    id: number;
    body: string;
    replyCount: number; // 0 on replies and single route-bound posts (see TimelinePostSerializer)
    author: TimelinePostAuthor;
    createdAt: string;
}

export interface TimelinePostEntry extends TimelinePostSummary, MaybeSticker {
    visibility: TimelinePostVisibility;
    hasImages: boolean;
    images: GridImage[];
    files: AttachmentFile[]; // the non-picture attachments, as download rows
    mentions: MentionEntity[]; // @mention ranges over the body, in body order
    tags: TagEntity[]; // #hashtag ranges over the body, in body order
    linkCard: LinkCardData | null; // first URL in the body, previewed; null when there is none
    linkCardControl: LinkCardControl | null;
    videos: VideoData[];
    poll: PollData | null;
    linkedPoll: PollData | null;
    /** Set by a change to the words. */
    editedAt: string | null;
    /** The emoji on this post, in the order they first appeared. Always sent, empty for none. */
    reactions: ReactionChip[];
    /** The viewer's own, while the site takes posts. */
    canEdit: boolean;
    /** The viewer's own or their AI account's, or any post an administrator is shown. */
    canDelete: boolean;
    /** Whether it is the role that lets the viewer delete it. */
    deletesAsAdministrator: boolean;
}

/** The rows of one feed page; the older cursor travels in Inertia's scroll metadata, not here. */
export interface TimelineStream {
    data: TimelinePostEntry[];
}
