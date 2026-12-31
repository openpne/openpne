import type { CarriesCards } from '@/components/body-with-cards';
import type { PollData } from '@/lib/polls/types';
import type { AttachmentFile } from '@/types';
import type { GridImage } from '@/components/image-grid';
import type { LinkCardControl, LinkCardData } from '@/components/link-card';
import type { MaybeSticker } from '@/components/stickers/sent-sticker';
import type { VideoData } from '@/components/youtube-videos';
import type { ReactionChip } from '@/lib/reactions/types';
import type { IdentityColor } from '@/components/sections/identity-visual';

export interface CommunityCategory {
    id: number;
    name: string;
}

export interface MemberRef {
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

export interface CommunitySummary {
    id: number;
    name: string;
    description: string;
    memberCount: number;
    imageUrl: string | null; // null → CommunityImage renders the initial badge
    color: IdentityColor | null;
    category: CommunityCategory | null;
}

export interface GroupStaffRef {
    id: number;
    name: string;
    isAi: boolean;
}

export interface GroupAbout {
    createdOn: string; // the site's calendar day, `Y-m-d`
    admin: GroupStaffRef | null;
    subAdmins: GroupStaffRef[];
    registerPolicy: string; // a translation key
}

export type CommunityRoleSlug = 'member' | 'sub_admin' | 'admin';

export interface CommunityMemberRow {
    id: number; // member id
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
    role: CommunityRoleSlug;
}

interface PaginationMeta {
    currentPage: number;
    lastPage: number;
    perPage: number;
    total: number;
}

export interface PaginatedCommunities {
    data: CommunitySummary[];
    meta: PaginationMeta;
}

export interface PaginatedCommunityMembers {
    data: CommunityMemberRow[];
    meta: PaginationMeta;
}

/** One conversation on the joined-groups list. `id` is the group's. */
export interface TalkRoomRow {
    id: number;
    name: string;
    imageUrl: string | null;
    color: IdentityColor | null;
    unread: number;
    muted: boolean;
    // authorIsAi rides beside the name rather than inside it: the preview has no member reference
    // to carry, and the row draws the same chip the talk screen does.
    latest: { body: string; authorName: string | null; authorIsAi: boolean; createdAt: string } | null; // null → nothing said yet
}

export interface PaginatedTalkRooms {
    data: TalkRoomRow[];
    meta: PaginationMeta;
}

export interface TopicAuthor {
    id: number;
    name: string;
    imageUrl: string | null; // null → Avatar renders the neutral initial badge
    avatarColor: string | null;
    isAi: boolean;
}

export interface TopicSummary {
    id: number;
    name: string;
    commentCount: number;
    author: TopicAuthor | null; // null → withdrawn author
    bumpedAt: string; // ISO 8601: the last comment's instant, or the post's when there is none
}

export interface TopicDetail extends CarriesCards {
    id: number;
    name: string;
    format: string; // BodyFormat: 'plain' | 'op3' | 'markdown'
    images: GridImage[];
    files: AttachmentFile[];
    author: TopicAuthor | null;
    createdAt: string;
    editedAt: string | null; // set by a name or body edit
    reactions: ReactionChip[];
    /** Where in the group's talk it was made from. */
    talk: { messageId: number; at: string } | null;
}

export interface TopicComment extends MaybeSticker {
    id: number;
    number: number;
    images: GridImage[];
    files: AttachmentFile[];
    /** First URL in the body, previewed; null when there is none, or while it is still being fetched. */
    linkCard: LinkCardData | null;
    linkCardControl: LinkCardControl | null;
    videos: VideoData[];
    poll: PollData | null;
    linkedPoll: PollData | null;
    author: TopicAuthor | null;
    createdAt: string;
    deletable: boolean; // viewer-specific, computed server-side
    reactions: ReactionChip[];
}

export interface PaginatedTopics {
    data: TopicSummary[];
    meta: PaginationMeta;
}

// `ascending` is the current order; olderPage/newerPage are null when that direction has no more
// pages.
export interface TopicThread {
    comments: TopicComment[];
    total: number;
    page: number;
    lastPage: number;
    ascending: boolean;
    hasOlder: boolean;
    hasNewer: boolean;
    olderPage: number | null;
    newerPage: number | null;
}

export type EventComment = TopicComment;
export type EventThread = TopicThread;

/** What the viewer has in an event of a list. */
export type OwnPart = 'in' | 'waiting';

export interface EventSummary {
    id: number;
    name: string;
    commentCount: number;
    participantCount: number;
    author: TopicAuthor | null;
    bumpedAt: string; // ISO 8601: the last comment's instant, or the post's when there is none
    openDate: string; // Y-m-d civil date, no instant — format with civilDate, never as an instant
    openTime: string | null; // H:i on the site's clock
    part: OwnPart | null;
}

export interface EventDetail extends CarriesCards {
    id: number;
    name: string;
    format: string; // BodyFormat: 'plain' | 'op3' | 'markdown'
    images: GridImage[];
    files: AttachmentFile[];
    author: TopicAuthor | null;
    createdAt: string; // ISO 8601 datetime
    editedAt: string | null; // set by a name or body edit
    reactions: ReactionChip[];
    openDate: string; // Y-m-d (date only)
    openTime: string | null; // H:i on the site's clock
    openDateComment: string;
    area: string;
    areaVideos: VideoData[];
    applicationDeadline: string | null; // Y-m-d (date only) or null
    capacity: number | null;
    participantCount: number;
}

/** A job or a time of an event, with a capacity of its own. */
export interface EventSlot {
    id: number;
    name: string;
    capacity: number | null;
    participantCount: number;
    waitingCount: number;
}

/** Those the organizer signed up, who have no account. `people` is null for who may not see their names. */
export interface NonMembers {
    count: number;
    people: { id: number; name: string; slotId: number | null }[] | null;
}

export interface EventParticipant {
    /** Null where the event has no slots, and for who has not chosen one. */
    slotId: number | null;
    id: number;
    name: string;
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

export interface PaginatedEvents {
    data: EventSummary[];
    meta: PaginationMeta;
}

export interface PaginatedEventParticipants {
    data: EventParticipant[];
    meta: PaginationMeta;
}
