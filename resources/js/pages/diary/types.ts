import type { PollData } from '@/lib/polls/types';
import type { AttachmentFile } from '@/types';
import type { GridImage } from '@/components/image-grid';
import type { LinkCardControl, LinkCardData } from '@/components/link-card';
import type { VideoData } from '@/components/youtube-videos';
import type { ReactionChip } from '@/lib/reactions/types';

export type DiaryVisibility = 'open' | 'members' | 'friends' | 'private';

/** One audience a compose/edit form offers: the numeric Visibility as a string, plus its label key. */
export interface VisibilityOption {
    value: string;
    label: string;
}

export interface DiaryAuthor {
    id: number;
    name: string;
}

export interface DiaryAvatarAuthor extends DiaryAuthor {
    imageUrl: string | null;
    avatarColor: string | null;
    isAi: boolean;
}

export interface DiarySummary {
    id: number;
    title: string; // the author's own, '' for none
    label: string; // what names the entry: the title, else the opening of the body; never empty
    excerpt: string; // plain-text body lead-in (OpenPNE 3 width-108 single line), rendered on rich rows; '' when label already is it
    visibility: DiaryVisibility;
    commentCount: number;
    hasImages: boolean; // drives the feed's has-photos marker
    thumbnails: string[]; // all attachments' square thumbnails, only eager-loaded for rich rows
    author: DiaryAvatarAuthor;
    createdAt: string;
}

export interface DiaryDetail extends DiarySummary {
    body: string;
    format: string; // BodyFormat: 'plain' | 'op3' | 'markdown'
    bodyHtml: string | null; // server-rendered decoration HTML; null when the body is plain
    linkCard: LinkCardData | null; // first URL in the body, previewed; null when there is none
    linkCardControl: LinkCardControl | null;
    videos: VideoData[];
    poll: PollData | null;
    linkedPoll: PollData | null;
    images: GridImage[];
    files: AttachmentFile[];
    reactions: ReactionChip[];
}

/** `createdAt` is an offset-bearing ISO instant. */
export interface DiaryNeighbor {
    id: number;
    label: string;
    createdAt: string;
}

export interface DiaryComment {
    id: number;
    number: number;
    body: string;
    images: GridImage[];
    files: AttachmentFile[];
    /** First URL in the body, previewed; null when there is none, or while it is still being fetched. */
    linkCard: LinkCardData | null;
    linkCardControl: LinkCardControl | null;
    videos: VideoData[];
    poll: PollData | null;
    linkedPoll: PollData | null;
    author: DiaryAvatarAuthor | null; // null once the author has withdrawn
    createdAt: string;
    deletable: boolean; // viewer-specific, computed server-side
    reactions: ReactionChip[];
}

/** One page of the comment thread, listed oldest-first whichever way the pages are walked. */
export interface DiaryThread {
    comments: DiaryComment[];
    total: number;
    size: number;
    page: number;
    lastPage: number;
    ascending: boolean;
    hasOlder: boolean;
    hasNewer: boolean;
    olderPage: number | null;
    newerPage: number | null;
}

/** The rows of one feed page; the older cursor travels in Inertia's scroll metadata, not here. */
export interface DiaryStream {
    data: DiarySummary[];
}

export interface PaginatedDiaries {
    data: DiarySummary[];
    meta: {
        currentPage: number;
        lastPage: number;
        perPage: number;
        total: number;
    };
}
